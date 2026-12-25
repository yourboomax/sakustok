<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * TOTP RFC 6238 (SHA-1, 6 digit, 30 detik) tanpa dependensi eksternal.
 * Kunci base32, verifikasi toleran satu langkah waktu sebelum/sesudah.
 */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32Encode(random_bytes($bytes));
    }

    public function uri(string $secret, string $email, string $issuer = 'SakuStok H2H'): string
    {
        $label = rawurlencode($issuer.':'.$email);

        return 'otpauth://totp/'.$label.'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30';
    }

    /**
     * Langkah waktu yang cocok dengan kode, atau null. Langkah yang sama atau lebih lama dari
     * $lastStep ditolak, sehingga pemanggil yang menyimpan hasilnya mencegah pemakaian ulang.
     */
    public function step(string $secret, string $code, int $lastStep = 0): ?int
    {
        $code = preg_replace('/\D/', '', $code);
        if ($secret === '' || strlen((string) $code) !== 6) {
            return null;
        }
        $counter = intdiv(now()->getTimestamp(), 30);
        for ($step = $counter - 1; $step <= $counter + 1; $step++) {
            if ($step > $lastStep && hash_equals($this->code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public function code(string $secret, int $counter): string
    {
        $key = $this->base32Decode($secret);
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** @return list<string> */
    public function recoveryCodes(int $count = 8): array
    {
        return array_map(fn () => Str::upper(Str::random(5)).'-'.Str::upper(Str::random(5)), range(1, $count));
    }

    public function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret));
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
