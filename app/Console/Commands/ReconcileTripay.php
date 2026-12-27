<?php

namespace App\Console\Commands;

use App\Models\Deposit;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDetail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ReconcileTripay extends Command
{
    protected $signature = 'tripay:reconcile {--dry-run} {--review} {--limit=10}';

    protected $description = 'Periksa detail tagihan TriPay dan laporkan deposit yang perlu ditinjau';

    public function handle(TripayDetail $driver, DepositService $service): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25]]);
        if (! $limit) {
            $this->error('Batas harus 1 sampai 25.');

            return self::INVALID;
        }
        if ($this->option('review')) {
            $reviews = Deposit::where('environment', 'live')->where('method', '!=', BinancePay::METHOD)->where('needs_review', true);
            $this->info('Perlu tinjauan di /admin/deposit?review=1 — '.$reviews->count());
            $this->table(['ID', 'Status', 'Cek', 'Hasil terakhir', 'Waktu'], $reviews->orderByDesc('updated_at')
                ->limit($limit)->get(['id', 'status', 'check_count', 'check_result', 'checked_at'])->toArray());

            return self::SUCCESS;
        }
        if (! $driver->enabled()) {
            $this->warn('Rekonsiliasi nonaktif atau konfigurasi belum sesuai.');

            return self::SUCCESS;
        }
        $lock = Cache::lock('sakustok:tripay:reconcile', 300);
        if (! $lock->get()) {
            $this->warn('Pemeriksaan sedang berjalan.');

            return self::SUCCESS;
        }
        try {
            $preview = $this->option('dry-run');
            $rows = Deposit::where('environment', 'live')->where('method', '!=', BinancePay::METHOD)->whereIn('status', ['unpaid', 'expired'])
                ->where('needs_review', false)->whereNotNull('gateway_ref')->where('gateway_ref', '<>', '')
                ->where('created_at', '<=', now()->subMinutes(5))->where('expired_at', '>=', now()->subDay())
                ->where('check_count', '<', DepositService::MAX_RECONCILE_CHECKS)
                // Sisakan pemeriksaan terakhir untuk tenggat agar tagihan panjang tetap bisa dibayar.
                ->where(fn ($q) => $q->where('check_count', '<', DepositService::MAX_RECONCILE_CHECKS - 1)
                    ->orWhere('expired_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes(5)))
                ->where(fn ($q) => $q->where('status', 'unpaid')->orWhereNull('checked_at')
                    ->orWhereColumn('checked_at', '<', 'expired_at')->orWhereIn('check_result', ['network', 'unavailable']))
                ->orderByRaw('coalesce(checked_at, created_at)')->orderBy('id')->limit($limit)->get();
            $counts = [];
            foreach ($rows as $row) {
                $result = $service->reconcile($row, $driver, $preview);
                $counts[$result] = ($counts[$result] ?? 0) + 1;
                $this->line("#{$row->id} $result");
                if (! $preview) {
                    Log::info('tripay.reconcile', ['deposit_id' => $row->id, 'result' => $result]);
                }
            }
            $this->info(($preview ? 'Pratinjau ' : 'Diperiksa ').$rows->count().' '.json_encode($counts));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
