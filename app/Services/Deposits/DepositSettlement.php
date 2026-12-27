<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\TradingMode;
use Illuminate\Database\Eloquent\Builder;

final class DepositSettlement
{
    /** Hanya tagihan berincian yang sudah masuk ke buku saldo. Ikuti filter waktu pembuatan di daftar admin. */
    public function byChannel(User $actor, Builder $invoices): array
    {
        abort_unless($actor->isAdmin(), 403);
        $rows = (clone $invoices)->without('user')->select('method')
            ->where('environment', TradingMode::current())->where('method', '!=', BinancePay::METHOD)->where('status', 'paid')
            ->whereNotNull('quote_id')->whereNotNull('paid_at')->where('needs_review', false)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('balance_mutations as entry')
                ->where('entry.reference_type', 'deposit')->where('entry.type', 'deposit')
                ->whereColumn('entry.reference_id', 'deposits.id')->whereColumn('entry.user_id', 'deposits.user_id')
                ->whereColumn('entry.amount', 'deposits.amount'))
            ->selectRaw('COUNT(*) as hits, SUM(amount) as credits, SUM(admin_fee) as admin_total,
                SUM(deduction) as deductions, SUM(unique_code) as codes, SUM(merchant_fee) as merchant_cost')
            ->groupBy('method')->orderBy('method')->get();

        return $rows->map(function ($row) {
            $gross = (int) $row->admin_total + (int) $row->deductions + (int) $row->codes;
            $net = $gross - (int) $row->merchant_cost;

            return [
                'method' => $row->method, 'count' => (int) $row->hits,
                'credited' => (int) $row->credits, 'received' => (int) $row->credits + $net,
                'cost' => (int) $row->merchant_cost, 'net' => $net,
            ];
        })->all();
    }
}
