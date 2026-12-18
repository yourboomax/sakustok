<?php

namespace App\Services;

use App\Jobs\DispatchMemberWebhook;
use App\Models\ApiCredential;
use App\Models\Transaction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class WebhookService
{
    private const BACKOFF = [1, 5, 15, 60, 360, 360, 360];

    public function schedule(Transaction $order): void
    {
        $url = $this->credential($order)?->webhook_url;
        if (! $url) {
            return;
        }
        $this->enqueue($order->id, $url, 1, 0);
    }

    private function credential(Transaction $order): ?ApiCredential
    {
        return ApiCredential::where('user_id', $order->user_id)->where('mode', $order->mode)->first();
    }

    private function enqueue(int $orderId, string $url, int $attempt, int $minutes): void
    {
        $due = now()->addMinutes($minutes);
        $id = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $orderId, 'url' => $url, 'attempt' => $attempt,
            'next_retry_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')->delay($due)->afterCommit();
    }

    public function deliver(int $id): void
    {
        $delivery = DB::table('webhook_deliveries')->where('id', $id)->whereNotNull('next_retry_at')->first();
        if (! $delivery) {
            return;
        }
        $order = Transaction::findOrFail($delivery->transaction_id);
        $credential = $this->credential($order);
        if (! $credential || $credential->webhook_url !== $delivery->url) {
            DB::table('webhook_deliveries')->where('id', $id)->update(['next_retry_at' => null]);

            return;
        }
        $body = json_encode(['data' => $order->memberData()], JSON_THROW_ON_ERROR);
        $status = null;
        $host = parse_url($delivery->url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        // Pin alamat publik yang telah diperiksa agar DNS tidak bisa mengarah ulang ke jaringan privat.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            try {
                $status = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                    ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["$host:443:$ip"]]])
                    ->withHeaders([
                        'X-SakuStok-Event' => 'transaction.updated',
                        'X-SakuStok-Signature' => hash_hmac('sha256', $body, $credential->secret),
                    ])->withBody($body, 'application/json')->post($delivery->url)->status();
            } catch (ConnectionException) {
                $status = null;
            }
        }
        DB::transaction(function () use ($delivery, $status) {
            $ok = $status >= 200 && $status < 300;
            $changed = DB::table('webhook_deliveries')->where('id', $delivery->id)->whereNotNull('next_retry_at')
                ->update(['http_status' => $status, 'delivered_at' => $ok ? now() : null, 'next_retry_at' => null, 'updated_at' => now()]);
            if ($changed && ! $ok && isset(self::BACKOFF[$delivery->attempt - 1])) {
                $this->enqueue($delivery->transaction_id, $delivery->url, $delivery->attempt + 1, self::BACKOFF[$delivery->attempt - 1]);
            }
        });
    }
}
