<?php

use App\Services\AdminEntry;
use App\Services\AdminOperations;
use App\Services\AdminReconciliationService;
use App\Services\CatalogSyncService;
use App\Services\Deposits\DepositService;
use App\Services\FraudMonitor;
use App\Services\H2hException;
use App\Services\ImportAllCatalogOffers;
use App\Services\TransactionProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('admin:alamat', function () {
    $this->line(url(AdminEntry::segment()));
})->purpose('Tampilkan alamat masuk di terminal privat');

Artisan::command('h2h:sync', function (CatalogSyncService $sync) {
    try {
        $this->info('Sumber katalog prabayar: '.CatalogSyncService::source());
        $stats = $sync->run();
        $this->info("Diterima: {$stats['received']}; terpetakan: {$stats['mapped']}; harga berubah: {$stats['repriced']}; SKU tidak tersedia: {$stats['unavailable']}.");

        return 0;
    } catch (H2hException $error) {
        $this->error($error->getMessage());

        return 1;
    }
})->purpose('Tarik katalog prabayar dan perbarui harga SKU terkurasi');

Artisan::command('h2h:import-all {--margin= : Margin rupiah per produk}', function (ImportAllCatalogOffers $importer, AdminOperations $operations) {
    $margin = $this->input->hasParameterOption('--margin')
        ? $importer->parseMargin($this->option('margin'))
        : $operations->settings()['default_margin'];
    if ($margin === null) {
        $this->error(ImportAllCatalogOffers::INVALID_MARGIN);

        return 1;
    }
    $result = $importer->import(null, $margin);
    $this->info("{$result['created']} produk diimpor, {$result['skipped']} kode dilewati.");
})->purpose('Jadikan semua penawaran Digiflazz yang tersedia sebagai produk aktif');

Artisan::command('h2h:settle-stopped {trx_id} {token} {--sender-stopped}', function (TransactionProcessor $processor) {
    if (! $this->option('sender-stopped') || ! $processor->settleStoppedSend($this->argument('trx_id'), $this->argument('token'))) {
        $this->error('Periksa penghentian worker, token, tenggat dan bukti final. Pesanan tidak diubah.');

        return 1;
    }
    $this->info('Pesanan diselesaikan dari bukti final yang tersimpan.');
})->purpose('Selesaikan satu pesanan setelah proses pengirim terbukti berhenti permanen');

Artisan::command('h2h:monitor', function (FraudMonitor $monitor) {
    $count = $monitor->scan();
    $this->info("Pemindaian selesai: $count sinyal terdeteksi.");
})->purpose('Periksa sinyal keamanan dan anomali saldo tanpa mengubah transaksi');

Artisan::command('h2h:score-sellers', function (\App\Services\SellerScoring $scoring) {
    $count = $scoring->scoreAll();
    $this->info("Skor diperbarui untuk $count seller.");
})->purpose('Hitung skor seller dari riwayat upaya transaksi nyata tanpa mengubah urutan');

Schedule::command('h2h:monitor')->everyMinute()->withoutOverlapping(5);

// Cron hosting berjalan tiap 5 atau 6 menit, jadi jadwal harus jatuh di menit kelipatan 30
// (00:20 tidak pernah terpanggil oleh cron */6).
Schedule::call(fn () => app(AdminReconciliationService::class)->record(now('Asia/Jakarta')->subDay()->toDateString()))
    ->name('h2h:reconcile')->timezone('Asia/Jakarta')->dailyAt('00:30')->withoutOverlapping();

Schedule::call(fn () => app(TransactionProcessor::class)->poll())->name('h2h:poll')->everyMinute()->withoutOverlapping(5)
    ->onSuccess(fn () => cache()->put('operations.poll', now()->timestamp, 86400));
Schedule::call(fn () => app(DepositService::class)->expire())->name('h2h:expire')->everyMinute()->withoutOverlapping(5)
    ->onSuccess(fn () => cache()->put('operations.expire', now()->timestamp, 86400));
Schedule::command('h2h:sync')->everyThirtyMinutes()->withoutOverlapping(10)
    ->when(fn () => CatalogSyncService::source() === 'digiflazz' && CatalogSyncService::ready());
Schedule::command('h2h:score-sellers')->hourly()->withoutOverlapping(10);
Schedule::command('tripay:reconcile')->everyMinute()->when(fn () => config('h2h.tripay.reconcile') === true)
    ->withoutOverlapping(5)->runInBackground();
Schedule::command('h2h:telegram')->everyMinute()->withoutOverlapping(5)->runInBackground()
    ->when(fn () => config('telegram_ops.enabled') === true);
