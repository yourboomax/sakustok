<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class TelegramSignals
{
    public function __construct(private ServiceReadiness $readiness) {}

    // true = incident, false = confirmed healthy, null = insufficient evidence.
    public function read(string $mode, array $policy): array
    {
        $balance = $this->balance($mode, $policy['fresh']);
        $depositLimit = now()->subMinutes($policy['deposit']);
        $signals = [
            'Data saldo belum terverifikasi' => $balance === null,
            'Saldo pemasok rendah' => $balance === null ? null : $balance < $policy['minimum'],
            'Pesanan tertahan' => DB::table('transactions')->where('environment', $mode)
                ->where('mode', 'production')->where('status', 'pending')
                ->where('created_at', '<', now()->subMinutes($policy['order']))->exists(),
            'Deposit tertahan' => DB::table('deposits')->where('environment', $mode)
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'unpaid')->where('expired_at', '<', $depositLimit))
                    ->orWhere(fn ($q) => $q->where('needs_review', true)->where('updated_at', '<', $depositLimit)))->exists(),
        ];

        // The readiness report evaluates production dependencies only.
        if ($mode === 'live') {
            $scan = ServiceReadiness::lastScan();
            $signals['Pemindaian operasional usang'] = ! $scan || $scan->lt(now()->subMinutes(ServiceReadiness::SCAN_MINUTES));
            try {
                $report = $this->readiness->report();
            } catch (Throwable) {
                $report = [];
            }
            foreach (['Pembelian', 'Deposit'] as $service) {
                $group = $report[$service] ?? [];
                $state = $group['state'] ?? null;
                $signals["Data layanan $service belum terverifikasi"] = ! in_array($state, ['Siap', 'Terhambat'], true)
                    || in_array('Belum terverifikasi', array_column($group['checks'] ?? [], 'state'), true);
                $signals["Layanan $service terhambat"] = match ($state) {
                    'Terhambat' => true,
                    'Siap' => false,
                    default => null,
                };
            }
        }

        return $signals;
    }

    private function balance(string $mode, int $minutes): ?int
    {
        $snapshot = json_decode(DB::table('settings')->where('key', 'supplier_balance')->value('value') ?? '', true);
        if (($snapshot['environment'] ?? null) !== $mode || ! is_int($snapshot['amount'] ?? null)
            || $snapshot['amount'] < 0 || ! is_string($snapshot['as_of'] ?? null)) {
            return null;
        }
        try {
            $at = Carbon::createFromFormat('!d/m/Y H:i', $snapshot['as_of'], 'Asia/Jakarta');

            return $at && $at->format('d/m/Y H:i') === $snapshot['as_of']
                && $at->between(now()->subMinutes($minutes), now()) ? $snapshot['amount'] : null;
        } catch (Throwable) {
            return null;
        }
    }
}
