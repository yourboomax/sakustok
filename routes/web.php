<?php

use App\Http\Controllers\Api\CredentialController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\ClientCatalogController;
use App\Http\Controllers\DepositController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicCatalogController;
use App\Http\Controllers\PublicStatusController;
use App\Http\Controllers\SitemapController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/status', PublicStatusController::class)->name('status');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

Route::view('/docs', 'api.docs')->name('docs');
Route::get('/docs/openapi.yaml', fn () => response()->download(
    base_path('docs/openapi.yaml'), 'openapi.yaml', ['Content-Type' => 'application/yaml']
))->name('docs.openapi');
Route::get('/katalog', [PublicCatalogController::class, 'index'])->name('catalog.index');
Route::get('/katalog/{category}', [PublicCatalogController::class, 'category'])
    ->where('category', '[a-z0-9-]{1,40}')->name('catalog.category');
Route::get('/katalog/{category}/{brand}', [PublicCatalogController::class, 'brand'])
    ->where('category', '[a-z0-9-]{1,40}')->where('brand', '[a-z0-9-]{1,40}')->name('catalog.brand');
Route::get('/{page}', [HomeController::class, 'page'])->whereIn('page', ['tentang', 'produk', 'faq', 'kontak', 'ketentuan', 'privasi', 'testimoni'])->name('company.page');
Route::post('/kontak', [HomeController::class, 'contact'])->middleware(['throttle:5,1,contact-store', 'bot:contact'])->name('company.contact');
Route::post('/newsletter', [HomeController::class, 'subscribe'])->middleware(['throttle:5,1,newsletter-store', 'bot:newsletter'])->name('company.subscribe');
Route::post('/testimoni', [HomeController::class, 'testimonial'])->middleware(['auth', 'verified', 'throttle:3,1,testimonials-store', 'bot:testimonial'])->name('company.testimonial');

Route::middleware(['auth', 'verified', 'can:access-panel'])->group(function () {
    Route::get('/dashboard', [MemberController::class, 'index'])->name('dashboard');
    Route::get('/beli', [MemberController::class, 'buy'])->middleware('can:active-account')->name('orders.create');
    Route::post('/favorit', [MemberController::class, 'favorite'])->middleware('throttle:90,1,prices-favorite')->name('prices.favorite');
    Route::get('/riwayat/{order}/beli-lagi', [MemberController::class, 'reorder'])->whereNumber('order')->middleware('can:active-account')->name('orders.repeat');
    Route::post('/order', [MemberController::class, 'order'])->middleware('throttle:30,1,orders-store')->name('orders.store');
    Route::get('/riwayat', [MemberController::class, 'history'])->name('orders.history');
    Route::get('/riwayat/status', [MemberController::class, 'orderStatus'])->middleware('throttle:60,1,order-status')->name('orders.status');
    Route::get('/riwayat/{order}', [MemberController::class, 'orderDetail'])->whereNumber('order')->name('orders.show');
    Route::get('/riwayat/unduh', [MemberController::class, 'export'])->middleware('throttle:10,1,history-csv')->name('orders.export');
    Route::get('/deposit', [DepositController::class, 'create'])->middleware('can:active-account')->name('deposits.create');
    Route::post('/deposit', [DepositController::class, 'store'])->middleware('throttle:5,1,deposits-store')->name('deposits.store');
    Route::get('/deposit/{deposit}/lanjutkan', [DepositController::class, 'continue'])->whereNumber('deposit')->middleware('throttle:10,1,deposits-continue')->name('deposits.continue');
    Route::get('/deposit/riwayat', [DepositController::class, 'history'])->name('deposits.history');
    Route::get('/mutasi', [MemberController::class, 'mutations'])->name('mutations.index');
    Route::get('/daftar-harga', [MemberController::class, 'prices'])->name('prices.index');
    Route::get('/laporan', [MemberController::class, 'report'])->name('reports.index');
    Route::get('/integrasi', [CredentialController::class, 'index'])->name('credentials.index');
    Route::match(['get', 'post'], '/integrasi/playground', [IntegrationController::class, 'playground'])
        ->middleware('throttle:30,1,playground')->middleware('can:active-account')->name('integration.playground');
    Route::get('/integrasi/webhook', [IntegrationController::class, 'monitor'])
        ->middleware('throttle:60,1,webhook-monitor')->name('integration.monitor');
    Route::get('/integrasi/sinkron-katalog', [ClientCatalogController::class, 'download'])->name('client.download');
    Route::get('/integrasi/produk.csv', [ClientCatalogController::class, 'csv'])->middleware('throttle:10,1,client-csv')->name('client.csv');
    Route::post('/integrasi', [CredentialController::class, 'store'])->middleware('throttle:5,1,credentials-store')->name('credentials.store');
    Route::delete('/integrasi/{mode}', [CredentialController::class, 'destroy'])
        ->whereIn('mode', ['production', 'sandbox'])
        ->middleware('throttle:5,1,credentials-revoke')
        ->name('credentials.destroy');
    Route::post('/integrasi/webhook/{delivery}/kirim-ulang', [CredentialController::class, 'resendWebhook'])
        ->whereNumber('delivery')
        ->middleware('throttle:5,1,webhook-resend')
        ->name('webhooks.resend');
});

Route::middleware(['auth', 'can:access-panel'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('can:active-account')->name('profile.update');
    Route::get('/profile/dua-langkah', [\App\Http\Controllers\TwoFactorController::class, 'show'])->name('two-factor.show');
    Route::post('/profile/dua-langkah', [\App\Http\Controllers\TwoFactorController::class, 'confirm'])->middleware('throttle:5,1,2fa-confirm')->name('two-factor.confirm');
    Route::delete('/profile/dua-langkah', [\App\Http\Controllers\TwoFactorController::class, 'destroy'])->middleware('throttle:5,1,2fa-disable')->name('two-factor.destroy');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('can:active-account')->name('profile.destroy');
});

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
