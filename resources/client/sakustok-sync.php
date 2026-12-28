<?php

declare(strict_types=1);

// Simpan skrip dan katalog di luar direktori publik toko. Tidak ada kredensial di berkas ini.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class SakuStokCatalog
{
    private const CATALOGS = ['products', 'services'];

    public static function products(string $body, string $mode, int $margin, string $catalog = 'products'): array
    {
        $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $rows = $response['data'] ?? null;
        $meta = $response['meta'] ?? [];
        $services = $catalog === 'services';
        if (! in_array($catalog, self::CATALOGS, true) || ($response['success'] ?? null) !== true || ($response['code'] ?? null) !== '00'
            || ($meta['mode'] ?? null) !== $mode || ($meta['currency'] ?? null) !== 'IDR'
            || ($meta['price_unit'] ?? null) !== ($services ? 'per_1000' : null)
            || ($meta['full'] ?? null) !== true || ! is_array($rows) || ! array_is_list($rows)
            || ($meta['count'] ?? null) !== count($rows) || $margin < 0 || $margin > 1000000000) {
            throw new RuntimeException('Katalog tidak lengkap, mode atau satuan harga berbeda.');
        }
        // Ganti baris di tempat agar ribuan layanan tidak tersalin sebagai katalog kedua.
        unset($response);
        $seen = [];
        foreach ($rows as &$row) {
            $sku = $row['sku'] ?? null;
            $price = $row['price'] ?? null;
            if (! is_string($sku) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sku) || isset($seen[$sku])
                || ! is_string($row['name'] ?? null) || ! in_array($row['status'] ?? null, ['active', 'inactive'], true)
                || ! is_int($price) || $price < 0 || $price > 10000000000 || ($row['status'] === 'active' && $price === 0)
                || ! is_string($row['category'] ?? '') || ! is_string($row['brand'] ?? '')
                || ($row['price_unit'] ?? null) !== ($services ? 'per_1000' : null)) {
                throw new RuntimeException('Baris produk tidak valid atau SKU ganda.');
            }
            $seen[$sku] = true;
            $row = [
                'sku' => $sku, 'name' => $row['name'], 'category' => $row['category'] ?? null,
                'brand' => $row['brand'] ?? null, ...($services ? self::service($row) : self::package($row)),
                'status' => $row['status'], 'price' => $price, 'retail_price' => $price + $margin,
            ];
        }
        unset($row);

        return $rows;
    }

    private static function package(array $row): array
    {
        $nominal = $row['nominal'] ?? null;
        if (! is_bool($row['needs_zone'] ?? null) || ! is_string($row['region'] ?? '') || isset($row['min_qty'])
            || ($nominal !== null && (! is_array($nominal) || ! is_int($nominal['base'] ?? null) || ! is_int($nominal['bonus'] ?? null)
                || ! is_int($nominal['total'] ?? null) || ! is_string($nominal['unit'] ?? null) || ! in_array($nominal['source'] ?? null, ['name', 'equivalent'], true)))) {
            throw new RuntimeException('Rincian paket tidak valid.');
        }

        return ['region' => $row['region'] ?? null,
            'nominal' => $nominal === null ? null : array_intersect_key($nominal, array_flip(['base', 'bonus', 'total', 'unit', 'source'])),
            'needs_zone' => $row['needs_zone']];
    }

    private static function service(array $row): array
    {
        $min = $row['min_qty'] ?? null;
        $max = $row['max_qty'] ?? null;
        if (($row['category'] ?? null) !== 'social' || ! is_string($row['service'] ?? null) || ! preg_match('/\A[a-z_]{1,32}\z/', $row['service'])
            || ! is_int($min) || ! is_int($max) || $min < 1 || $max < $min || $max > 4294967295 || ! array_key_exists('extra_data', $row)) {
            throw new RuntimeException('Jenis, jumlah atau isian layanan tidak valid.');
        }
        $extra = $row['extra_data'];
        if ($extra !== null) {
            $type = $extra['type'] ?? null;
            if (! in_array($type, ['comments', 'usernames', 'groups', 'keywords', 'hashtags', 'username', 'answer_number', 'media'], true)
                || ! is_string($extra['label'] ?? null) || ! is_string($extra['help'] ?? null)
                || ($extra['multiline'] ?? null) !== in_array($type, ['comments', 'usernames', 'groups', 'keywords', 'hashtags'], true)
                || ($extra['one_line_per_unit'] ?? null) !== in_array($type, ['comments', 'usernames'], true)) {
                throw new RuntimeException('Format isian tambahan tidak dikenal.');
            }
            $extra = array_intersect_key($extra, array_flip(['type', 'label', 'help', 'multiline', 'one_line_per_unit']));
        }

        return ['price_unit' => 'per_1000', 'service' => $row['service'], 'min_qty' => $min, 'max_qty' => $max, 'extra_data' => $extra];
    }

    public static function sync(string $base, string $key, string $secret, string $mode, int $margin, string $directory, string $catalog = 'products'): string
    {
        $base = rtrim($base, '/');
        $parts = parse_url($base);
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! filter_var($base, FILTER_VALIDATE_URL) || ! str_ends_with($base, '/api/v1')
            || ($parts['scheme'] !== 'https' && ! ($parts['scheme'] === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost'], true)))) {
            throw new RuntimeException('Gunakan URL dasar HTTPS tepercaya yang berakhir dengan /api/v1.');
        }
        if (! in_array($mode, ['production', 'sandbox'], true) || ! preg_match('/\Asks_'.($mode === 'sandbox' ? '(?:dev|test)' : 'prod').'_[a-f0-9]{48}\z/', $key)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $secret) || $margin < 0 || $margin > 1000000000 || ! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('Periksa mode, kredensial member, margin dan direktori penyimpanan privat.');
        }
        if (! in_array($catalog, self::CATALOGS, true)) {
            throw new RuntimeException('Pilih katalog products atau services.');
        }
        $file = $directory.'/sakustok-'.$mode.($catalog === 'services' ? '-services' : '').'.json';
        $lock = fopen($file.'.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Sinkronisasi lain sedang berlangsung.');
        }
        $tmp = null;
        try {
            $time = (string) time();
            $headers = ['Accept: application/json', 'X-API-Key: '.$key, 'X-Timestamp: '.$time,
                'X-Signature: '.hash_hmac('sha256', $time.'.', $secret)];
            if (is_file($file)) {
                $old = json_decode((string) file_get_contents($file), true);
                if (($old['base'] ?? null) === $base && ($old['margin'] ?? null) === $margin && ($old['mode'] ?? null) === $mode
                    && is_array($old[$catalog] ?? null) && preg_match('/\A"[a-f0-9]{64}"\z/', $old['etag'] ?? '')) {
                    $headers[] = 'If-None-Match: '.$old['etag'];
                }
                unset($old);
            }
            $curl = curl_init($base.'/'.$catalog);
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30,
            ]);
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status === 304 && count($headers) === 5) {
                return 'Katalog tidak berubah.';
            }
            if ($status !== 200 || ! is_string($body)) {
                throw new RuntimeException('Permintaan katalog gagal (HTTP '.$status.').');
            }
            $items = self::products($body, $mode, $margin, $catalog);
            $etag = '"'.hash('sha256', $body).'"';
            unset($body);
            $json = json_encode([
                'mode' => $mode, 'base' => $base, 'currency' => 'IDR', 'margin' => $margin,
                'etag' => $etag, 'updated_at' => gmdate('c'), $catalog => $items,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // Toko selalu membaca katalog lengkap, termasuk saat cron berhenti di tengah penulisan.
            $tmp = tempnam($directory, '.catalog-');
            if (! $tmp || file_put_contents($tmp, $json) !== strlen($json) || ! rename($tmp, $file)) {
                throw new RuntimeException('Tidak dapat menyimpan katalog.');
            }
            $tmp = null;

            return count($items).($catalog === 'services' ? ' layanan disimpan.' : ' produk disimpan.');
        } finally {
            if ($tmp && is_file($tmp)) {
                unlink($tmp);
            }
            fclose($lock);
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    umask(0077);
    try {
        $catalog = getenv('SAKUSTOK_CATALOG') ?: 'products';
        // Margin per paket tidak berlaku untuk tarif per 1.000.
        $margin = getenv($catalog === 'services' ? 'SAKUSTOK_SERVICE_MARGIN' : 'SAKUSTOK_MARGIN');
        $margin = $margin === false ? '0' : $margin;
        if (! ctype_digit($margin)) {
            throw new RuntimeException('Margin harus berupa rupiah bulat.');
        }
        $result = SakuStokCatalog::sync(
            (string) getenv('SAKUSTOK_BASE_URL'), (string) getenv('SAKUSTOK_API_KEY'),
            (string) getenv('SAKUSTOK_SECRET'), getenv('SAKUSTOK_MODE') ?: 'sandbox',
            (int) $margin, getenv('SAKUSTOK_DIRECTORY') ?: __DIR__, $catalog,
        );
        fwrite(STDOUT, $result.PHP_EOL);
    } catch (Throwable $error) {
        fwrite(STDERR, ($error instanceof RuntimeException ? $error->getMessage() : 'Periksa PHP 8.2, cURL dan respons API.').' Katalog lama tidak ditimpa.'.PHP_EOL);
        exit(1);
    }
}
