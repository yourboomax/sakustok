<?php

// Jalankan dari direktori Omnisaku. Tidak ada panggilan API atau perubahan aplikasi sumber.
use App\Services\Suppliers\SharedCatalog;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;

if (PHP_SAPI !== 'cli' || $argc !== 2 || ! is_file('bootstrap/app.php') || ! is_file('vendor/autoload.php')) {
    exit(2);
}
umask(0077);
$temp = null;
try {
    $dir = realpath($argv[1]);
    if (! $dir || ! is_dir($dir) || (fileperms($dir) & 0077) !== 0
        || str_starts_with($dir.'/', realpath(getcwd()).'/') || str_starts_with($dir.'/', realpath(__DIR__.'/..').'/')) {
        fwrite(STDERR, "Lokasi ekspor harus direktori privat di luar kedua aplikasi.\n");
        exit(2);
    }

    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    require_once __DIR__.'/../app/Services/Suppliers/SharedCatalog.php';

    $snapshot = Cache::get('digiflazz:price-list:v2');
    $now = now()->getTimestampMs();
    if (! is_array($snapshot) || config('services.digiflazz.testing') !== false
        || ! is_int($snapshot['fetched_at_ms'] ?? null)
        || $snapshot['fetched_at_ms'] > $now + 30000 || $snapshot['fetched_at_ms'] < $now - 5 * 60000) {
        fwrite(STDERR, "Belum ada cache produksi baru. Salinan lama dipertahankan.\n");
        exit(3);
    }
    $payload = SharedCatalog::encode($snapshot, (string) config('services.digiflazz.username'), (string) config('services.digiflazz.api_key'));
    $target = $dir.'/prepaid.signed';
    $temp = tempnam($dir, '.prepaid-');
    if (! $temp || dirname($temp) !== $dir || ! chmod($temp, 0600)
        || file_put_contents($temp, $payload, LOCK_EX) !== strlen($payload) || ! rename($temp, $target)) {
        throw new RuntimeException;
    }
    fwrite(STDOUT, "Salinan katalog diterbitkan.\n");
} catch (Throwable) {
    if (is_string($temp) && is_file($temp)) {
        @unlink($temp);
    }
    fwrite(STDERR, "Ekspor gagal. Periksa direktori privat, konfigurasi sumber, dan format cache.\n");
    exit(1);
}
