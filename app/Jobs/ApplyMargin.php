<?php

namespace App\Jobs;

use App\Services\AdminAudit;
use App\Services\CatalogRepricer;
use App\Services\CatalogSyncService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Bila job ini terlewat, sinkronisasi katalog berikutnya menerapkan tarif yang sama. */
final class ApplyMargin implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $maxExceptions = 2;

    public function __construct(public string $brand, public int $after = 0, public int $changed = 0)
    {
        $this->onQueue('sync')->afterCommit();
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(CatalogRepricer $repricer): void
    {
        $lock = Cache::lock(CatalogSyncService::LOCK, 90);
        if (! $lock->get()) {
            $this->release(20);

            return;
        }
        try {
            $result = $repricer->run($this->brand, $this->after);
        } finally {
            $lock->release();
        }
        $changed = $this->changed + $result['changed'];
        if ($result['next'] !== null) {
            self::dispatch($this->brand, $result['next'], $changed);

            return;
        }
        AdminAudit::note(null, 'pricing.applied', 'h2h_brand_markup', 0, ['brand' => $this->brand, 'changed' => $changed]);
    }
}
