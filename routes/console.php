<?php

use App\Services\AdminReconciliationService;
use App\Services\CatalogSyncService;
use App\Services\Deposits\DepositService;
use App\Services\FraudMonitor;
use App\Services\H2hException;
use App\Services\TransactionProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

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

Artisan::command('h2h:monitor', function (FraudMonitor $monitor) {
    $count = $monitor->scan();
    $this->info("Pemindaian selesai: $count sinyal terdeteksi.");
})->purpose('Periksa sinyal keamanan dan anomali saldo tanpa mengubah transaksi');

Schedule::command('h2h:monitor')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => app(AdminReconciliationService::class)->record(now('Asia/Jakarta')->subDay()->toDateString()))
    ->name('h2h:reconcile')->timezone('Asia/Jakarta')->dailyAt('00:20')->withoutOverlapping();

Schedule::call(fn () => app(TransactionProcessor::class)->poll())->name('h2h:poll')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(DepositService::class)->expire())->name('h2h:expire')->everyMinute()->withoutOverlapping(5);
Schedule::command('h2h:sync')->everyTenMinutes()->withoutOverlapping(10)
    ->when(fn () => CatalogSyncService::source() === 'digiflazz' && CatalogSyncService::ready());
