<?php

use App\Http\Controllers\Admin\ApprovalController;
use App\Http\Controllers\Admin\BinanceController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\PricingController;
use App\Http\Controllers\Admin\ProductMonitorController;
use App\Http\Controllers\Admin\TeamController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\NetworkController;
use App\Http\Controllers\PriceSimulationController;
use App\Http\Controllers\SellerComparisonController;
use App\Http\Controllers\SupplierCatalogController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->controller(AdminController::class)
    ->middleware(['auth', 'verified', 'can:admin', 'admin.2fa', 'cache.headers:no_store;private'])->group(function () {
        Route::get('/', 'index')->middleware('throttle:30,1,admin-finance')->name('index');
        Route::prefix('pengguna')->name('team.')->controller(TeamController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::middleware('throttle:5,1,admin-sensitive')->group(function () {
                Route::post('/undangan', 'store')->name('store');
                Route::post('/undangan/{invitation}/beri-kabar', 'notify')->whereNumber('invitation')->name('notify');
                Route::post('/undangan/{invitation}/setujui', 'approve')->whereNumber('invitation')->name('approve');
                Route::post('/undangan/{invitation}/batalkan', 'revoke')->whereNumber('invitation')->name('revoke');
            });
        });
        Route::prefix('notifikasi')->name('notifications.')->controller(NotificationController::class)->group(function () {
            Route::get('/', 'index')->middleware('throttle:90,1,admin-inbox')->name('index');
            Route::post('/dibaca', 'read')->middleware('throttle:30,1,admin-read')->name('read');
            Route::put('/email', 'email')->middleware('throttle:10,1,admin-mail')->name('email');
        });
        Route::get('/pemasok/{id?}', [SellerComparisonController::class, '__invoke'])->whereNumber('id')->name('sellers');
        Route::prefix('monitoring')->name('monitor.')->controller(MonitoringController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/produk', [ProductMonitorController::class, '__invoke'])->name('products');
            Route::get('/log', 'logs')->name('logs');
            Route::get('/anti-fraud', 'alerts')->name('alerts');
            Route::get('/anti-fraud/{alert}', 'alert')->whereNumber('alert')->name('alerts.show');
            Route::post('/scan', 'scan')->middleware('throttle:3,1,admin-scan')->name('scan');
            Route::post('/anti-fraud/{alert}', 'review')->whereNumber('alert')->middleware('throttle:30,1,admin-review')->name('review');
        });
        Route::get('/premium', 'transfers')->name('transfers.index');
        Route::get('/member', 'members')->name('members.index');
        Route::get('/member/baru', 'memberForm')->name('members.create');
        Route::get('/member/{member}/edit', 'memberForm')->whereNumber('member')->name('members.edit');
        Route::get('/member/{member}', 'member')->name('members.show');
        Route::get('/transaksi', 'transactions')->name('transactions.index');
        Route::get('/transaksi/unduh', 'exportTransactions')->middleware('throttle:10,1,admin-csv')->name('transactions.export');
        Route::get('/transaksi/{transaction}', 'transaction')->name('transactions.show');
        Route::get('/deposit', 'deposits')->name('deposits.index');
        Route::get('/deposit/binance', [BinanceController::class, 'index'])->name('binance.index');
        Route::get('/deposit/unduh', 'exportDeposits')->middleware('throttle:10,1,admin-deposit-csv')->name('deposits.export');
        Route::get('/deposit/aktivasi', 'depositActivation')->name('deposits.activation');
        Route::prefix('katalog')->name('catalog.')->controller(SupplierCatalogController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/kurasi', 'review')->name('review');
            Route::post('/kurasi/{product}', 'hold')->whereNumber('product')->middleware('throttle:5,1,admin-sensitive')->name('hold');
            Route::post('/sinkronisasi', 'sync')->middleware('throttle:5,1,catalog-sync')->name('sync');
            Route::post('/impor-semua', 'importAll')->middleware('throttle:5,1,admin-sensitive')->name('import_all');
            Route::get('/{offer}', 'show')->whereNumber('offer')->name('show');
            Route::post('/{offer}', 'store')->whereNumber('offer')->middleware('throttle:5,1,admin-sensitive')->name('store');
        });
        Route::match(['get', 'post'], '/kalkulator-harga/{product?}', [PriceSimulationController::class, '__invoke'])->whereNumber('product')->name('simulation');
        Route::get('/margin', [PricingController::class, 'index'])->name('pricing.index');
        // Pratinjau dikirim lewat POST. Alamatnya yang dibuka ulang dari riwayat kembali ke formulir.
        Route::get('/margin/pratinjau', fn () => to_route('admin.pricing.index'));
        Route::get('/produk', 'products')->name('products.index');
        Route::get('/produk/massal', 'bulkProducts')->name('products.bulk');
        Route::get('/produk/baru', 'product')->name('products.create');
        Route::get('/produk/seller', 'sellerProducts')->name('products.sellers');
        Route::get('/produk/arsip', 'archivedProducts')->name('products.archived');
        Route::get('/produk/{product}/seller', 'sellerMapping')->whereNumber('product')->name('products.mapping');
        Route::get('/produk/{product}/arsip', 'archiveForm')->whereNumber('product')->name('products.archive.form');
        Route::get('/produk/{product}', 'product')->whereNumber('product')->name('products.show');
        Route::get('/kategori', 'categories')->name('categories.index');
        Route::get('/rekonsiliasi', 'reconciliation')->middleware('throttle:30,1,admin-finance')->name('reconciliation');
        Route::get('/pengumuman', 'announcements')->name('announcements.index');
        Route::post('/pengumuman/{announcement?}', 'saveAnnouncement')->whereNumber('announcement')->middleware('throttle:5,1,admin-sensitive')->name('announcements.save');
        Route::get('/pengaturan', 'settings')->name('settings');
        Route::get('/pengaturan/retensi-log', 'logRetention')->name('retention');
        Route::get('/tiket', [TicketController::class, 'index'])->name('tickets.index');
        Route::get('/tiket/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::get('/company', 'inbox')->name('inbox');
        Route::get('/audit', 'audit')->name('audit');
        Route::get('/persetujuan', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::get('/persetujuan/{approval}/artefak', [ApprovalController::class, 'artifact'])->whereNumber('approval')->middleware('throttle:30,1,admin-artifact')->name('approvals.artifact');

        Route::middleware('throttle:30,1,admin-actions')->group(function () {
            Route::post('/tiket/{ticket}', [TicketController::class, 'reply'])->whereNumber('ticket')->name('tickets.reply');
            Route::patch('/tiket/{ticket}/selesai', [TicketController::class, 'close'])->whereNumber('ticket')->name('tickets.close');
            Route::post('/saldo', 'refresh')->middleware('throttle:5,1,admin-sensitive')->name('balance');
            Route::post('/member', 'storeMember')->middleware('throttle:5,1,admin-sensitive')->name('members.store');
            Route::post('/member/{member}/edit', 'saveMemberProfile')->whereNumber('member')->middleware('throttle:5,1,admin-sensitive')->name('members.profile');
            Route::post('/member/{member}', 'updateMember')->middleware('throttle:5,1,admin-sensitive')->name('members.update');
            Route::post('/transaksi/{transaction}/persetujuan', [ApprovalController::class, 'store'])->middleware('throttle:5,1,admin-sensitive')->name('approvals.store');
            Route::post('/persetujuan/{approval}', [ApprovalController::class, 'decide'])->whereNumber('approval')->middleware('throttle:5,1,admin-sensitive')->name('approvals.decide');
            Route::post('/transaksi/{transaction}/webhook', [ApprovalController::class, 'resendWebhook'])->middleware('throttle:5,1,admin-sensitive')->name('transactions.webhook');
            Route::post('/transaksi/{transaction}', 'updateTransaction')->middleware('throttle:5,1,admin-sensitive')->name('transactions.update');
            Route::put('/deposit/binance/pengaturan', [BinanceController::class, 'settings'])
                ->middleware('throttle:5,1,admin-sensitive')->name('binance.settings');
            Route::post('/deposit/binance/kurs', [BinanceController::class, 'refresh'])
                ->middleware('throttle:2,1,binance-rate')->name('binance.rate');
            Route::post('/deposit/binance/{deposit}', [BinanceController::class, 'propose'])->whereNumber('deposit')
                ->middleware('throttle:5,1,admin-sensitive')->name('binance.propose');
            Route::post('/deposit/aktivasi', 'updateDepositActivation')->middleware('throttle:5,1,admin-sensitive')->name('deposits.activation.update');
            Route::post('/deposit/{deposit}', 'updateDeposit')->whereNumber('deposit')->middleware('throttle:5,1,admin-sensitive')->name('deposits.update');
            // Didaftarkan sebelum /produk/{product?} agar "massal" tidak terbaca sebagai ID produk.
            Route::post('/produk/massal/pratinjau', 'previewBulkProducts')->middleware('throttle:30,1,admin-actions')->name('products.bulk.preview');
            Route::post('/produk/massal', 'applyBulkProducts')->middleware('throttle:5,1,admin-sensitive')->name('products.bulk.apply');
            Route::post('/produk/{id}/arsip', 'archiveProduct')->whereNumber('id')->middleware('throttle:5,1,admin-sensitive')->name('products.archive');
            Route::post('/produk/{id}/pulihkan', 'restoreProduct')->whereNumber('id')->middleware('throttle:5,1,admin-sensitive')->name('products.restore');
            Route::post('/produk/{product?}', 'saveProduct')->name('products.save');
            Route::post('/produk/{product}/seller/restore', 'restoreSeller')->middleware('throttle:5,1,admin-sensitive')->name('sellers.restore');
            Route::post('/produk/{product}/seller/{seller?}', 'saveSeller')->name('sellers.save');
            Route::post('/kategori/{category?}', 'saveCategory')->name('categories.save');
            Route::post('/rekonsiliasi', 'report')->name('report');
            Route::prefix('margin')->name('pricing.')->controller(PricingController::class)->group(function () {
                Route::post('/', 'store')->middleware('throttle:10,1,admin-pricing')->name('brand');
                Route::post('/pratinjau', 'preview')->name('preview');
                Route::post('/hapus', 'destroy')->middleware('throttle:10,1,admin-pricing')->name('remove');
            });
            Route::post('/member/{member}/premium', [NetworkController::class, 'premium'])->whereNumber('member')->middleware('throttle:5,1,admin-sensitive')->name('members.premium');
            Route::post('/member/{member}/pulihkan-spesial', 'restoreSpecial')->whereNumber('member')->middleware('throttle:5,1,admin-sensitive')->name('members.restore-special');
            Route::post('/pengaturan', 'configure')->middleware('throttle:5,1,admin-sensitive')->name('configure');
            Route::post('/pengaturan/tarif-deposit', 'updateDepositTariff')->middleware('throttle:5,1,admin-sensitive')->name('deposit-tariff.update');
            Route::post('/pengaturan/metode-deposit', 'updateDepositMethods')->middleware('throttle:5,1,admin-sensitive')->name('deposit-methods.update');
            Route::post('/pengaturan/retensi-log', 'updateLogRetention')->middleware('throttle:5,1,admin-sensitive')->name('retention.update');
            Route::post('/company', 'company')->name('company');
            Route::post('/company/{action}/{id}', 'moderate')->whereNumber('id')
                ->whereIn('action', ['publish', 'hide', 'unsubscribe', 'handled'])->name('moderate');
        });
    });
