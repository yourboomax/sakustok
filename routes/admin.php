<?php

use App\Http\Controllers\AdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->controller(AdminController::class)
    ->middleware(['auth', 'verified', 'can:admin', 'cache.headers:no_store;private'])->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/member', 'members')->name('members.index');
        Route::get('/member/{member}', 'member')->name('members.show');
        Route::get('/transaksi', 'transactions')->name('transactions.index');
        Route::get('/transaksi/{transaction}', 'transaction')->name('transactions.show');
        Route::get('/deposit', 'deposits')->name('deposits.index');
        Route::get('/produk', 'products')->name('products.index');
        Route::get('/produk/baru', 'product')->name('products.create');
        Route::get('/produk/{product}', 'product')->name('products.show');
        Route::get('/rekonsiliasi', 'reconciliation')->name('reconciliation');
        Route::get('/pengaturan', 'settings')->name('settings');
        Route::get('/company', 'inbox')->name('inbox');
        Route::get('/audit', 'audit')->name('audit');

        Route::middleware('throttle:30,1')->group(function () {
            Route::post('/saldo', 'refresh')->middleware('throttle:5,1,admin-sensitive')->name('balance');
            Route::post('/member/{member}', 'updateMember')->middleware('throttle:5,1,admin-sensitive')->name('members.update');
            Route::post('/transaksi/{transaction}', 'updateTransaction')->middleware('throttle:5,1,admin-sensitive')->name('transactions.update');
            Route::post('/deposit/{deposit}', 'updateDeposit')->name('deposits.update');
            Route::post('/produk/{product?}', 'saveProduct')->name('products.save');
            Route::post('/produk/{product}/seller/restore', 'restoreSeller')->middleware('throttle:5,1,admin-sensitive')->name('sellers.restore');
            Route::post('/produk/{product}/seller/{seller?}', 'saveSeller')->name('sellers.save');
            Route::post('/kategori/{category?}', 'saveCategory')->name('categories.save');
            Route::post('/rekonsiliasi', 'report')->name('report');
            Route::post('/pengaturan', 'configure')->middleware('throttle:5,1,admin-sensitive')->name('configure');
            Route::post('/company', 'company')->name('company');
            Route::post('/company/{action}/{id}', 'moderate')->whereNumber('id')
                ->whereIn('action', ['publish', 'hide', 'unsubscribe', 'handled'])->name('moderate');
        });
    });
