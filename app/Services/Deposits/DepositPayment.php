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
        $kind = TripayChannels::kind($deposit->method);
        $value = match ($kind) {
            'qr' => $data['qr_string'] ?? null,
            'va', 'store' => $data['pay_code'] ?? null,
            'wallet' => $data['checkout_url'] ?? null,
            default => null,
        };
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || ! self::valid($deposit, $value)) {
            return null;
        }

        if ($kind === 'store') {
            $value = json_encode(['code' => $value, 'cashier' => TripayChannels::cashier($deposit->method)], JSON_THROW_ON_ERROR);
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

        $kind = TripayChannels::kind($deposit->method);
        if ($kind === 'store') {
            $value = json_decode($value, true)['code'] ?? null;
        }
        if (! is_string($value) || ! self::valid($deposit, $value)) {
            return null;
        }

        return $kind === 'wallet' ? route('deposits.wallet', $deposit) : $value;
    }

    public static function cashier(Deposit $deposit): ?int
    {
        if (TripayChannels::kind($deposit->method) !== 'store' || ! is_string($deposit->payment_data)) {
            return null;
        }
        try {
            $fee = json_decode(Crypt::decryptString($deposit->payment_data), true)['cashier'] ?? null;
        } catch (DecryptException) {
            return null;
        }

        return is_int($fee) && $fee >= 0 && $fee <= 10_000_000 ? $fee : null;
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
        return match (TripayChannels::kind($deposit->method)) {
            'va' => preg_match('/\A[0-9]{6,32}\z/', $value) === 1,
            'store' => preg_match('/\A[A-Za-z0-9]{5,40}\z/', $value) === 1,
            'qr' => self::validQr($value, DepositAmounts::stored($deposit)?->total()),
            'wallet' => is_string($deposit->gateway_ref) && preg_match('/\A[A-Za-z0-9_-]{4,100}\z/', $deposit->gateway_ref)
                && $value === $deposit->checkout_url && $value === 'https://tripay.co.id/checkout/'.$deposit->gateway_ref,
            default => false,
        };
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
