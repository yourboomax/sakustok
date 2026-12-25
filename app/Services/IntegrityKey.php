<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * HMAC untuk bukti pemasok, persetujuan dan pelepasan SN.
 *
 * Kunci diturunkan dari APP_KEY (HKDF, satu kunci per tujuan) dan tidak pernah disimpan di basis
 * data. Orang yang hanya dapat menulis ke basis data tidak dapat membuat ulang MAC yang sah.
 * Verifikasi juga menerima APP_PREVIOUS_KEYS, sehingga rotasi kunci mengikuti kunci enkripsi.
 *
 * Batas: orang yang memegang APP_KEY dan akses tulis basis data dapat memalsukan keduanya.
 */
final class IntegrityKey
{
    public static function mac(string $purpose, array|string $data): string
    {
        return hash_hmac('sha256', self::encode($data), self::derive((string) config('app.key'), $purpose));
    }

    public static function verify(string $purpose, array|string $data, ?string $mac): bool
    {
        if (! is_string($mac) || strlen($mac) !== 64) {
            return false;
        }
        $encoded = self::encode($data);
        foreach ([config('app.key'), ...(array) config('app.previous_keys', [])] as $key) {
            if (is_string($key) && $key !== ''
                && hash_equals(hash_hmac('sha256', $encoded, self::derive($key, $purpose)), $mac)) {
                return true;
            }
        }

        return false;
    }

    private static function derive(string $key, string $purpose): string
    {
        $raw = Str::startsWith($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! is_string($raw) || strlen($raw) < 16) {
            throw new RuntimeException('APP_KEY tidak tersedia untuk pemeriksaan integritas.');
        }

        return hash_hkdf('sha256', $raw, 32, 'sakustok:integrity:v1:'.$purpose);
    }

    // Urutan kunci JSON tidak dijamin sama setelah melewati kolom JSON basis data.
    public static function encode(array|string $data): string
    {
        return is_string($data) ? $data
            : json_encode(self::sorted($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => is_array($item) ? self::sorted($item) : $item, $value);
    }
}
