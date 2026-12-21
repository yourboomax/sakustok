<?php

namespace App\Services;

use App\Jobs\DispatchMemberWebhook;
use App\Models\ApiCredential;
use App\Models\Transaction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WebhookService
{
    private const BACKOFF = [1, 5, 15, 60, 360, 360, 360];

    public function schedule(Transaction $order): void
    {
        $url = $this->credential($order)?->webhook_url;
        if (! $url) {
            return;
        }
        $this->enqueue($order->id, $url, (string) Str::uuid(), 1, 0);
    }

    private function credential(Transaction $order): ?ApiCredential
    {
        if ($order->mode !== 'production' || $order->environment !== TradingMode::current()
            || ($order->environment !== 'live' && ! app()->runningUnitTests())) {
            return null;
        }

        // M2.1 option A: revocation blocks new API calls, not previously accepted orders.
        return ApiCredential::where('user_id', $order->user_id)->where('mode', $order->mode)->first();
    }

    private function enqueue(int $orderId, string $url, string $event, int $attempt, int $minutes): void
    {
        $due = now()->addMinutes($minutes);
        $id = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $orderId, 'url' => $url, 'event_id' => $event, 'attempt' => $attempt,
            'next_retry_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->delay($due)->afterCommit();
    }

    // Satu transaksi final memiliki satu event. Reservasi antrean bukan bukti pengirim mati.
    private function claim(int $id): ?object
    {
        return DB::transaction(function () use ($id) {
            $orderId = DB::table('webhook_deliveries')->where('id', $id)->value('transaction_id');
            if (! $orderId) {
                return null;
            }
            $attempts = DB::table('webhook_deliveries')->where('transaction_id', $orderId)
                ->orderBy('attempt')->lockForUpdate()->get();
            $delivery = $attempts->firstWhere('id', $id);
            if (! $delivery?->next_retry_at || $delivery->claim_token !== null) {
                return null;
            }
            $row = DB::table('webhook_deliveries')->where('id', $id)->whereNull('claim_token');
            if ($attempts->contains(fn ($item) => $item->delivered_at !== null || ($item->http_status >= 200 && $item->http_status < 300))) {
                $row->update(['outcome' => 'superseded', 'next_retry_at' => null, 'updated_at' => now()]);

                return null;
            }
            if ($attempts->contains(fn ($item) => $item->claim_token !== null)) {
                return null;
            }
            $delivery->claim_token = (string) Str::uuid();
            $delivery->event_id ??= $attempts->whereNotNull('event_id')->first()?->event_id ?? (string) Str::uuid();
            $claimed = $row->where('next_retry_at', '<=', now())->update([
                'claim_token' => $delivery->claim_token, 'event_id' => $delivery->event_id, 'updated_at' => now(),
            ]);

            return $claimed === 1 ? $delivery : null;
        }, 3);
    }

    public function deliver(int $id): void
    {
        $delivery = $this->claim($id);
        if (! $delivery) {
            return;
        }
        $order = Transaction::findOrFail($delivery->transaction_id);
        $credential = $this->credential($order);
        if (! $credential || $credential->webhook_url !== $delivery->url) {
            $this->finish($delivery, 'cancelled');

            return;
        }
        $body = json_encode(['data' => $order->memberData()], JSON_THROW_ON_ERROR);
        $host = parse_url($delivery->url, PHP_URL_HOST);
        if (app()->runningUnitTests()) {
            Http::preventStrayRequests();
        }
        $ip = app()->runningUnitTests() ? $host : gethostbyname($host);
        // Pin alamat publik yang telah diperiksa agar DNS tidak bisa mengarah ulang ke jaringan privat.
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            $this->finish($delivery, 'blocked');

            return;
        }
        // Mulai titik ini, crash harus diperlakukan sebagai hasil yang tidak diketahui.
        if (! DB::table('webhook_deliveries')->where('id', $id)->where('claim_token', $delivery->claim_token)
            ->whereNull('post_started_at')->update(['post_started_at' => now(), 'updated_at' => now()])) {
            return;
        }
        try {
            $status = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["$host:443:$ip"]]])
                ->withHeaders([
                    'X-SakuStok-Event' => 'transaction.updated',
                    'X-SakuStok-Event-Id' => $delivery->event_id,
                    'X-SakuStok-Signature' => hash_hmac('sha256', $body, $credential->secret),
                ])->withBody($body, 'application/json')->post($delivery->url)->status();
        } catch (ConnectionException) {
            $this->finish($delivery, 'unknown');

            return;
        }
        $this->finish($delivery, $status >= 200 && $status < 300 ? 'delivered' : 'failed', $status);
    }

    private function finish(object $delivery, string $outcome, ?int $status = null): bool
    {
        return DB::transaction(function () use ($delivery, $outcome, $status) {
            $ok = in_array($outcome, ['delivered', 'confirmed'], true);
            $changed = DB::table('webhook_deliveries')->where('id', $delivery->id)
                ->where('claim_token', $delivery->claim_token)->whereNotNull('next_retry_at')
                ->update(['http_status' => $status, 'delivered_at' => $ok ? now() : null, 'next_retry_at' => null,
                    'claim_token' => null, 'outcome' => $outcome, 'updated_at' => now()]);
            $delay = self::BACKOFF[$delivery->attempt - 1] ?? null;
            if ($changed && ! $ok && $outcome !== 'cancelled' && $delay !== null) {
                $this->enqueue($delivery->transaction_id, $delivery->url, $delivery->event_id, $delivery->attempt + 1, $delay);
            }

            return $changed === 1;
        }, 3);
    }

    /**
     * Majukan jadwal milik member. Pemulihan klaim hanya lewat recoverStopped.
     */
    public function resend(int $id, int $userId): bool
    {
        return DB::transaction(function () use ($id, $userId) {
            // Hanya permintaan manual. Penjadwalan otomatis pesanan lama tetap berjalan.
            ActiveAccount::lock($userId);
            $orderId = DB::table('webhook_deliveries')->join('transactions', 'transactions.id', '=', 'webhook_deliveries.transaction_id')
                ->where('webhook_deliveries.id', $id)->where('transactions.user_id', $userId)
                ->value('transaction_id');
            if (! $orderId) {
                return false;
            }
            // Kunci dalam urutan yang sama seperti claim(). Hanya majukan jadwal yang masih di masa depan.
            $attempts = DB::table('webhook_deliveries')->where('transaction_id', $orderId)
                ->orderBy('attempt')->lockForUpdate()->get();
            $delivery = $attempts->last();
            if (! $delivery || $delivery->id !== $id || $delivery->post_started_at || $delivery->outcome
                || ! $delivery->next_retry_at || $delivery->next_retry_at <= now()->toDateTimeString()
                || $attempts->contains(fn ($row) => $row->claim_token !== null || $row->delivered_at !== null
                    || ($row->http_status >= 200 && $row->http_status < 300)
                    || ($row->id !== $id && $row->next_retry_at !== null))) {
                return false;
            }
            $updated = DB::table('webhook_deliveries')->where('id', $id)->whereNull('claim_token')
                ->whereNull('post_started_at')->where('next_retry_at', '>', now())
                ->update(['next_retry_at' => now(), 'updated_at' => now()]);
            if ($updated !== 1) {
                return false;
            }
            DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->afterCommit();
            DB::table('audit_logs')->insert([
                'action' => 'webhook.manual_resend', 'subject_type' => 'webhook_delivery', 'subject_id' => $id,
                'after' => json_encode(['user_id' => $userId], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return true;
        }, 3);
    }

    public function recoverStopped(int $id, string $token, bool $retryUnknown, bool $received): bool    {
        return DB::transaction(function () use ($id, $token, $retryUnknown, $received) {
            $row = DB::table('webhook_deliveries')->where('id', $id)->where('claim_token', $token)->whereNotNull('next_retry_at');
            $delivery = $row->lockForUpdate()->first();
            if (! $delivery || $delivery->claim_token !== $token) {
                return false;
            }
            if ($delivery->post_started_at !== null) {
                $decision = $received ? 'confirmed' : 'unknown';
                if ($retryUnknown === $received || ! $this->finish($delivery, $decision)) {
                    return false;
                }
            } else {
                if ($retryUnknown || $received) {
                    return false;
                }
                $decision = 'unsent';
                $row->update(['claim_token' => null, 'updated_at' => now()]);
                DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->afterCommit();
            }
            DB::table('audit_logs')->insert([
                'action' => 'webhook.sender_stopped', 'subject_type' => 'webhook_delivery', 'subject_id' => $id,
                'after' => json_encode(['decision' => $decision], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return true;
        });
    }
}
