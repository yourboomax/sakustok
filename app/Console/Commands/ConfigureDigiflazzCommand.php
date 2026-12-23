<?php

namespace App\Console\Commands;

use App\Services\AdminOperations;
use App\Services\CatalogSyncService;
use App\Services\H2hException;
use App\Services\ImportAllCatalogOffers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class ConfigureDigiflazzCommand extends Command
{
    protected $signature = 'sakustok:digiflazz
        {--margin= : Margin rupiah untuk produk yang diimpor}
        {--catalog-key : Simpan key baca-saja khusus daftar harga dan cek saldo, bukan key transaksi}';

    protected $description = 'Simpan username dan API key Digiflazz di .env server, tarik katalog, lalu impor semua produk.';

    public function handle(ImportAllCatalogOffers $importer, AdminOperations $operations): int
    {
        $margin = $this->input->hasParameterOption('--margin')
            ? $importer->parseMargin($this->option('margin'))
            : $operations->settings()['default_margin'];
        if ($margin === null) {
            $this->error(ImportAllCatalogOffers::INVALID_MARGIN);

            return 1;
        }
        if (! $this->input->isInteractive()) {
            $this->error('Gunakan terminal interaktif agar kredensial tidak tersimpan di riwayat perintah.');

            return self::FAILURE;
        }
        $catalogOnly = (bool) $this->option('catalog-key');
        $username = trim((string) $this->ask('Username Buyer Digiflazz'));
        $key = trim((string) $this->secret($catalogOnly ? 'Key katalog Digiflazz (tidak ditampilkan)' : 'API key Digiflazz (tidak ditampilkan)'));
        foreach (['username' => $username, 'API key' => $key] as $label => $value) {
            if (! preg_match('/\A[A-Za-z0-9_-]{3,128}\z/', $value)) {
                $this->error("Format $label tidak valid. Tidak ada perubahan.");

                return self::FAILURE;
            }
        }
        [$envName, $configName] = $catalogOnly ? ['DIGIFLAZZ_CATALOG_KEY', 'h2h.catalog_key'] : ['DIGIFLAZZ_API_KEY', 'h2h.key'];
        $this->writeEnv(['DIGIFLAZZ_USERNAME' => $username, $envName => $key, 'DIGIFLAZZ_CATALOG_DRIVER' => 'digiflazz']);
        // Proses ini memakai konfigurasi yang sudah dimuat, jadi nilai baru dipasang langsung untuk sinkronisasi pertama.
        $this->laravel['config']->set(['h2h.username' => $username, $configName => $key, 'h2h.catalog_driver' => 'digiflazz']);
        unset($key);
        // Web server membaca cache konfigurasi; perbarui agar kredensial baru dipakai tanpa restart.
        $refreshCache = $this->laravel->configurationIsCached();
        $this->info('Kredensial tersimpan di .env server.');

        try {
            $stats = app(CatalogSyncService::class)->run();
            $this->info("Katalog ditarik: {$stats['received']} penawaran.");
        } catch (H2hException $error) {
            $this->error('Sinkronisasi gagal: '.$error->getMessage());
            if ($refreshCache) {
                Artisan::call('config:cache');
            }

            return self::FAILURE;
        }
        $result = $importer->import(null, $margin);
        $this->info("{$result['created']} produk diimpor dengan margin Rp".number_format($margin, 0, ',', '.').". {$result['skipped']} kode dilewati. {$result['pending_curation']} menunggu kurasi.");
        if ($refreshCache) {
            Artisan::call('config:cache');
        }
        $this->line('Pesanan tetap nonaktif sampai DIGIFLAZZ_WEBHOOK_SECRET dan mode produksi dikonfigurasi.');

        return self::SUCCESS;
    }

    private function writeEnv(array $values): void
    {
        $path = $this->laravel->environmentFilePath();
        $content = file_exists($path) ? (string) file_get_contents($path) : '';
        foreach ($values as $name => $value) {
            $line = $name.'='.$value;
            $pattern = '/^'.preg_quote($name, '/').'=.*$/m';
            $content = preg_match($pattern, $content) ? preg_replace($pattern, $line, $content) : rtrim($content, "\n")."\n".$line."\n";
        }
        $temp = $path.'.tmp';
        file_put_contents($temp, $content, LOCK_EX);
        chmod($temp, 0600);
        rename($temp, $path);
    }
}
