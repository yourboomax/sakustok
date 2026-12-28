<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\H2hException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Jenis instruksi ditentukan di sini. Ketersediaan dan batas nominal tetap mengikuti merchant. */
final class TripayChannels
{
    public const METHODS = [
        'QRIS2' => 'QRIS', 'QRIS' => 'QRIS by ShopeePay',
        'BNIVA' => 'BNI Virtual Account', 'BRIVA' => 'BRI Virtual Account',
        'MANDIRIVA' => 'Mandiri Virtual Account', 'BCAVA' => 'BCA Virtual Account',
        'PERMATAVA' => 'Permata Virtual Account', 'MUAMALATVA' => 'Muamalat Virtual Account',
        'CIMBVA' => 'CIMB Niaga Virtual Account', 'BSIVA' => 'BSI Virtual Account',
        'OCBCVA' => 'OCBC NISP Virtual Account', 'DANAMONVA' => 'Danamon Virtual Account',
        'BCASVA' => 'BCA Syariah Virtual Account', 'JATIMVA' => 'Bank Jatim Virtual Account',
        'OTHERBANKVA' => 'Bank Lain Virtual Account',
        'OVO' => 'OVO', 'DANA' => 'DANA', 'SHOPEEPAY' => 'ShopeePay',
        'ALFAMART' => 'Alfamart', 'INDOMARET' => 'Indomaret', 'ALFAMIDI' => 'Alfamidi',
    ];

    public static function enabled(): bool
    {
        return config('h2h.tripay.live') === true && config('h2h.tripay.merchant_channels') === true;
    }

    public static function kind(string $code): string
    {
        return match (true) {
            $code === BinancePay::METHOD => 'binance',
            ! isset(self::METHODS[$code]) => 'unknown',
            str_starts_with($code, 'QRIS') => 'qr',
            str_ends_with($code, 'VA') => 'va',
            in_array($code, ['ALFAMART', 'INDOMARET', 'ALFAMIDI'], true) => 'store',
            default => 'wallet',
        };
    }

    /** Biaya di kasir dibayar di luar jumlah yang diverifikasi melalui callback. */
    public static function cashier(string $code): int
    {
        return self::kind($code) === 'store' ? 3000 : 0;
    }

    public static function phone(User $member, string $method): ?string
    {
        if (! in_array(self::kind($method), ['wallet', 'store'], true)) {
            return null;
        }
        $number = preg_replace('/\A\+?62(?=8)/', '0', (string) $member->whatsapp);
        if (preg_match('/\A08[0-9]{7,12}\z/', $number)) {
            return $number;
        }

        throw new H2hException('23', 'Lengkapi nomor WhatsApp di profil sebelum menggunakan metode ini.');
    }

    /** Hanya data kanal yang sudah divalidasi yang disimpan. Tidak ada kunci atau instruksi bayar di cache. */
    public function available(bool $refresh = false): array
    {
        if (! self::enabled() || ! app(TripayDriver::class)->configured()) {
            return [];
        }
        $key = 'tripay:live:channels:'.hash('sha256', config('h2h.tripay.merchant').'|'.config('h2h.tripay.key'));
        if (! $refresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        try {
            $response = Http::withoutRedirecting()->withToken(config('h2h.tripay.key'))
                ->acceptJson()->connectTimeout(2)->timeout(4)
                ->get('https://tripay.co.id/api/merchant/payment-channel');
        } catch (ConnectionException) {
            throw new H2hException('99', 'Kanal pembayaran belum dapat diperiksa. Coba lagi sebentar.', 503);
        }
        $rows = $response->json('data');
        if (! $response->ok() || $response->json('success') !== true || ! is_array($rows) || ! array_is_list($rows)) {
            throw new H2hException('99', 'Daftar pembayaran belum dapat diverifikasi. Coba lagi sebentar.', 503);
        }

        $channels = $seen = [];
        foreach ($rows as $row) {
            $code = $row['code'] ?? null;
            if (! is_string($code) || ! isset(self::METHODS[$code])) {
                continue;
            }
            if (isset($seen[$code])) {
                throw new H2hException('99', 'Daftar pembayaran belum konsisten. Coba lagi sebentar.', 503);
            }
            $seen[$code] = true;
            $kind = self::kind($code);
            $min = $row['minimum_amount'] ?? null;
            $max = $row['maximum_amount'] ?? null;
            if (($row['active'] ?? null) !== true || ($row['type'] ?? null) !== ($kind === 'wallet' ? 'redirect' : 'direct')
                || ! is_int($min) || ! is_int($max) || $min < 1 || $max < $min || $min > 10_000_000) {
                continue;
            }
            // Kanal QRIS tetap ditahan jika merchant membebankan biaya kepada pelanggan.
            $held = $kind === 'qr' && (($row['fee_customer']['flat'] ?? null) !== 0
                || ($row['fee_customer']['percent'] ?? null) !== 0);
            $channels[$code] = ['kind' => $kind, 'min' => $min, 'max' => min(10_000_000, $max), 'held' => $held];
        }
        Cache::put($key, $channels, 60);

        return $channels;
    }

    public function check(string $method, int $base, bool $refresh = false): void
    {
        if (! self::enabled()) {
            return;
        }
        $channel = $this->available($refresh)[$method] ?? null;
        if (! $channel || $channel['held']) {
            throw new H2hException('23', 'Metode ini sedang tidak tersedia. Muat ulang dan pilih metode lain.', 409);
        }
        if ($base < $channel['min'] || $base > $channel['max']) {
            $range = 'Rp'.number_format($channel['min'], 0, ',', '.').' sampai Rp'.number_format($channel['max'], 0, ',', '.');
            throw new H2hException('23', 'Nilai tagihan sebelum biaya kanal harus '.$range.'.');
        }
    }
}
