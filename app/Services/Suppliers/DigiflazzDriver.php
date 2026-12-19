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
        ]);
    }

    public function balance(): ?int
    {
        $amount = $this->post('cek-saldo', 'depo', ['cmd' => 'deposit'])['deposit'] ?? null;

        return is_int($amount) && $amount >= 0 ? $amount : null;
    }

    public function pricelist(): array
    {
        return $this->post('price-list', 'pricelist', ['cmd' => 'prepaid']);
    }

    private function post(string $path, string $suffix, array $payload): array
    {
        $username = config('h2h.username');
        $key = config('h2h.key');
        if (! $username || ! $key) {
            throw new H2hException('99', 'Konfigurasi transaksi belum lengkap.', 503);
        }
        try {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(12)
                ->post('https://api.digiflazz.com/v1/'.$path, [
                    ...$payload, 'username' => $username, 'sign' => md5($username.$key.$suffix),
                ]);
            $data = $response->json('data');

            return $response->successful() && is_array($data) ? $data : ['error' => 'invalid_response'];
        } catch (ConnectionException) {
            return ['error' => 'network'];
        }
    }
}
