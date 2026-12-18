<?php

use App\Services\AdminReconciliationService;
use App\Services\CatalogService;
use App\Services\Deposits\DepositService;
use App\Services\Suppliers\SupplierDriver;
use App\Services\TransactionProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('h2h:sync', function (CatalogService $catalog, SupplierDriver $driver) {
    $catalog->sync($driver);
    $this->info('Harga produk yang dipetakan telah diperbarui.');
});

Schedule::call(fn () => app(AdminReconciliationService::class)->record(now('Asia/Jakarta')->subDay()->toDateString()))
    ->name('h2h:reconcile')->timezone('Asia/Jakarta')->dailyAt('00:20')->withoutOverlapping();

Schedule::call(fn () => app(TransactionProcessor::class)->poll())->name('h2h:poll')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(DepositService::class)->expire())->name('h2h:expire')->everyMinute()->withoutOverlapping(5);
Schedule::command('h2h:sync')->everyTenMinutes()->withoutOverlapping(10)->when(fn () => config('h2h.driver') === 'digiflazz');
