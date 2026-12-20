<?php

namespace App\Services;

use GuzzleHttp\Client;
use Throwable;

class TelegramTransport
{
    public function __construct(private Client $client) {}

    public function available(): bool
    {
        return ! app()->runningUnitTests() && TradingMode::current() === 'live';
    }

    public function send(string $message): array
    {
        if (! $this->available() || config('telegram_ops.enabled') !== true) {
            return ['nonaktif', 0];
        }
        // Keep token-bearing URLs out of application HTTP events and exception reports.
        try {
            $response = $this->client->post('https://api.telegram.org/bot'.config('telegram_ops.token').'/sendMessage', [
                'json' => ['chat_id' => config('telegram_ops.chat'), 'text' => $message],
                'allow_redirects' => false, 'http_errors' => false, 'proxy' => '',
                'connect_timeout' => 3, 'timeout' => 8,
            ]);
            $status = $response->getStatusCode();
            $body = json_decode((string) $response->getBody(), true);
            if ($status === 429 || ($body['error_code'] ?? null) === 429) {
                $delay = $body['parameters']['retry_after'] ?? 0;

                return ['dibatasi', max(60, is_int($delay) ? $delay : 0)];
            }
            if ($status === 200 && ($body['ok'] ?? null) === true && is_int($body['result']['message_id'] ?? null)) {
                return ['terkirim', 0];
            }

            return ['ditolak', $status >= 500 || $status === 408 ? 60 : 0];
        } catch (Throwable) {
            return ['gagal jaringan', 60];
        }
    }
}
