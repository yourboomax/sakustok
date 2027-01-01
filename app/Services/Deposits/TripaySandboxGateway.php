<?php

namespace App\Services\Deposits;

use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Hanya API Sandbox. Identitas contoh tetap, tanpa menyalin identitas akun atau kunci produksi. */
final class TripaySandboxGateway
{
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
            throw new H2hException('99', 'Koneksi TriPay belum tersedia.', 503);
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
            throw new H2hException('99', 'TriPay belum merespons. Periksa kembali dalam beberapa saat.', 503);
        }

        if (! $response->ok() || $response->json('success') !== true || ! is_array($data = $response->json('data'))) {
            throw new H2hException('99', 'TriPay tidak dapat mengonfirmasi permintaan ini.', 503);
        }

        return $data;
    }

    /** Hanya merchant/payment-channel yang menyatakan kanal aktif. Kalkulator juga memuat kanal nonaktif. */
    public function channels(bool $refresh = false): array
    {
        $key = 'tripay:sandbox:channels:'.hash('sha256', config('h2h.tripay_sandbox.merchant').'|'.config('h2h.tripay_sandbox.key'));
        if (! $refresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        $channels = [];
        $rows = $this->data('merchant/payment-channel', []);
        foreach ($rows as $row) {
            if (! is_array($row) || ($row['active'] ?? null) !== true) {
                continue;
            }
            $code = $row['code'] ?? null;
            $name = $row['name'] ?? null;
            $min = $row['minimum_amount'] ?? 1;
            $max = $row['maximum_amount'] ?? 10_000_000;
            if (! is_string($code) || ! preg_match('/\A[A-Z][A-Z0-9_]{1,39}\z/', $code)
                || ! is_string($name) || ! preg_match('/\A[^<>\x00-\x1f\x7f]{1,100}\z/u', $name) || blank($name)
                || ! is_int($min) || ! is_int($max) || $min < 0 || $min > $max) {
                continue;
            }
            if (isset($channels[$code])) {
                throw new H2hException('99', 'Daftar kanal TriPay belum konsisten. Muat ulang halaman.', 503);
            }
            $amounts = array_values(array_filter(TripaySandbox::AMOUNTS, fn ($n) => $n >= $min && $n <= $max));
            if ($amounts) {
                $channels[$code] = ['code' => $code, 'label' => trim($name), 'kind' => self::kind($code), 'amounts' => $amounts];
            }
        }
        $order = ['qr' => 0, 'bank' => 1, 'wallet' => 2];
        uasort($channels, fn ($a, $b) => [$order[$a['kind']], $a['label']] <=> [$order[$b['kind']], $b['label']]);
        Cache::put($key, $channels, 60);

        return $channels;
    }

    public static function kind(string $method): string
    {
        return match (true) {
            str_starts_with($method, 'QRIS') => 'qr',
            str_ends_with($method, 'VA') => 'bank',
            default => 'wallet',
        };
    }

    public function channel(string $method, int $nominal, bool $refresh = false): array
    {
        $channel = $this->channels($refresh)[$method] ?? null;
        if (! $channel || ! in_array($nominal, $channel['amounts'], true)) {
            throw new H2hException('23', 'Metode tidak tersedia untuk nominal ini. Pilih metode lain.', 409);
        }

        return $channel;
    }

    public function fees(string $method, int $nominal): DepositAmounts
    {
        $rows = $this->data('merchant/fee-calculator', ['code' => $method, 'amount' => $nominal]);
        $fees = $rows[0]['total_fee'] ?? null;
        if (count($rows) !== 1 || ($rows[0]['code'] ?? null) !== $method
            || ! is_int($fees['merchant'] ?? null) || ! is_int($fees['customer'] ?? null)) {
            throw new H2hException('99', 'Biaya pembayaran belum dapat diverifikasi.', 503);
        }

        return DepositAmounts::sandbox($nominal, $fees['customer'], $fees['merchant']);
    }

    public function create(string $ref, string $method, DepositAmounts $amounts, int $expiry): array
    {
        $base = rtrim(config('app.url'), '/');
        $config = config('h2h.tripay_sandbox');
        $amount = $amounts->base();
        $data = $this->data('transaction/create', [
            'method' => $method, 'merchant_ref' => $ref, 'amount' => $amount,
            'customer_name' => 'Pelanggan SakuStok', 'customer_email' => self::EMAIL,
            'order_items' => [['sku' => 'SKS-DEP', 'name' => 'Deposit saldo SakuStok', 'price' => $amount, 'quantity' => 1]],
            'callback_url' => $base.route('tripay.sandbox.callback', [], false),
            'return_url' => $base.route('tripay.sandbox.show', $ref, false),
            'expired_time' => $expiry,
            'signature' => hash_hmac('sha256', $config['merchant'].$ref.$amount, $config['private_key']),
        ]);

        return $this->unpaid($data, $ref, $method, $amounts, $expiry);
    }

    /** Cari satu reservasi yang pernah dikirim. Jalur pemulihan hanya memakai GET. */
    public function recover(string $ref, string $method, DepositAmounts $amounts, int $expiry): array
    {
        $rows = $this->data('merchant/transactions', ['merchant_ref' => $ref, 'per_page' => 2, 'page' => 1]);
        if (count($rows) !== 1 || ! is_array($rows[0] ?? null) || ! is_int($rows[0]['expired_at'] ?? null)) {
            throw new H2hException('99', 'Tagihan belum dapat dicocokkan. Periksa referensi di TriPay.', 409);
        }
        $row = $rows[0];
        $row['expired_time'] = $row['expired_at'];

        return $this->unpaid($row, $ref, $method, $amounts, $expiry, true);
    }

    private function unpaid(array $data, string $ref, string $method, DepositAmounts $amounts, int $requested, bool $recover = false): array
    {
        $expiry = $data['expired_time'] ?? null;
        if (! is_int($expiry) || $expiry < $requested || $expiry > $requested + self::MAX_EXTENSION_SECONDS
            || ! $this->matches($data, $ref, $method, $amounts, $expiry)
            || ($data['status'] ?? null) !== 'UNPAID' || ($data['paid_at'] ?? null) !== null
            || ! is_string($data['reference'] ?? null) || ! preg_match('/\A[A-Za-z0-9_-]{4,100}\z/', $data['reference'])) {
            throw new H2hException('99', 'Rincian tagihan tidak cocok.', 503);
        }

        $kind = self::kind($method);
        if ($recover || $expiry !== $requested || $kind !== 'bank') {
            // Daftar transaksi tidak selalu memuat QR. Cocokkan detail dengan pesanan sebelum menampilkan instruksi.
            $detail = $this->data('transaction/detail', ['reference' => $data['reference']]);
            $base = rtrim(config('app.url'), '/');
            if (! $this->matches($detail, $ref, $method, $amounts, $expiry)
                || ($detail['reference'] ?? null) !== $data['reference']
                || ($kind === 'bank' && ($detail['pay_code'] ?? null) !== ($data['pay_code'] ?? null))
                || ($kind === 'qr' && filled($data['qr_string'] ?? null) && filled($detail['qr_string'] ?? null)
                    && $detail['qr_string'] !== $data['qr_string'])
                || ($detail['status'] ?? null) !== 'UNPAID' || ($detail['paid_at'] ?? null) !== null
                || ($detail['callback_url'] ?? null) !== $base.route('tripay.sandbox.callback', [], false)
                || ($detail['return_url'] ?? null) !== $base.route('tripay.sandbox.show', $ref, false)) {
                throw new H2hException('99', 'Detail tagihan belum cocok. Periksa referensi di TriPay.', 409);
            }
            if ($kind === 'qr' && blank($detail['qr_string'] ?? null)) {
                $detail['qr_string'] = $data['qr_string'] ?? null;
            }
            $data = $detail;
        }

        // TriPay bisa mengirim penanda ini sebagai pengganti QR dinamis. Checkout tetap harus
        // berasal dari detail tagihan dan memuat referensi Sandbox yang sama persis.
        $qr = $data['qr_string'] ?? null;
        $code = match ($kind) {
            'bank' => $data['pay_code'] ?? null,
            'qr' => in_array($qr, [null, '', 'SANDBOX MODE'], true) ? ($data['checkout_url'] ?? null) : $qr,
            default => $data['checkout_url'] ?? null,
        };
        if (! is_string($code) || ! self::validInstruction($method, $code, $amounts->total(), $data['reference'])) {
            throw new H2hException('99', 'Instruksi pembayaran belum dapat diverifikasi.', 409);
        }

        return ['reference' => $data['reference'], 'code' => $code, 'expiry' => $expiry];
    }

    public static function validInstruction(string $method, string $code, int $total, string $reference): bool
    {
        return match (self::kind($method)) {
            'bank' => preg_match('/\A[0-9]{6,32}\z/', $code) === 1,
            'qr' => DepositPayment::validQr($code, $total) || self::checkout($code, $reference),
            default => self::checkout($code, $reference),
        };
    }

    public static function checkout(string $url, string $reference): bool
    {
        return preg_match('/\ADEV-[A-Za-z0-9_-]{4,96}\z/', $reference) === 1
            && $url === 'https://tripay.co.id/checkout/'.$reference;
    }

    private function matches(array $data, string $ref, string $method, DepositAmounts $amounts, int $expiry): bool
    {
        return ($data['merchant_ref'] ?? null) === $ref && ($data['customer_email'] ?? null) === self::EMAIL
            && ($data['payment_method'] ?? null) === $method && ($data['expired_time'] ?? null) === $expiry
            && $amounts->matches($data, 'amount');
    }

    public function detail(string $reference, string $ref, string $method, DepositAmounts $amounts, int $expiry): array
    {
        $data = $this->data('transaction/detail', ['reference' => $reference]);
        if (! $this->matches($data, $ref, $method, $amounts, $expiry) || ($data['reference'] ?? null) !== $reference
            || ! in_array($data['status'] ?? null, ['UNPAID', 'PAID', 'EXPIRED', 'FAILED', 'REFUND'], true)) {
            throw new H2hException('99', 'Status tagihan belum dapat diverifikasi.', 503);
        }

        return [
            'merchant_ref' => $ref, 'reference' => $reference, 'payment_method_code' => $method,
            'total_amount' => $data['amount'], 'fee_customer' => $data['fee_customer'],
            'fee_merchant' => $data['fee_merchant'], 'total_fee' => $data['total_fee'],
            'amount_received' => $data['amount_received'], 'status' => $data['status'], 'paid_at' => $data['paid_at'] ?? null,
        ];
    }
}
