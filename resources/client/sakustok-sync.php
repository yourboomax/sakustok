<?php

declare(strict_types=1);

// Simpan skrip dan katalog di luar direktori publik toko. Tidak ada kredensial di berkas ini.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class SakuStokCatalog
{
    public static function products(string $body, string $mode, int $margin): array
    {
        $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        $rows = $response['data'] ?? null;
        $meta = $response['meta'] ?? [];
        if (($response['success'] ?? null) !== true || ($response['code'] ?? null) !== '00'
            || ($meta['mode'] ?? null) !== $mode || ($meta['currency'] ?? null) !== 'IDR'
            || ($meta['full'] ?? null) !== true || ! is_array($rows) || ! array_is_list($rows)
            || ($meta['count'] ?? null) !== count($rows) || $margin < 0 || $margin > 1000000000) {
            throw new RuntimeException('Katalog tidak lengkap atau mode berbeda.');
        }
        $items = [];
        foreach ($rows as $row) {
            $sku = $row['sku'] ?? null;
            $price = $row['price'] ?? null;
            if (! is_string($sku) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sku) || isset($items[$sku])
                || ! is_string($row['name'] ?? null) || ! is_bool($row['needs_zone'] ?? null)
                || ! in_array($row['status'] ?? null, ['active', 'inactive'], true)
                || ! is_int($price) || $price < 0 || $price > 10000000000 || ($row['status'] === 'active' && $price === 0)
                || ! is_string($row['category'] ?? '') || ! is_string($row['brand'] ?? '') || ! is_string($row['region'] ?? '')
                || ! is_array($row['nominal'] ?? [])) {
                throw new RuntimeException('Baris produk tidak valid atau SKU ganda.');
            }
            $items[$sku] = [
                'sku' => $sku, 'name' => $row['name'], 'category' => $row['category'] ?? null,
                'brand' => $row['brand'] ?? null, 'region' => $row['region'] ?? null, 'nominal' => $row['nominal'] ?? null, 'needs_zone' => $row['needs_zone'], 'status' => $row['status'],
                'price' => $price, 'retail_price' => $price + $margin,
            ];
        }

        return array_values($items);
    }

    public static function sync(string $base, string $key, string $secret, string $mode, int $margin, string $directory): string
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
        $file = $directory.'/sakustok-'.$mode.'.json';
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
                    && is_array($old['products'] ?? null) && preg_match('/\A"[a-f0-9]{64}"\z/', $old['etag'] ?? '')) {
                    $headers[] = 'If-None-Match: '.$old['etag'];
                }
            }
            $curl = curl_init($base.'/products');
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
            $products = self::products($body, $mode, $margin);
            $json = json_encode([
                'mode' => $mode, 'base' => $base, 'currency' => 'IDR', 'margin' => $margin,
                'etag' => '"'.hash('sha256', $body).'"', 'updated_at' => gmdate('c'), 'products' => $products,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // Toko selalu membaca katalog lengkap, termasuk saat cron berhenti di tengah penulisan.
            $tmp = tempnam($directory, '.catalog-');
            if (! $tmp || file_put_contents($tmp, $json) !== strlen($json) || ! rename($tmp, $file)) {
                throw new RuntimeException('Tidak dapat menyimpan katalog.');
            }
            $tmp = null;

            return count($products).' produk disimpan.';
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
        $margin = getenv('SAKUSTOK_MARGIN') === false ? '0' : getenv('SAKUSTOK_MARGIN');
        if (! ctype_digit($margin)) {
            throw new RuntimeException('Margin harus berupa rupiah bulat.');
        }
        $result = SakuStokCatalog::sync(
            (string) getenv('SAKUSTOK_BASE_URL'), (string) getenv('SAKUSTOK_API_KEY'),
            (string) getenv('SAKUSTOK_SECRET'), getenv('SAKUSTOK_MODE') ?: 'sandbox',
            (int) $margin, getenv('SAKUSTOK_DIRECTORY') ?: __DIR__,
        );
        fwrite(STDOUT, $result.PHP_EOL);
    } catch (Throwable $error) {
        fwrite(STDERR, ($error instanceof RuntimeException ? $error->getMessage() : 'Periksa PHP 8.2, cURL dan respons API.').' Katalog lama tidak ditimpa.'.PHP_EOL);
        exit(1);
    }
}
