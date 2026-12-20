<?php

namespace App\Services;

use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WalletService
{
    public function amount(int $userId): int
    {
        return (int) Balance::where('user_id', $userId)->value('amount');
    }

    public function purchase(Transaction $transaction): void
    {
        $this->change($transaction->user_id, -$transaction->price, 'purchase', 'transaction', $transaction->id);
    }

    public function refund(Transaction $transaction): void
    {
        $this->change($transaction->user_id, $transaction->price, 'refund', 'transaction', $transaction->id);
    }

    public function creditDeposit(int $userId, int $depositId, int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal deposit harus positif.');
        }
        $this->change($userId, $amount, 'deposit', 'deposit', $depositId);
    }

    public function adjust(User $actor, User $member, int $amount, string $reason, ?string $requestId = null): void
    {
        if (! $actor->isAdmin() || $actor->id === $member->id || ($member->role ?? 'member') !== 'member' || trim($reason) === '' || mb_strlen($reason) > 200) {
            throw new H2hException('13', 'Koreksi memerlukan admin aktif dan alasan.', 403);
        }
        DB::transaction(function () use ($actor, $member, $amount, $reason, $requestId) {
            User::where('role', 'member')->lockForUpdate()->findOrFail($member->id);
            if ($requestId && DB::table('audit_logs')->where('request_id', $requestId)->exists()) {
                throw new H2hException('24', 'Koreksi sudah diproses. Muat ulang halaman.', 409);
            }
            $id = DB::table('audit_logs')->insertGetId([
                'request_id' => $requestId,
                'actor_id' => $actor->id, 'action' => 'balance.adjusted', 'subject_type' => 'user',
                'subject_id' => $member->id, 'after' => json_encode(compact('amount', 'reason'), JSON_THROW_ON_ERROR),
                'ip' => request()->ip(), 'created_at' => now(),
            ]);
            $this->change($member->id, $amount, 'adjustment', 'audit', $id, $reason);
        }, 3);
    }

    private function change(int $userId, int $amount, string $type, string $referenceType, int $referenceId, ?string $note = null): void
    {
        if ($amount === 0 || $amount === PHP_INT_MIN) {
            throw new InvalidArgumentException('Nominal tidak valid.');
        }
        DB::transaction(function () use ($userId, $amount, $type, $referenceType, $referenceId, $note) {
            TradingMode::guard();
            $wallet = Balance::query()->where('user_id', $userId);
            if ($amount < 0) {
                if ($wallet->where('amount', '>=', -$amount)->decrement('amount', -$amount) !== 1) {
                    throw new H2hException('20', 'Saldo tidak cukup.');
                }
            } else {
                // insertOrIgnore mencegah race duplikat saat dua kredit pertama datang serentak.
                $now = now();
                DB::table('balances')->insertOrIgnore([
                    'user_id' => $userId, 'amount' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
                // Pastikan baris saldo benar-benar ada agar error integritas (mis. user tidak ada)
                // tidak tersamarkan sebagai kegagalan batas saldo.
                if (! Balance::where('user_id', $userId)->lockForUpdate()->exists()) {
                    throw new H2hException('99', 'Saldo tidak dapat diverifikasi.', 503);
                }
                if ($wallet->where('amount', '<=', PHP_INT_MAX - $amount)->increment('amount', $amount) !== 1) {
                    throw new H2hException('99', 'Batas saldo terlampaui.');
                }
            }
            // lockForUpdate: baca saldo sesudah update di transaksi yang sama, agar snapshot
            // MySQL REPEATABLE READ tidak bisa memberi balance_after basi.
            $balanceAfter = Balance::where('user_id', $userId)->lockForUpdate()->value('amount');
            if ($balanceAfter === null) {
                throw new H2hException('99', 'Saldo tidak dapat diverifikasi.', 503);
            }
            BalanceMutation::create([
                'user_id' => $userId, 'type' => $type, 'amount' => $amount,
                'balance_after' => (int) $balanceAfter,
                'reference_type' => $referenceType, 'reference_id' => $referenceId, 'note' => $note,
            ]);
        }, 3);
    }
}
