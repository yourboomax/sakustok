<?php

namespace App\Services\Deposits;

use App\Services\H2hException;
use App\Services\IntegrityKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Kurs dalam satuan 1/10.000 rupiah. Tidak ada float untuk nominal, kurs atau konversi. */
final class BinanceRate
{
    public const KEY = 'sakustok:binance:usdt-idr:v2';

    public const MAX_AGE = 900;

    private const SOURCES = [
        'Indodax' => 'https://indodax.com/api/ticker/usdtidr',
        'CoinGecko' => 'https://api.coingecko.com/api/v3/simple/price?ids=tether&vs_currencies=idr&precision=4&include_last_updated_at=true',
    ];

    public static function valid(array $data): bool
    {
        return is_int($data['rate'] ?? null) && $data['rate'] >= 50_000_000 && $data['rate'] <= 1_000_000_000
            && is_string($data['source'] ?? null) && isset(self::SOURCES[$data['source']]) && is_int($data['at'] ?? null)
            && $data['at'] <= now()->timestamp && $data['at'] > now()->timestamp - self::MAX_AGE;
    }

    public function current(): array
    {
        $data = $this->cached();
        if (! $data || now()->timestamp - $data['at'] >= 90) {
            $this->refresh();
            $data = $this->cached();
        }

        return $data ?? throw new H2hException('99', 'Kurs USDT belum tersedia. Pilih metode lain atau coba beberapa menit lagi.', 503);
    }

    public function cached(): ?array
    {
        $item = Cache::get(self::KEY);
        $value = $item['value'] ?? null;

        return is_array($value) && self::valid($value) && is_string($item['mac'] ?? null)
            && IntegrityKey::verify('binance.rate', $value, $item['mac']) ? $value : null;
    }

    public function refresh(): bool
    {
        return Cache::lock(self::KEY.':refresh', 12)->get(function () {
            if (! Cache::add(self::KEY.':attempt', true, 30)) {
                return false;
            }

            return $this->fetch();
        }) === true;
    }

    private function fetch(): bool
    {
        foreach (self::SOURCES as $source => $url) {
            try {
                $response = Http::withoutRedirecting()->acceptJson()->connectTimeout(2)->timeout(4)->get($url);
                if (! $response->ok() || strlen($response->body()) > 16384) {
                    continue;
                }
                if ($source === 'Indodax') {
                    $raw = $response->json('ticker.last');
                    $timestamp = $response->json('ticker.server_time');
                } else {
                    // Pertahankan angka desimal CoinGecko sebagai teks sebelum JSON diurai.
                    $json = preg_replace('/("idr"\s*:\s*)([1-9]\d{3,5}(?:\.\d{1,4})?)(?=\s*[,}])/', '$1"$2"', $response->body(), -1, $matches);
                    if ($matches !== 1 || ! is_string($json)) {
                        continue;
                    }
                    $data = json_decode($json, true)['tether'] ?? null;
                    $raw = $data['idr'] ?? null;
                    $timestamp = $data['last_updated_at'] ?? null;
                }
                // Cache proksi tidak boleh memperpanjang umur kurs. Toleransi jam sumber maksimal 30 detik.
                $now = now()->timestamp;
                if (! is_int($timestamp) || $timestamp > $now + 30 || $timestamp <= $now - self::MAX_AGE) {
                    continue;
                }
                if ((! is_int($raw) && ! is_string($raw)) ||
                    ! preg_match('/\A([1-9]\d{3,5})(?:\.(\d{1,4})0*)?\z/', (string) $raw, $match)) {
                    continue;
                }
                $rate = (int) $match[1] * 10000 + (int) str_pad($match[2] ?? '', 4, '0');
                $value = ['rate' => $rate, 'source' => $source, 'at' => min($timestamp, $now)];
                if (self::valid($value) && $value['at'] >= ($this->cached()['at'] ?? 0)) {
                    Cache::put(self::KEY, ['value' => $value, 'mac' => IntegrityKey::mac('binance.rate', $value)], self::MAX_AGE - ($now - $value['at']));

                    return true;
                }
            } catch (ConnectionException) {
                continue;
            }
        }

        return false;
    }

    /** Selalu bulatkan ke atas sampai 0,01 USDT. Batas masukan menjaga hasil di bawah batas integer 64 bit. */
    public static function cents(int $idr, int $rate, int $bps): int
    {
        if ($idr < 1 || $idr > 10_000_000 || $rate < 50_000_000 || $rate > 1_000_000_000 || $bps < 0 || $bps > 2000) {
            throw new H2hException('23', 'Nominal atau kurs USDT di luar batas.');
        }

        return intdiv($idr * (10000 + $bps) * 100 + $rate - 1, $rate);
    }

    public static function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function summary(int $idr, int $cents): array
    {
        // Tampilkan kurs efektif berdasarkan jumlah akhir yang benar-benar dibayar, termasuk pembulatan.
        $effective = intdiv($idr * 10000 + intdiv($cents, 2), $cents);

        return [
            'usdt' => self::decimal($cents),
            'rate' => 'Rp'.number_format(intdiv($effective, 100), 0, ',', '.').','.str_pad((string) ($effective % 100), 2, '0', STR_PAD_LEFT),
        ];
    }
}
