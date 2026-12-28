<?php

namespace App\Services\Deposits;

use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Hanya API Sandbox. Identitas contoh tetap, tanpa menyalin identitas akun atau kunci produksi. */
final class TripaySandboxGateway
{
    public const METHOD = 'MANDIRIVA';

    private const API = 'https://tripay.co.id/api-sandbox/';

    private const EMAIL = 'sakustok-sandbox@example.com';

    // Sandbox pernah mengembalikan waktu 61 detik lebih panjang. Selisih kecil pun harus dikonfirmasi lewat detail.
    private const MAX_EXTENSION_SECONDS = 120;

    public static function configured(): bool
    {
        $config = config('h2h.tripay_sandbox');
        foreach (['merchant', 'key', 'private_key'] as $name) {
            if (! is_string($config[$name] ?? null) || ! preg_match('/\A[A-Za-z0-9_-]{4,200}\z/', $config[$name])) {
                return false;
            }
        }

        return str_starts_with($config['key'], 'DEV-')
            && $config['key'] !== config('h2h.tripay.key')
            && $config['private_key'] !== config('h2h.tripay.private_key');
    }

    private function client(): PendingRequest
    {
        if (! self::configured()) {
            throw new H2hException('99', 'Koneksi uji belum tersedia.', 503);
        }

        return Http::withoutRedirecting()->withToken(config('h2h.tripay_sandbox.key'))
            ->acceptJson()->connectTimeout(3)->timeout(12);
    }

    private function data(string $path, array $values): array
    {
        try {
            $response = $path === 'transaction/create'
                ? $this->client()->post(self::API.$path, $values)
                : $this->client()->get(self::API.$path, $values);
        } catch (ConnectionException) {
            throw new H2hException('99', 'TriPay Sandbox belum merespons. Periksa kembali dalam beberapa saat.', 503);
        }

        if (! $response->ok() || $response->json('success') !== true || ! is_array($data = $response->json('data'))) {
            throw new H2hException('99', 'TriPay Sandbox tidak dapat mengonfirmasi permintaan ini.', 503);
        }

        return $data;
    }

    public function fees(int $nominal): DepositAmounts
    {
        $rows = $this->data('merchant/fee-calculator', ['code' => self::METHOD, 'amount' => $nominal]);
        $fees = $rows[0]['total_fee'] ?? null;
        if (count($rows) !== 1 || ($rows[0]['code'] ?? null) !== self::METHOD
            || ! is_int($fees['merchant'] ?? null) || ! is_int($fees['customer'] ?? null)) {
            throw new H2hException('99', 'Biaya simulasi belum dapat diverifikasi.', 503);
        }

        return DepositAmounts::quote(DepositTariff::withoutFees(), self::METHOD, $nominal, $fees['customer'], $fees['merchant'], 0);
    }

    public function create(string $ref, DepositAmounts $amounts, int $expiry): array
    {
        $base = rtrim(config('app.url'), '/');
        $config = config('h2h.tripay_sandbox');
        $amount = $amounts->base();
        $data = $this->data('transaction/create', [
            'method' => self::METHOD, 'merchant_ref' => $ref, 'amount' => $amount,
            'customer_name' => 'Simulasi SakuStok', 'customer_email' => self::EMAIL,
            'order_items' => [['sku' => 'SKS-UJI', 'name' => 'Simulasi deposit SakuStok', 'price' => $amount, 'quantity' => 1]],
            'callback_url' => $base.route('tripay.sandbox.callback', [], false),
            'return_url' => $base.route('tripay.sandbox.show', $ref, false),
            'expired_time' => $expiry,
            'signature' => hash_hmac('sha256', $config['merchant'].$ref.$amount, $config['private_key']),
        ]);

        return $this->unpaid($data, $ref, $amounts, $expiry);
    }

