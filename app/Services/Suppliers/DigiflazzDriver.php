<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DigiflazzDriver implements SupplierDriver
{
    public function transact(array $request): array
    {
        return $this->transaction($request);
    }

    public function sendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array
    {
        $cancelled = new RuntimeException('Pengiriman dibatalkan.');
        try {
            return $this->transaction($request, function (PendingRequest $client) use ($lock, $orderId, $allowed, $cancelled) {
                $client->beforeSending(function () use ($lock, $orderId, $allowed, $cancelled) {
                    if (! $lock->permit($orderId, $allowed)) {
                        throw $cancelled;
                    }
                })->withOptions(['progress' => static function ($total, $received, $size, $uploaded) use ($lock) {
                    // Callback boleh menyimpan bukti segera setelah transport mulai mengunggah.
                    if ($uploaded > 0) {
                        $lock->release();
                    }
                }]);
            });
        } catch (RuntimeException $exception) {
            if ($exception !== $cancelled) {
                throw $exception;
            }

            return null;
        } finally {
            // Termasuk pembatalan, gagal koneksi dan handler tanpa progress.
            $lock->release();
        }
    }

    private function transaction(array $request, ?Closure $configure = null): array
    {
        if (config('h2h.testing') !== false) {
            throw new H2hException('99', 'Pesanan ke Digiflazz diblokir saat DIGIFLAZZ_TESTING=true.', 503);
        }

        return $this->post('transaction', $request['ref_id'], [
            ...$request, 'testing' => false,
        ], config('h2h.key'), configure: $configure);
    }

    public function balance(): ?int
    {
        $amount = $this->post('cek-saldo', 'depo', ['cmd' => 'deposit'], self::readKey())['deposit'] ?? null;

        if (! is_int($amount) && ! (is_string($amount) && ctype_digit($amount))) {
            return null;
        }

        $parsed = filter_var($amount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $parsed === false ? null : $parsed;
    }

    public function pricelist(): array
    {
        // Daftar harga penuh berukuran beberapa MB; unduhannya bisa melewati batas 12 detik untuk transaksi.
        return $this->post('price-list', 'pricelist', ['cmd' => 'prepaid'], self::readKey(), 60);
    }

    public static function readKey(): ?string
    {
        return config('h2h.catalog_key') ?: config('h2h.key');
    }

    private function post(string $path, string $suffix, array $payload, ?string $key, int $timeout = 12, ?Closure $configure = null): array
    {
        $username = config('h2h.username');
        if (! $username || ! $key) {
            throw new H2hException('99', 'Konfigurasi transaksi belum lengkap.', 503);
        }
        try {
            $client = Http::withoutRedirecting()->connectTimeout(3)->timeout($timeout);
            if ($configure) {
                $configure($client);
            }
            $response = $client->post('https://api.digiflazz.com/v1/'.$path, [
                ...$payload, 'username' => $username, 'sign' => md5($username.$key.$suffix),
            ]);
            $data = $response->json('data');
            if ($response->successful() && is_array($data)) {
                return $data;
            }
            // Penolakan seperti signature (41) atau IP (45) datang sebagai HTTP 400; isi pesan pemasok
            // tidak disimpan, hanya kode rc supaya admin tahu penyebabnya.
            $rc = is_array($data) ? ($data['rc'] ?? null) : null;
            if (! is_string($rc) || ! preg_match('/\A\d{2}\z/', $rc)) {
                return ['error' => 'invalid_response'];
            }
            if ($path === 'transaction' && $response->status() === 400) {
                return self::rejection($data, $rc);
            }

            return ['rc' => $rc];
        } catch (ConnectionException) {
            return ['error' => 'network'];
        }
    }

    /**
     * Digiflazz mengirim penolakan transaksi sebagai HTTP 400 dengan data yang sama seperti
     * HTTP 200. Pertahankan identitas supaya TransactionProcessor dapat mencocokkan ref_id,
     * customer_no dan SKU, lalu memutuskan dari rc. HTTP 400 tidak pernah boleh menjadi
     * bukti sukses atau tertunda, jadi hanya status Gagal yang diteruskan. Pesan, SN, harga,
     * saldo dan kontak seller dibuang.
     */
    private static function rejection(array $data, string $rc): array
    {
        $kept = ['rc' => $rc];
        foreach (['ref_id', 'customer_no', 'buyer_sku_code'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $kept[$field] = $data[$field];
            }
        }
        if (($data['status'] ?? null) === 'Gagal') {
            $kept['status'] = 'Gagal';
        }

        return $kept;
    }
}
