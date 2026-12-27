<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class MemberLevel
{
    /** Dipanggil dalam transaksi yang memfinalkan pesanan atau memotong saldo panel. */
    public static function transition(Transaction $order, bool $manual): void
    {
        if (! $order->exists || $order->mode !== 'production' || $order->channel !== ($manual ? 'panel' : 'api')) {
            return;
        }
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Perubahan level harus atomik dengan transaksi.');
        }

        $before = $manual ? 'special' : 'basic';
        $after = $manual ? 'revoked' : 'special';
        // Pembaruan bersyarat menjamin callback tertunda tidak membuka kembali level yang dicabut.
        $changed = DB::table('users')->where('id', $order->user_id)->where('role', 'member')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('transactions')
                ->where('id', $order->id)->where('user_id', $order->user_id)->where('mode', 'production')
                ->where('channel', $manual ? 'panel' : 'api')->where('status', $manual ? 'pending' : 'success'))
            ->where('h2h_level', $before)->update(['h2h_level' => $after, 'updated_at' => now()]);
        if ($changed === 1) {
            DB::table('audit_logs')->insert([
                'actor_id' => $manual ? $order->user_id : null,
                'action' => $manual ? 'level.manual_revoked' : 'level.api_promoted',
                'subject_type' => 'user', 'subject_id' => $order->user_id,
                'before' => json_encode(['level' => $before], JSON_THROW_ON_ERROR),
                'after' => json_encode(['level' => $after, 'transaction_id' => $order->id], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }

    public function restore(User $actor, User $member, string $reason): void
    {
        DB::transaction(function () use ($actor, $member, $reason) {
            AdminAudit::authorize($actor);
            $target = ActiveAccount::lock($member->id, exclusive: true);
            if ($target->role !== 'member' || $target->h2h_level !== 'revoked') {
                throw new H2hException('23', 'Hanya level Spesial yang dicabut yang bisa dipulihkan.');
            }
            $reason = trim($reason);
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
                throw new H2hException('23', 'Tulis alasan pemulihan dalam 5 sampai 200 karakter.');
            }
            $target->forceFill(['h2h_level' => 'special'])->save();
            AdminAudit::record($actor, 'level.admin_restored', 'user', $target->id,
                ['level' => 'revoked'], ['level' => 'special', 'reason' => $reason]);
        }, 3);
    }
}