    /** Cari satu reservasi yang pernah dikirim. Jalur pemulihan hanya memakai GET. */
    public function recover(string $ref, DepositAmounts $amounts, int $expiry): array
    {
        $rows = $this->data('merchant/transactions', ['merchant_ref' => $ref, 'per_page' => 2, 'page' => 1]);
        if (count($rows) !== 1 || ! is_array($rows[0] ?? null) || ! is_int($rows[0]['expired_at'] ?? null)) {
            throw new H2hException('99', 'Tagihan uji belum dapat dicocokkan. Periksa referensi di TriPay Sandbox.', 409);
        }
        $row = $rows[0];
        $row['expired_time'] = $row['expired_at'];

        return $this->unpaid($row, $ref, $amounts, $expiry, true);
    }

    private function unpaid(array $data, string $ref, DepositAmounts $amounts, int $requested, bool $recover = false): array
    {
        $expiry = $data['expired_time'] ?? null;
        if (! is_int($expiry) || $expiry < $requested || $expiry > $requested + self::MAX_EXTENSION_SECONDS
            || ! $this->matches($data, $ref, $amounts, $expiry)
            || ($data['status'] ?? null) !== 'UNPAID' || ($data['paid_at'] ?? null) !== null
            || ! is_string($data['reference'] ?? null) || ! preg_match('/\A[A-Za-z0-9_-]{4,100}\z/', $data['reference'])
            || ! is_string($data['pay_code'] ?? null) || ! preg_match('/\A[0-9]{6,32}\z/', $data['pay_code'])) {
            throw new H2hException('99', 'Rincian tagihan uji tidak cocok.', 503);
        }

        if ($recover || $expiry !== $requested) {
            // Kedua respons harus menunjuk tagihan dan waktu yang sama sebelum VA boleh tampil.
            $detail = $this->data('transaction/detail', ['reference' => $data['reference']]);
            $base = rtrim(config('app.url'), '/');
            if (! $this->matches($detail, $ref, $amounts, $expiry)
                || ($detail['reference'] ?? null) !== $data['reference'] || ($detail['pay_code'] ?? null) !== $data['pay_code']
                || ($detail['status'] ?? null) !== 'UNPAID' || ($detail['paid_at'] ?? null) !== null
                || ($detail['callback_url'] ?? null) !== $base.route('tripay.sandbox.callback', [], false)
                || ($detail['return_url'] ?? null) !== $base.route('tripay.sandbox.show', $ref, false)) {
                throw new H2hException('99', 'Detail tagihan uji belum cocok. Periksa referensi di TriPay Sandbox.', 409);
            }
        }

        return ['reference' => $data['reference'], 'code' => $data['pay_code'], 'expiry' => $expiry];
    }

    private function matches(array $data, string $ref, DepositAmounts $amounts, int $expiry): bool
    {
        return ($data['merchant_ref'] ?? null) === $ref && ($data['customer_email'] ?? null) === self::EMAIL
            && ($data['payment_method'] ?? null) === self::METHOD && ($data['expired_time'] ?? null) === $expiry
            && $amounts->matches($data, 'amount');
    }

    public function detail(string $reference, string $ref, DepositAmounts $amounts, int $expiry): array
    {
        $data = $this->data('transaction/detail', ['reference' => $reference]);
        if (! $this->matches($data, $ref, $amounts, $expiry) || ($data['reference'] ?? null) !== $reference
            || ! in_array($data['status'] ?? null, ['UNPAID', 'PAID', 'EXPIRED', 'FAILED', 'REFUND'], true)) {
            throw new H2hException('99', 'Status tagihan uji belum dapat diverifikasi.', 503);
        }

        return [
            'merchant_ref' => $ref, 'reference' => $reference, 'payment_method_code' => self::METHOD,
            'total_amount' => $data['amount'], 'fee_customer' => $data['fee_customer'],
            'fee_merchant' => $data['fee_merchant'], 'total_fee' => $data['total_fee'],
            'amount_received' => $data['amount_received'], 'status' => $data['status'], 'paid_at' => $data['paid_at'] ?? null,
        ];
    }
}
