<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

final class DepositPayment
{
    /** Tidak menyimpan instruksi HTML, URL gambar atau isi callback sebagai perintah pembayaran. */
    public static function seal(Deposit $deposit, array $data): ?string
    {
        $value = match ($deposit->method) {
            'QRIS' => $data['qr_string'] ?? null,
            'BRIVA', 'BNIVA' => $data['pay_code'] ?? null,
            default => null,
        };
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || ! self::valid($deposit, $value)) {
            return null;
        }

        return Crypt::encryptString($value);
    }

    /** Pemanggil juga memeriksa pemilik, status, masa berlaku dan bukti tagihan. */
    public static function read(Deposit $deposit): ?string
    {
        if (! $deposit->quote_id || ! is_string($deposit->payment_data)) {
            return null;
        }
        try {
            $value = Crypt::decryptString($deposit->payment_data);
        } catch (DecryptException) {
            return null;
        }

        return self::valid($deposit, $value) ? $value : null;
    }

    /** QR dinamis EMV, CRC-16/CCITT-FALSE mencakup tag 6304 sampai sebelum empat karakter nilai CRC. */
    private static function checksumMatches(string $value): bool
    {
        $crc = 0xFFFF;
        $end = strlen($value) - 4;
        for ($i = 0; $i < $end; $i++) {
            $crc ^= ord($value[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = (($crc << 1) ^ (($crc & 0x8000) ? 0x1021 : 0)) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc) === strtoupper(substr($value, -4));
    }

    private static function valid(Deposit $deposit, string $value): bool
    {
        if (in_array($deposit->method, ['BRIVA', 'BNIVA'], true)) {
            return preg_match('/\A[0-9]{6,32}\z/', $value) === 1;
        }

        return $deposit->method === 'QRIS' && self::validQr($value, DepositAmounts::stored($deposit)?->total());
    }

    public static function validQr(string $value, ?int $total): bool
    {
        $length = strlen($value);
        if ($length > 1800 || ! str_starts_with($value, '000201')
            || ! preg_match('/\A[ -~]+6304[A-Fa-f0-9]{4}\z/', $value)) {
            return false;
        }
        // QR dinamis wajib mengunci nominal rupiah persis seperti total yang disetujui.
        $tags = [];
        for ($i = 0; $i < $length;) {
            $header = substr($value, $i, 4);
            if (strlen($header) !== 4 || ! ctype_digit($header)) {
                return false;
            }
            $tag = substr($header, 0, 2);
            $size = (int) substr($header, 2);
            if (isset($tags[$tag]) || ! $size || $i + 4 + $size > $length) {
                return false;
            }
            $tags[$tag] = substr($value, $i + 4, $size);
            $i += 4 + $size;
        }

        return $total !== null && ($tags['01'] ?? '') === '12' && ($tags['53'] ?? '') === '360'
            && ($tags['58'] ?? '') === 'ID' && array_key_last($tags) === 63
            && strlen($tags[63]) === 4 && in_array($tags['54'] ?? '', [(string) $total, $total.'.00'], true)
            && self::checksumMatches($value);
    }
}
