<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminReconciliationService
{
    public function discrepancies(): Builder
    {
        $ledger = DB::table('balance_mutations')->selectRaw('user_id, SUM(amount) AS total')->groupBy('user_id');

        return DB::table('users as u')->leftJoin('balances as b', 'u.id', '=', 'b.user_id')
            ->leftJoinSub($ledger, 'l', 'u.id', '=', 'l.user_id')
            ->whereRaw('COALESCE(b.amount, 0) <> COALESCE(l.total, 0)')
            ->selectRaw('u.id, u.email, COALESCE(b.amount, 0) AS balance, COALESCE(l.total, 0) AS ledger');
    }

    public function record(string $day, ?User $actor = null, ?int $reported = null): void
    {
        $start = Carbon::parse($day, 'Asia/Jakarta')->startOfDay()->utc();
        $end = $start->copy()->addDay();
        $orders = Transaction::where('environment', TradingMode::guard())->where('mode', 'production');
        DB::transaction(function () use ($actor, $reported, $day, $start, $end, $orders) {
            if ($actor) {
                $actor = ActiveAccount::lock($actor->id);
                abort_unless($actor->isAdmin(), 403);
            }
            $query = DB::table('reconciliations')->where('day', $day);
            $before = $query->lockForUpdate()->first();
            // Satu pernyataan memberi snapshot yang sama juga pada READ COMMITTED.
            $snapshot = DB::query()
                ->selectSub((clone $orders)->where('status', 'success')->where('finalized_at', '>=', $start)
                    ->where('finalized_at', '<', $end)->selectRaw('COALESCE(SUM(cost - refunded_cost), 0)'), 'expected')
                ->selectSub((clone $orders)->where('status', 'pending')->where('created_at', '>=', $start)
                    ->where('created_at', '<', $end)->selectRaw('COUNT(*)'), 'unresolved')
                ->selectSub($this->discrepancies()->select(DB::raw('COUNT(*)')), 'wallet_mismatches')
                ->first();
            $values = [];
            foreach ((array) $snapshot as $field => $value) {
                $integer = filter_var($value, FILTER_VALIDATE_INT);
                if ($integer === false || $integer < 0) {
                    throw new H2hException('99', 'Nilai laporan tidak dapat diverifikasi. Periksa data sumber.', 503);
                }
                $values[$field] = $integer;
            }
            // Scheduler hanya menulis hasil perhitungan. Nominal pemasok milik pengelola.
            if ($actor) {
                $values['reported'] = $reported;
            }
            DB::table('reconciliations')->upsert([['day' => $day, ...$values, 'updated_at' => now(), 'created_at' => now()]], ['day'], [...array_keys($values), 'updated_at']);
            if ($actor) {
                AdminAudit::record($actor, 'reconciliation.reported', 'reconciliation', $query->value('id'), (array) $before, ['day' => $day, ...$values]);
            }
        }, 3);
    }
}
