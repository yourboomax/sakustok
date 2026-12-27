<?php

namespace App\Services\Suppliers;

use App\Services\CatalogSyncService;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Services\TransactionProcessor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PartnerNotifications
{
    private const TABLE = 'partner_notifications';

    /** Tidak menyimpan isi notifikasi, tanda tangan, status, nominal, maupun data pengiriman. */
    public function receive(array $message): void
    {
        if ($message['channel'] !== 'h2h') {
            return;
        }
        $event = $message['event'];
        $now = now();
        try {
            // Retry menggunakan UUID lama dengan waktu baru. Jangan mengatur ulang pekerjaan yang sudah diproses.
            DB::table(self::TABLE)->upsert([[
                'event_id' => strtolower($message['id']), 'event' => $event,
                'reference' => $event === 'order.updated' ? $message['data']['reference'] : null,
                'received_at' => $now, 'available_at' => $now, 'processed_at' => $event === 'webhook.test' ? $now : null,
            ]], ['event_id'], ['event_id']);
        } catch (Throwable) {
            throw new H2hException('99', 'Notifikasi belum tersimpan.', 503);
        }
    }

    private function pending(string $event): Builder
    {
        return DB::table(self::TABLE)->where('event', $event)->whereNull('processed_at')->where('available_at', '<=', now());
    }

    public function catalogDue(): bool
    {
        return $this->live() && $this->pending('catalog.updated')->exists()
            && CatalogSyncService::due(SupplierRegistry::OMNISAKU, 1);
    }

    /** Hanya tandai ID yang sudah ada sebelum sinkronisasi. Perubahan baru selama unduhan menunggu putaran berikut. */
    public function sync(CatalogSyncService $sync, string $source): array
    {
        $ids = $source === SupplierRegistry::OMNISAKU && $this->live()
            ? $this->pending('catalog.updated')->oldest('id')->limit(1000)->pluck('id')->all() : [];
        $stats = $sync->run(source: $source);
        if ($ids !== []) {
            DB::table(self::TABLE)->whereIntegerInRaw('id', $ids)->whereNull('processed_at')->update(['processed_at' => now()]);
        }

        return $stats;
    }

    public function process(TransactionProcessor $processor): void
    {
        if (! $this->live()) {
            return;
        }
        $until = now()->addSeconds(35);
        $events = $this->pending('order.updated')->oldest('id')->limit(100)->get()->groupBy('reference');
        foreach ($events as $reference => $batch) {
            if (now()->gte($until)) {
                break;
            }
            $ids = $batch->pluck('id')->all();
            // Klaim kedaluwarsa sendiri jika proses terhenti. Tidak menahan transaksi basis data selama HTTP.
            $delay = min(60, 1 << min(6, (int) $batch->max('attempts')));
            if (! $this->pending('order.updated')->whereIntegerInRaw('id', $ids)
                ->increment('attempts', 1, ['available_at' => now()->addMinutes($delay)])) {
                continue;
            }
            if ($processor->refreshPartnerOrder((string) $reference)) {
                DB::table(self::TABLE)->whereIntegerInRaw('id', $ids)->whereNull('processed_at')->update(['processed_at' => now()]);
            }
        }
    }

    public function summary(): object
    {
        return DB::table(self::TABLE)->selectRaw('MAX(received_at) AS latest, COUNT(*) - COUNT(processed_at) AS pending')->first();
    }

    public function prune(): void
    {
        DB::table(self::TABLE)->where('processed_at', '<', now()->subDays(30))->delete();
    }

    private function live(): bool
    {
        return config('partners.omnisaku.mode') === 'live' && TradingMode::current() === 'live' && OmnisakuDriver::configured();
    }
}
