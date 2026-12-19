<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TripayDriver
{
    public function create(Deposit $deposit, User $user): array
    {
        $config = config('h2h.tripay');
        $endpoint = $deposit->environment === 'live' ? 'api' : 'api-sandbox';
        $signature = hash_hmac('sha256', $config['merchant'].$deposit->merchant_ref.$deposit->amount, $config['private_key']);
        try {
            $response = Http::withoutRedirecting()->withToken($config['key'])->acceptJson()->connectTimeout(3)->timeout(12)
                ->post("https://tripay.co.id/$endpoint/transaction/create", [
                    'method' => $deposit->method, 'merchant_ref' => $deposit->merchant_ref,
                    'amount' => $deposit->amount, 'customer_name' => $user->name,
                    'customer_email' => $user->email, 'order_items' => [[
                        'sku' => 'DEPOSIT', 'name' => 'Deposit saldo', 'price' => $deposit->amount, 'quantity' => 1,
                    ]], 'callback_url' => route('callbacks.tripay'), 'return_url' => route('deposits.history'),
                    'expired_time' => $deposit->expired_at->timestamp, 'signature' => $signature,
                ]);
        } catch (ConnectionException) {
            throw new H2hException('99', 'Status tagihan belum jelas. Hubungi admin sebelum mencoba lagi.', 503);
        }
        $data = $response->json('data');
        if (! $response->successful() || $response->json('success') !== true || ! is_array($data)
            || ($data['merchant_ref'] ?? null) !== $deposit->merchant_ref
            || ! is_string($data['reference'] ?? null) || ! filled($data['reference'])
            || ! is_int($data['fee_customer'] ?? null) || $data['fee_customer'] < 0
            || ($data['amount'] ?? null) !== $deposit->amount + $data['fee_customer']
            || ! is_string($data['checkout_url'] ?? null)
            || ! str_starts_with($data['checkout_url'], 'https://tripay.co.id/')) {
            throw new H2hException('99', 'Tagihan tidak dapat diverifikasi. Hubungi admin.', 503);
        }

        return $data;
    }
}
