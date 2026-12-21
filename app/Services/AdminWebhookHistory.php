<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdminWebhookHistory
{
    public function attempts(Transaction $order, bool $retryOnly): Collection
    {
        $attempts = DB::table('webhook_deliveries')->where('transaction_id', $order->id)
            ->orderBy('attempt')
            ->get(['event_id', 'attempt', 'http_status', 'outcome', 'delivered_at', 'next_retry_at', 'post_started_at', 'claim_token'])
            ->each(function ($row) {
                $row->claim_prefix = match (true) {
                    $row->claim_token === null => null,
                    strlen($row->claim_token) > 8 => substr($row->claim_token, 0, 8),
                    default => '',
                };
                unset($row->claim_token);
            });

        if (! $retryOnly || $attempts->isEmpty()) {
            return $attempts;
        }

        // Satu event per transaksi. Jangan sarankan kirim ulang selama ada bukti penerimaan atau pekerjaan aktif.
        if ($attempts->contains(fn ($row) => $row->delivered_at !== null
            || ($row->http_status >= 200 && $row->http_status < 300)
            || $row->next_retry_at !== null || $row->claim_prefix !== null
            || in_array($row->outcome, ['delivered', 'confirmed', 'superseded'], true))) {
            return collect();
        }

        $last = $attempts->last();
        $failed = $last->outcome === 'failed' || ($last->outcome === null && $last->http_status !== null);

        return $failed ? collect([$last]) : collect();
    }
}
