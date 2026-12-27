<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Illuminate\Support\Facades\DB;

/**
 * Pertukaran satu arah. Omnisaku menulis JSON bertanda tangan dari cache harga modalnya.
 * Tidak berbagi sesi, database, cache aplikasi, kredensial member, atau saldo member.
 */
final class SharedCatalog
{
    private const MAX_BYTES = 33554432;

    private const STAMP = 'h2h_shared_catalog_v1';

    public static function enabled(): bool
    {
        // Salah ketik tidak boleh diam-diam mengaktifkan polling langsung.
        return config('h2h.shared_account', false) !== false;
    }

    public static function callbackUrl(): ?string
    {
        $origin = rtrim((string) config('app.url'), '/');
        if (config('h2h.shared_account') !== true
            || ! preg_match('~\Ahttps://[a-z0-9.-]+\z~iD', $origin)
            || ! filter_var($origin, FILTER_VALIDATE_URL)
            || ! str_contains($origin, '.')) {
            return null;
        }

        return $origin.'/api/callbacks/digiflazz';
    }

    public static function canSend(): bool
    {
        $key = config('h2h.key');

        return self::callbackUrl() !== null && filled(config('h2h.callback_secret'))
            && is_string($key) && $key !== '' && hash_equals($key, (string) DigiflazzDriver::readKey())
            && config('h2h.catalog_driver') === 'digiflazz' && filled(config('h2h.username'));
    }

    /** Izin pesanan baru mengikuti umur katalog asli. Callback dan pengecekan lama tetap berjalan. */
    public static function syncDue(): bool
    {
        if (! self::enabled()) {
            return true;
        }
        $latest = DB::table('catalog_syncs')->where('source', 'digiflazz')->max('created_at');

        return ! $latest || $latest <= now()->subMinutes(4)->toDateTimeString();
    }

    public static function fresh(): bool
    {
        $stamp = (string) DB::table('settings')->where('key', self::STAMP)->value('value');
        [$ms, $signature] = array_pad(explode('.', $stamp, 2), 2, '');

        return ctype_digit($ms) && self::validTime((int) $ms)
            && hash_equals(self::stamp((int) $ms), $ms.'.'.$signature);
    }

    public static function record(int $ms): void
    {
        $old = DB::table('settings')->where('key', self::STAMP)->lockForUpdate()->value('value');
        if (! self::validTime($ms) || ($old && (int) explode('.', $old, 2)[0] > $ms)) {
            throw new H2hException('99', 'Katalog bersama kedaluwarsa atau lebih lama dari katalog terakhir.');
        }
        DB::table('settings')->updateOrInsert(['key' => self::STAMP], ['value' => self::stamp($ms)]);
    }

    private static function stamp(int $ms): string
    {
        return $ms.'.'.hash_hmac('sha256', "sakustok:catalog-stamp:v1\n".config('h2h.username')."\n".$ms,
            (string) DigiflazzDriver::readKey());
    }

    private static function validTime(int $ms): bool
    {
        $now = now()->getTimestampMs();

        return $ms <= $now + 30000 && $ms > $now - 15 * 60000;
    }

    /** CLI penerbit juga memakai fungsi ini tanpa memuat aplikasi SakuStok. */
    public static function encode(array $snapshot, string $buyer, string $key): string
    {
        if ($buyer === '' || $key === '' || ! is_int($snapshot['fetched_at_ms'] ?? null)
            || ! is_array($snapshot['rows'] ?? null) || ! array_is_list($snapshot['rows']) || ! $snapshot['rows']) {
            throw new \InvalidArgumentException('Sumber katalog tidak lengkap.');
        }
        $allowed = array_flip(['buyer_sku_code', 'product_name', 'brand', 'category', 'seller_name', 'price',
            'stock', 'buyer_product_status', 'seller_product_status', 'unlimited_stock']);
        $payload = json_encode([
            'fetched_at_ms' => $snapshot['fetched_at_ms'],
            'rows' => array_map(fn (array $row) => array_intersect_key($row, $allowed), $snapshot['rows']),
        ], JSON_THROW_ON_ERROR);
        $result = self::sign($payload, $buyer, $key)."\n".$payload;
        if (strlen($result) > self::MAX_BYTES) {
            throw new \LengthException('Katalog terlalu besar.');
        }

        return $result;
    }

    private static function sign(string $payload, string $buyer, string $key): string
    {
        return hash_hmac('sha256', "sakustok:buyer-pricelist:v1\n".$buyer."\n".$payload, $key);
    }

    public static function read(): array
    {
        $file = config('h2h.shared_catalog');
        $key = DigiflazzDriver::readKey();
        $buyer = config('h2h.username');
        if (config('h2h.shared_account') !== true || ! is_string($file) || ! str_starts_with($file, '/')
            || ! $key || ! $buyer || ! is_file($file) || ! is_readable($file)
            || ($permissions = @fileperms($file)) === false || ($permissions & 0077) !== 0
            || str_starts_with((string) realpath($file), (realpath(public_path()) ?: public_path()).DIRECTORY_SEPARATOR)) {
            throw new H2hException('99', 'Salinan privat katalog bersama belum tersedia. Tidak ada permintaan langsung ke pemasok.');
        }
        $raw = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (! is_string($raw) || strlen($raw) > self::MAX_BYTES || strpos($raw, "\n") !== 64
            || ! hash_equals(self::sign(substr($raw, 65), $buyer, $key), substr($raw, 0, 64))) {
            throw new H2hException('99', 'Identitas atau tanda tangan katalog bersama tidak cocok.');
        }

        $data = json_decode(substr($raw, 65), true, 32);
        if (! is_int($data['fetched_at_ms'] ?? null) || ! self::validTime($data['fetched_at_ms'])
            || ! is_array($data['rows'] ?? null) || ! array_is_list($data['rows']) || ! $data['rows']) {
            throw new H2hException('99', 'Katalog bersama kedaluwarsa atau formatnya tidak sesuai.');
        }

        return $data;
    }
}
