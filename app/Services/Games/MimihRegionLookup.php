<?php

namespace App\Services\Games;

use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class MimihRegionLookup implements RegionLookup
{
    private const ENDPOINT = 'https://mimihmarket.com/api/v1/ml-region';

    public function available(): bool
    {
        return config('h2h.mlbb.enabled') === true
            && filled(config('h2h.mlbb.username')) && filled(config('h2h.mlbb.secret'))
            && ! in_array(config('h2h.mlbb.secret'), [config('h2h.key'), config('h2h.catalog_key')], true);
    }

    /** Kontrak HTTPS sesuai https://mimihmarket.com/api-region. Akses terpisah dari akun pembelian. */
    public function lookup(string $player, string $zone): array
    {
        $unavailable = new H2hException('22', 'Region belum bisa diperiksa. Coba lagi nanti.', 503);
        if (! $this->available()) {
            throw $unavailable;
        }
        $username = config('h2h.mlbb.username');
        $ref = 'SKS-ID-'.Str::ulid();
        try {
            $response = Http::withoutRedirecting()->acceptJson()->connectTimeout(3)->timeout(7)->post(self::ENDPOINT, [
                'username' => $username, 'ref_id' => $ref, 'user_id' => $player, 'zone_id' => $zone,
                'sign' => md5($username.config('h2h.mlbb.secret').$ref),
            ]);
        } catch (ConnectionException) {
            throw $unavailable;
        }
        if (! $response->ok() || strlen($response->body()) > 16384) {
            throw $unavailable;
        }
        $data = $response->json('data');
        if (! is_array($data) || ($data['ref_id'] ?? null) !== $ref || ($data['sandbox'] ?? null) !== false) {
            throw $unavailable;
        }
        if (($data['rc'] ?? null) === '54') {
            throw new H2hException('23', 'Akun tidak ditemukan. Periksa User ID dan Server ID.');
        }
        if (($data['rc'] ?? null) !== '00' || ($data['status'] ?? null) !== 'Sukses'
            || ! is_string($data['country_code'] ?? null) || ! preg_match('/\A[A-Z]{2}\z/', $data['country_code'])) {
            throw $unavailable;
        }
        foreach (['nickname', 'region'] as $field) {
            $text = $data[$field] ?? null;
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > 64
                || preg_match('/[\p{Cc}\p{Cf}<>@]|https?:|www\.|(?:wa|t)\.me\/|mimihmarket/iu', $text)) {
                throw $unavailable;
            }
        }

        return ['nickname' => trim($data['nickname']), 'region' => trim($data['region']), 'country_code' => $data['country_code']];
    }
}
