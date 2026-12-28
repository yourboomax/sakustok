<?php

namespace App\Services;

use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Suppliers\AttemptEvidence;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WalletService
{
    use MemberTransfers;

    public function amount(int $userId): int
    {
        return (int) Balance::where('user_id', $userId)->value('amount');
    }

    public function purchase(Transaction $transaction): void
    {
        if ($transaction->price <= 0) {
            throw new InvalidArgumentException('Harga transaksi harus positif.');
        }
        $this->change($transaction->user_id, -$transaction->price, 'purchase', 'transaction', $transaction->id);
    }

    /**
     * Refund otomatis. Perubahan pending -> failed dan pengembalian dana tidak dapat dipisahkan:
     * tidak ada cara mengembalikan dana tanpa finalisasi, atau pada pesanan yang sudah final.
     * Seluruh syarat bukti diperiksa ulang di sini, di bawah kunci baris pesanan.
     *
     * @param  array{message: string, cost: int, needs_review: bool, finalized_at: mixed}  $values
     */
    public function failAndRefund(Transaction $transaction, array $values): bool
    {
        return DB::transaction(function () use ($transaction, $values) {
            $order = Transaction::lockForUpdate()->findOrFail($transaction->id);
            if ($order->status !== 'pending') {
                return false;
            }
            $this->ensureRefundable($order);
            $values = array_intersect_key($values, array_flip(['message', 'cost', 'needs_review', 'finalized_at']));
            if (Transaction::whereKey($order->id)->where('status', 'pending')->whereNull('send_token')
                ->update(['status' => 'failed', 'sn' => null] + $values) !== 1) {
                return false;
            }
            $this->change($order->user_id, $order->price, 'refund', 'transaction', $order->id);

            return true;
        }, DB::transactionLevel() === 0 ? 3 : 1);
    }

    /**
     * Refund manual untuk pesanan yang sudah gagal. Memakai satu persetujuan dua admin yang sah
     * tepat satu kali, lalu memeriksa syarat bukti yang sama dengan refund otomatis.
     */
    public function refund(Transaction $transaction, int $approvalId): void
    {
        DB::transaction(function () use ($transaction, $approvalId) {
            $approval = ApprovalGrant::consume($approvalId, 'transaction.refund', $transaction->id);
            $order = Transaction::lockForUpdate()->findOrFail($transaction->id);
            if ($order->status !== 'failed' || ($approval->data['price'] ?? null) !== $order->price) {
                throw new H2hException('22', 'Refund manual hanya untuk pesanan gagal yang sesuai pengajuan.');
            }
            $this->ensureRefundable($order);
            $this->change($order->user_id, $order->price, 'refund', 'transaction', $order->id);
        }, DB::transactionLevel() === 0 ? 3 : 1);
    }

    /**
     * Pengembalian sebagian untuk pesanan sukses yang tidak terkirim penuh. Paling banyak sekali per pesanan. Nilainya
     * sebanding dengan modal yang benar-benar dikembalikan pemasok, dibulatkan ke bawah dalam rupiah.
     */
    public function returnPartial(Transaction $transaction, int $cost): bool
    {
        return DB::transaction(function () use ($transaction, $cost) {
            $order = Transaction::lockForUpdate()->findOrFail($transaction->id);
            if ($order->status !== 'success' || $order->mode !== 'production' || $order->quantity === null || $order->refunded_cost !== 0
                || $order->refunded_amount !== 0 || $cost < 1 || $cost >= $order->cost || ! AttemptEvidence::debitMatches($order)
                || AttemptEvidence::hasConflict($order) || ! AttemptEvidence::partialReturned($order, $cost)) {
                return false;
            }
            $amount = H2hPricing::share($order->price, $cost, $order->cost);
            $order->update(['refunded_cost' => $cost, 'refunded_amount' => $amount]);
            if ($amount > 0) {
                $this->change($order->user_id, $amount, 'partial_refund', 'transaction', $order->id);
            }

            return true;
        }, DB::transactionLevel() === 0 ? 3 : 1);
    }

    private function ensureRefundable(Transaction $order): void
    {
        if ($order->price <= 0) {
            throw new InvalidArgumentException('Harga transaksi harus positif.');
        }
        if (($reason = AttemptEvidence::refundBlock($order)) !== null) {
            throw new H2hException('24', "Dana belum boleh dikembalikan: {$reason}.", 409);
        }
    }

    public function creditDeposit(int $userId, int $depositId, int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal deposit harus positif.');
        }
        $this->change($userId, $amount, 'deposit', 'deposit', $depositId);
    }

    /**
     * Koreksi saldo manual. Hanya dijalankan ApprovalService saat admin kedua menyetujui pengajuan
     * balance.adjust. $actor adalah pemeriksa. ApprovalGrant memeriksa tanda tangan persetujuan,
     * target, pemeriksa dan pemakaian satu kali.
     */
    public function adjust(User $actor, User $member, int $amount, string $reason, ?string $requestId = null, ?int $approvalId = null): void
    {
        if (! $actor->isAdmin() || $actor->id === $member->id || ($member->role ?? 'member') !== 'member' || trim($reason) === '' || mb_strlen($reason) > 200) {
            throw new H2hException('13', 'Koreksi memerlukan admin aktif dan alasan.', 403);
        }
        if ($approvalId === null) {
            throw new H2hException('13', 'Koreksi saldo memerlukan persetujuan dua admin.', 403);
        }
        DB::transaction(function () use ($actor, $member, $amount, $reason, $requestId, $approvalId) {
            // Sesi dapat memuat status admin lama. Kunci akun pelaksana sebelum penerima dan saldo.
            $actor = ActiveAccount::lock($actor->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Koreksi memerlukan admin aktif.', 403);
            }
            $approval = ApprovalGrant::consume($approvalId, 'balance.adjust', $member->id, $actor->id);
            if (($approval->data['amount'] ?? null) !== $amount || $approval->request_id !== $requestId || $approval->reason !== $reason) {
                throw new H2hException('13', 'Koreksi saldo tidak sesuai persetujuan dua admin.', 403);
            }
            User::where('role', 'member')->lockForUpdate()->findOrFail($member->id);
            $id = DB::table('audit_logs')->insertGetId([
                'request_id' => null,
                'actor_id' => $actor->id, 'action' => 'balance.adjusted', 'subject_type' => 'user',
                'subject_id' => $member->id, 'after' => json_encode([
                    'amount' => $amount, 'reason' => $reason, 'approval_id' => $approvalId,
                    'maker_id' => (int) $approval->maker_id, 'request_id' => $requestId,
                ], JSON_THROW_ON_ERROR),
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
        $apply = function () use ($userId, $amount, $type, $referenceType, $referenceId, $note) {
            TradingMode::guard();
            $wallet = Balance::query()->where('user_id', $userId);
            if ($amount < 0) {
                if ($wallet->where('amount', '>=', -$amount)->decrement('amount', -$amount) !== 1) {
                    throw new H2hException('20', 'Saldo tidak cukup.');
                }
            } else {
                // Konflik user_id mengunci baris eksklusif tanpa menimpa nominal kredit lain.
                $now = now();
                DB::table('balances')->upsert([
                    'user_id' => $userId, 'amount' => 0, 'created_at' => $now, 'updated_at' => $now,
                ], ['user_id'], ['user_id']);
                if ((clone $wallet)->lockForUpdate()->value('amount') === null) {
                    throw new H2hException('99', 'Saldo tidak dapat diverifikasi.', 503);
                }
                if ($type === 'refund' && ! BalanceMutation::where('reference_type', 'transaction')
                    ->where('reference_id', $referenceId)->where('type', 'purchase')
                    ->where('user_id', $userId)->where('amount', -$amount)->lockForUpdate()->first()) {
                    throw new H2hException('24', 'Debit asal pengembalian dana tidak cocok.', 409);
                }
                if ($type === 'partial_refund' && ! BalanceMutation::where('reference_type', 'transaction')
                    ->where('reference_id', $referenceId)->where('type', 'purchase')
                    ->where('user_id', $userId)->where('amount', '<', -$amount)->lockForUpdate()->first()) {
                    throw new H2hException('24', 'Debit asal pengembalian sebagian tidak cocok.', 409);
                }
                if ($wallet->where('amount', '<=', PHP_INT_MAX - $amount)->increment('amount', $amount) !== 1) {
                    throw new H2hException('99', 'Batas saldo terlampaui.');
                }
            }
            // lockForUpdate: baca saldo sesudah update di transaksi yang sama, agar snapshot
            // MySQL REPEATABLE READ tidak bisa memberi balance_after basi.
            $balanceAfter = Balance::where('user_id', $userId)->lockForUpdate()->value('amount');
            // Baris saldo sudah terkunci. Cocokkan nilai sebelum perubahan dengan jurnal
            // terkini, termasuk saat cache yang hilang baru saja dibuat ulang.
            $previous = BalanceMutation::where('user_id', $userId)->latest('id')
                ->lockForUpdate()->value('balance_after') ?? 0;
            if ($balanceAfter === null || $balanceAfter < 0 || $balanceAfter - $amount !== $previous) {
                throw new H2hException('99', 'Saldo tidak dapat diverifikasi.', 503);
            }
            BalanceMutation::create([
                'user_id' => $userId, 'type' => $type, 'amount' => $amount,
                'balance_after' => (int) $balanceAfter,
                'reference_type' => $referenceType, 'reference_id' => $referenceId, 'note' => $note,
            ]);
        };

        try {
            // Pertahankan savepoint untuk rollback lokal. Hanya transaksi terluar boleh mencoba ulang.
            DB::transaction($apply, DB::transactionLevel() === 0 ? 3 : 1);
        } catch (DeadlockException $exception) {
            // Laravel membungkus SQLSTATE 40001 di savepoint. Teruskan penyebab ke pemilik transaksi.
            throw $exception->getPrevious() ?? $exception;
        }
    }
}
