<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class DigiflazzDriver implements SupplierDriver
{
    public function transact(array $request): array
    {
        if (config('h2h.testing') !== false) {
            throw new H2hException('99', 'Pesanan ke Digiflazz diblokir saat DIGIFLAZZ_TESTING=true.', 503);
        }

        return $this->post('transaction', $request['ref_id'], [
            ...$request, 'testing' => false,
        ], config('h2h.key'));
    }

    public function balance(): ?int
    {
        $amount = $this->post('cek-saldo', 'depo', ['cmd' => 'deposit'], self::readKey())['deposit'] ?? null;

        return is_int($amount) && $amount >= 0 ? $amount : null;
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

    private function post(string $path, string $suffix, array $payload, ?string $key, int $timeout = 12): array
    {
        $username = config('h2h.username');
        if (! $username || ! $key) {
            throw new H2hException('99', 'Konfigurasi transaksi belum lengkap.', 503);
        }
        try {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout($timeout)
                ->post('https://api.digiflazz.com/v1/'.$path, [
                    ...$payload, 'username' => $username, 'sign' => md5($username.$key.$suffix),
                ]);
            $data = $response->json('data');
            if ($response->successful() && is_array($data)) {
                return $data;
            }
            // Penolakan seperti signature (41) atau IP (45) datang sebagai HTTP 400; hanya kode rc yang
            // diteruskan supaya admin tahu penyebabnya tanpa menyimpan isi pesan pemasok.
            $rc = is_array($data) ? ($data['rc'] ?? null) : null;

            return is_string($rc) && preg_match('/\A\d{2}\z/', $rc) ? ['rc' => $rc] : ['error' => 'invalid_response'];
        } catch (ConnectionException) {
            return ['error' => 'network'];
        }
    }
}
