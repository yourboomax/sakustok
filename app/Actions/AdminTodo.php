<?php

namespace App\Actions;

use App\Models\Deposit;
use App\Services\TradingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Hitungan yang menunggu tindakan admin. Ringkasan dan angka di sidebar memakai definisi yang sama. */
final class AdminTodo
{
    public static function select(Builder $query, string $mode): Builder
    {
        return $query
            ->selectSub(DB::table('member_tickets')->where('status', 'open')->selectRaw('COUNT(*)'), 'tickets')
            ->selectSub(DB::table('approval_requests')->where('status', 'pending')->where('expires_at', '>', now())->selectRaw('COUNT(*)'), 'approvals')
            ->selectSub(DB::table('fraud_alerts')->whereIn('state', ['open', 'investigating'])->selectRaw('COUNT(*)'), 'fraud')
            ->selectSub(Deposit::where('environment', $mode)->awaitingReview()->selectRaw('COUNT(*)'), 'deposits');
    }

    /** @return array<string, int> */
    public static function counts(): array
    {
        return array_map(intval(...), (array) self::select(DB::query(), TradingMode::current())->first());
    }
}
