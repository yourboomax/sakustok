<?php

use App\Http\Controllers\Api\CredentialController;
use App\Http\Controllers\ClientCatalogController;
use App\Http\Controllers\DepositController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::view('/docs', 'api.docs')->name('docs');
Route::get('/{page}', [HomeController::class, 'page'])->whereIn('page', ['tentang', 'produk', 'faq', 'kontak', 'ketentuan', 'privasi', 'testimoni'])->name('company.page');
Route::post('/kontak', [HomeController::class, 'contact'])->middleware(['throttle:5,1', 'bot:contact'])->name('company.contact');
Route::post('/newsletter', [HomeController::class, 'subscribe'])->middleware(['throttle:5,1', 'bot:newsletter'])->name('company.subscribe');
Route::post('/testimoni', [HomeController::class, 'testimonial'])->middleware(['auth', 'verified', 'throttle:3,1', 'bot:testimonial'])->name('company.testimonial');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [MemberController::class, 'index'])->name('dashboard');
    Route::post('/order', [MemberController::class, 'order'])->middleware('throttle:30,1')->name('orders.store');
    Route::post('/deposit', [DepositController::class, 'store'])->middleware('throttle:5,1')->name('deposits.store');
    Route::get('/integrasi', [CredentialController::class, 'index'])->name('credentials.index');
    Route::get('/integrasi/sinkron-katalog', [ClientCatalogController::class, 'download'])->name('client.download');
    Route::get('/integrasi/produk.csv', [ClientCatalogController::class, 'csv'])->middleware('throttle:10,1,client-csv')->name('client.csv');
    Route::post('/integrasi', [CredentialController::class, 'store'])->middleware('throttle:5,1')->name('credentials.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
