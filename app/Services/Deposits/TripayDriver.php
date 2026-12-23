<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TripayDriver
{
    public function configured(): bool
    {
        return $this->configurationIssue() === null;
    }

    public function configurationIssue(): ?string
    {
        if (config('h2h.tripay.live') !== true) {
            return 'Mode pembayaran produksi belum aktif.';
        }
        foreach (['merchant' => 'Identitas merchant', 'key' => 'Kunci API', 'private_key' => 'Kunci privat'] as $field => $label) {
            $value = config("h2h.tripay.$field");
            if (! is_string($value) || ! filled($value) || preg_match('/[\s\x00-\x20\x7f]/u', $value) !== 0) {
                return $label.' kosong atau formatnya tidak valid.';
            }
        }

        return null;
    }

    /** Bind the returned invoice to its original member, merchant and immutable payment terms. */
    public function invoiceMac(Deposit $deposit): string
    {
        return hash_hmac('sha256', json_encode([
            'sakustok-invoice-v1', config('h2h.tripay.merchant'), $deposit->environment,
            (int) $deposit->user_id, $deposit->merchant_ref, $deposit->gateway_ref, $deposit->method,
            $deposit->amount, $deposit->fee, $deposit->expired_at->timestamp, $deposit->checkout_url,
        ], JSON_THROW_ON_ERROR), config('h2h.tripay.private_key'));
    }

    public function matchesInvoice(Deposit $deposit): bool
    {
        if ($deposit->environment === 'mock') {
            return app()->runningUnitTests();
        }

        return $deposit->environment === 'live' && $this->configured()
            && is_string($deposit->invoice_mac) && hash_equals($this->invoiceMac($deposit), $deposit->invoice_mac);
    }

    public function create(Deposit $deposit, User $user): array
    {
        $config = config('h2h.tripay');
        if (! $this->configured() || $deposit->environment !== 'live' || $deposit->user_id !== $user->id) {
            throw new H2hException('99', 'Konfigurasi tagihan tidak sesuai.', 503);
        }
        $signature = hash_hmac('sha256', $config['merchant'].$deposit->merchant_ref.$deposit->amount, $config['private_key']);
        try {
            $response = Http::withoutRedirecting()->withToken($config['key'])->acceptJson()->connectTimeout(3)->timeout(12)
                ->post('https://tripay.co.id/api/transaction/create', [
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
            || ($data['status'] ?? null) !== 'UNPAID' || ($data['paid_at'] ?? null) !== null
            || ($data['payment_method'] ?? null) !== $deposit->method
            || ($data['customer_email'] ?? null) !== $user->email
            || ($data['expired_time'] ?? null) !== $deposit->expired_at->timestamp
            || ($data['merchant_ref'] ?? null) !== $deposit->merchant_ref
            || ! is_string($data['reference'] ?? null) || ! filled($data['reference']) || strlen($data['reference']) > 100
            || ! is_int($data['fee_customer'] ?? null) || $data['fee_customer'] < 0
            || $data['fee_customer'] > PHP_INT_MAX - $deposit->amount
            || ($data['fee_merchant'] ?? null) !== 0 || ($data['total_fee'] ?? null) !== $data['fee_customer']
            || ($data['amount_received'] ?? null) !== $deposit->amount
            || ($data['amount'] ?? null) !== $deposit->amount + $data['fee_customer']
            || ! is_string($data['checkout_url'] ?? null)
            || strlen($data['checkout_url']) > 255 || ! filter_var($data['checkout_url'], FILTER_VALIDATE_URL)
            || ! str_starts_with($data['checkout_url'], 'https://tripay.co.id/')) {
            throw new H2hException('99', 'Tagihan tidak dapat diverifikasi. Hubungi admin.', 503);
        }

        return $data;
    }
}
