<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Riwayat webhook satu transaksi, dikelompokkan per event. Setiap event punya nomor urut, hasil dan
 * kelayakan kirim ulang sendiri: event pertama yang sukses tidak menyembunyikan kegagalan event kedua.
 */
class AdminWebhookHistory
{
    /** @return Collection<int, object> percobaan berurutan menurut event, dengan event_no dan resendable */
    public function attempts(Transaction $order, bool $retryOnly): Collection
    {
        $rows = DB::table('webhook_deliveries')->where('transaction_id', $order->id)->orderBy('id')
            ->get(['id', 'event_id', 'attempt', 'http_status', 'outcome', 'delivered_at', 'next_retry_at', 'post_started_at', 'claim_token'])
            ->each(function ($row) {
                $row->claim_prefix = match (true) {
                    $row->claim_token === null => null,
                    strlen($row->claim_token) > 8 => substr($row->claim_token, 0, 8),
                    default => '',
                };
                unset($row->claim_token);
            });
        // Baris lama tanpa event_id milik event pertama.
        $first = $rows->firstWhere('event_id', '!=', null)?->event_id;

        return $rows->groupBy(fn ($row) => $row->event_id ?? $first ?? '')->values()
            ->flatMap(function (Collection $event, int $index) use ($retryOnly) {
                $event = $event->sortBy('attempt')->values();
                $last = $event->last();
                $received = $event->contains(fn ($row) => $row->delivered_at !== null || ($row->http_status >= 200 && $row->http_status < 300)
                    || in_array($row->outcome, ['delivered', 'confirmed', 'superseded'], true));
                $busy = $event->contains(fn ($row) => $row->claim_prefix !== null);
                foreach ($event as $row) {
                    $row->event_no = $index + 1;
                    $row->resendable = $row === $last && $row->event_id !== null && ! $received && ! $busy;
                }
                if (! $retryOnly) {
                    return $event;
                }
                $failed = $last->outcome === 'failed' || ($last->outcome === null && $last->http_status !== null);

                return $failed && ! $received && ! $busy && $event->every(fn ($row) => $row->next_retry_at === null) ? [$last] : [];
            })->values();
    }
}
