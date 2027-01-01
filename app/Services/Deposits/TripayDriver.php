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

        if (str_starts_with(strtoupper(config('h2h.tripay.key')), 'DEV-')
            || config('h2h.tripay.private_key') === config('h2h.tripay_sandbox.private_key')) {
            return 'Kunci uji tidak dapat dipakai untuk pembayaran produksi.';
        }

        return null;
    }

    /** Ambil total biaya dalam rupiah untuk kode dan nominal yang dipilih. Tidak membuat tagihan. */
    public function fees(string $method, int $base): array
    {
        if ($method === BinancePay::METHOD || ! $this->configured() || ! isset(DepositMethods::configured()[$method])) {
            throw new H2hException('99', 'Metode pembayaran belum siap.', 503);
        }
        try {
            $response = Http::withoutRedirecting()->withToken(config('h2h.tripay.key'))
                ->acceptJson()->connectTimeout(2)->timeout(5)
                ->get('https://tripay.co.id/api/merchant/fee-calculator', ['code' => $method, 'amount' => $base]);
        } catch (ConnectionException) {
            throw new H2hException('99', 'Biaya belum bisa diperiksa. Coba lagi sebentar.', 503);
        }
        $rows = $response->json('data');
        $fees = $rows[0]['total_fee'] ?? null;
        if (! $response->ok() || $response->json('success') !== true || ! is_array($rows) || ! array_is_list($rows)
            || count($rows) !== 1 || ($rows[0]['code'] ?? null) !== $method
            || ! is_int($fees['merchant'] ?? null) || ! is_int($fees['customer'] ?? null)) {
            throw new H2hException('99', 'Biaya metode ini belum dapat diverifikasi. Coba lagi atau pilih metode lain.', 503);
        }

        return ['customer' => $fees['customer'], 'merchant' => $fees['merchant']];
    }

    /** Bind the returned invoice to its original member, merchant and immutable payment terms. */
    public function invoiceMac(Deposit $deposit): string
    {
        $quoted = $deposit->quote_id !== null;

        return hash_hmac('sha256', json_encode([
            $quoted ? 'sakustok-invoice-v2' : 'sakustok-invoice-v1', config('h2h.tripay.merchant'), $deposit->environment,
            (int) $deposit->user_id, $deposit->merchant_ref, $deposit->gateway_ref, $deposit->method,
            $deposit->amount, $deposit->fee, $deposit->expired_at->timestamp, $deposit->checkout_url,
            ...($quoted ? [$deposit->quote_id, $deposit->terms_accepted_at?->timestamp, $deposit->admin_fee,
                $deposit->deduction_bps, $deposit->deduction, $deposit->merchant_fee,
                $deposit->unique_code, $deposit->payment_data] : []),
        ], JSON_THROW_ON_ERROR), config('h2h.tripay.private_key'));
    }

    public function matchesInvoice(Deposit $deposit): bool
    {
        if ($deposit->method === BinancePay::METHOD || $deposit->manual_submitted_at || ! DepositAmounts::stored($deposit)) {
            return false;
        }
        if ($deposit->environment === 'mock') {
            return app()->runningUnitTests();
        }

        return $deposit->environment === 'live' && $this->configured()
            && is_string($deposit->invoice_mac) && hash_equals($this->invoiceMac($deposit), $deposit->invoice_mac);
    }

    public function create(Deposit $deposit, User $user): array
    {
        $config = config('h2h.tripay');
        if ($deposit->method === BinancePay::METHOD || ! $this->configured() || $deposit->environment !== 'live' || $deposit->user_id !== $user->id) {
            throw new H2hException('99', 'Konfigurasi tagihan tidak sesuai.', 503);
        }
        $amounts = DepositAmounts::stored($deposit);
        if (! $amounts) {
            throw new H2hException('23', 'Rincian tagihan tidak valid.', 409);
        }
        $phone = TripayChannels::phone($user, $deposit->method);
        $signature = hash_hmac('sha256', $config['merchant'].$deposit->merchant_ref.$amounts->base(), $config['private_key']);
        try {
            $response = Http::withoutRedirecting()->withToken($config['key'])->acceptJson()->connectTimeout(3)->timeout(12)
                ->post('https://tripay.co.id/api/transaction/create', [
                    'method' => $deposit->method, 'merchant_ref' => $deposit->merchant_ref,
                    'amount' => $amounts->base(), 'customer_name' => $user->name,
                    ...($phone !== null ? ['customer_phone' => $phone] : []),
                    'customer_email' => $user->email, 'order_items' => [[
                        'sku' => 'DEPOSIT', 'name' => 'Deposit saldo', 'price' => $amounts->base(), 'quantity' => 1,
                    ]], 'callback_url' => route('callbacks.tripay'), 'return_url' => route('deposits.show', $deposit),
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
            || ! is_int($data['fee_customer'] ?? null)
            || ! $amounts->matches($data, 'amount')
            || ! is_string($data['checkout_url'] ?? null)
            || strlen($data['checkout_url']) > 255 || ! filter_var($data['checkout_url'], FILTER_VALIDATE_URL)
            || ! str_starts_with($data['checkout_url'], 'https://tripay.co.id/')) {
            throw new H2hException('99', 'Tagihan tidak dapat diverifikasi. Hubungi admin.', 503);
        }

        return $data;
    }
}
