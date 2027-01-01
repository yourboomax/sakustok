<?php

use App\Http\Controllers\Api\CredentialController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\ClientCatalogController;
use App\Http\Controllers\DepositController;
use App\Http\Controllers\DigitalDeliveryController;
use App\Http\Controllers\GameCheckController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MemberInsightController;
use App\Http\Controllers\NetworkController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicCatalogController;
use App\Http\Controllers\PublicStatusController;
use App\Http\Controllers\ResellerToolController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\TripaySandboxController;
use App\Http\Controllers\TwoFactorController;
use App\Services\MemberInsights;
use App\Support\CategoryLabel;
use App\Support\Seo;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/status', PublicStatusController::class)->name('status');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

Route::view('/docs', 'api.docs')->name('docs');
// Hosting dapat memutus permintaan berakhiran .yaml sebelum mencapai Laravel.
$downloadOpenApi = static fn () => response()->download(
    base_path('docs/openapi.yaml'), 'openapi.yaml', ['Content-Type' => 'application/yaml']
);
Route::get('/docs/openapi', $downloadOpenApi)->name('docs.openapi');
Route::get('/docs/openapi.yaml', $downloadOpenApi);
Route::view('/docs/{topic}', 'api.docs')->whereIn('topic', array_keys(Seo::DOC_TOPICS))->name('docs.topic');
Route::get('/katalog', [PublicCatalogController::class, 'index'])->name('catalog.index');
Route::get('/katalog/{category}', [PublicCatalogController::class, 'category'])
    ->where('category', '[a-z0-9-]{1,40}')->name('catalog.category');
Route::get('/katalog/{category}/{brand}', [PublicCatalogController::class, 'brand'])
    ->where('category', '[a-z0-9-]{1,40}')->where('brand', '[a-z0-9-]{1,40}')->name('catalog.brand');
Route::get('/produk/{type}', [HomeController::class, 'products'])->whereIn('type', array_keys(CategoryLabel::TYPES))->name('products.type');
Route::get('/harga', [PublicCatalogController::class, 'prices'])->name('prices.public');
Route::get('/{page}', [HomeController::class, 'page'])->whereIn('page', array_diff(array_keys(Seo::companyPages()), ['harga']))->name('company.page');
Route::post('/kontak', [HomeController::class, 'contact'])->middleware(['throttle:5,1,contact-store', 'bot:contact'])->name('company.contact');
Route::post('/newsletter', [HomeController::class, 'subscribe'])->middleware(['throttle:5,1,newsletter-store', 'bot:newsletter'])->name('company.subscribe');
Route::post('/testimoni', [HomeController::class, 'testimonial'])->middleware(['auth', 'verified', 'throttle:3,1,testimonials-store', 'bot:testimonial'])->name('company.testimonial');

// Verifikator dengan undangan hanya mendapat simulasi tersendiri, tanpa sesi member atau hak atas saldo.
Route::prefix('deposit/verifikasi-tripay')->name('tripay.sandbox.')->controller(TripaySandboxController::class)
    ->where(['ref' => 'SKS-(?:DEP|UJI)-[0-9A-HJKMNP-TV-Z]{26}'])->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/akses', 'invite')->middleware(['signed', 'throttle:12,1,tripay-invite'])->name('invite');
        Route::post('/rincian', 'review')->middleware('throttle:10,1,tripay-preview')->name('review');
        Route::post('/tagihan', 'store')->middleware('throttle:4,1,tripay-create')->name('store');
        Route::get('/{ref}', 'show')->name('show');
        Route::post('/{ref}/status', 'refresh')->middleware('throttle:10,1,tripay-status')->name('refresh');
    });

Route::middleware(['auth', 'verified', 'can:access-panel'])->group(function () {
    Route::view('/panduan/printer', 'member.printer')->name('tools.printer');
    Route::prefix('panduan')->middleware('cache.headers:no_store;private')->name('member.')->group(function () {
        Route::get('/{page}', [HomeController::class, 'guide'])->whereIn('page', ['ketentuan', 'faq', 'kontak', 'cara-kerja'])->name('guide');
        Route::post('/kontak', [HomeController::class, 'contact'])->middleware(['throttle:5,1,contact-store', 'bot:contact'])->name('contact');
        Route::get('/status', PublicStatusController::class)->name('status');
        Route::view('/api/{topic?}', 'api.docs')->whereIn('topic', array_keys(Seo::DOC_TOPICS))->name('docs');
    });
    Route::middleware('can:reseller')->group(function () {
        Route::get('/panduan/reseller', [ResellerToolController::class, 'guide'])->name('tools.guide');
        Route::get('/alat/kalkulator', [ResellerToolController::class, 'calculator'])->name('tools.calculator');
        Route::get('/alat/pengingat-saldo', [ResellerToolController::class, 'reminder'])->name('tools.balance');
        Route::put('/alat/pengingat-saldo', [ResellerToolController::class, 'saveReminder'])->middleware('throttle:10,1,reminder')->name('tools.balance.save');
        Route::delete('/alat/pengingat-saldo', [ResellerToolController::class, 'clearReminder'])->middleware('throttle:10,1,reminder')->name('tools.balance.clear');
        Route::controller(TicketController::class)->group(function () {
            Route::get('/pembuatan-website', 'website')->name('website.index');
            Route::post('/pembuatan-website', 'store')->middleware('throttle:3,5,website')->name('website.store');
            Route::get('/bantuan', 'index')->name('tickets.index');
            Route::get('/bantuan/baru', 'create')->name('tickets.create');
            Route::post('/bantuan', 'store')->middleware('throttle:5,5,ticket-open')->name('tickets.store');
            Route::get('/bantuan/{ticket}', 'show')->whereNumber('ticket')->name('tickets.show');
            Route::post('/bantuan/{ticket}', 'reply')->whereNumber('ticket')->middleware('throttle:10,1,ticket-reply')->name('tickets.reply');
            Route::patch('/bantuan/{ticket}/selesai', 'close')->whereNumber('ticket')->middleware('throttle:10,1,ticket-close')->name('tickets.close');
        });
        Route::controller(GameCheckController::class)->group(function () {
            Route::get('/alat/cek-region-mlbb', 'show')->name('tools.region');
            Route::post('/alat/cek-region-mlbb', 'check')->middleware('throttle:8,1,game-check')->name('tools.region.check');
            Route::post('/alat/cek-region-mlbb/pilih', 'select')->name('tools.region.select');
            Route::delete('/alat/cek-region-mlbb', 'clear')->name('tools.region.clear');
        });
        Route::view('/alat/2fa-live', 'member.authenticator')->name('tools.authenticator');
        Route::view('/profile/pin', 'profile.pin')->name('pin.edit');
        Route::put('/profile/pin', [NetworkController::class, 'changePin'])->middleware('throttle:5,5,pin-verify')->name('pin.save');
        Route::get('/premium/downline', [NetworkController::class, 'index'])->name('network.index');
        Route::post('/premium/downline', [NetworkController::class, 'preview'])->middleware('throttle:10,1,network-preview')->name('network.preview');
        Route::post('/premium/downline/gabung', [NetworkController::class, 'join'])->middleware('throttle:5,1,network-join')->name('network.join');
        Route::delete('/premium/downline', [NetworkController::class, 'leave'])->middleware('throttle:5,1,network-leave')->name('network.leave');
        Route::controller(TransferController::class)->group(function () {
            Route::get('/premium/transfer', 'index')->name('transfers.index');
            Route::get('/premium/voucher', 'index')->name('vouchers.create');
            Route::post('/premium/periksa', 'review')->middleware('throttle:15,1,transfer-review')->name('transfers.review');
            Route::get('/premium/periksa/{id}', 'check')->whereUuid('id')->name('transfers.check');
            Route::post('/premium/kirim', 'confirm')->middleware('throttle:5,5,pin-verify')->name('transfers.confirm');
            Route::delete('/premium/voucher/{transfer}', 'cancel')->whereNumber('transfer')->middleware('throttle:15,1,voucher-cancel')->name('vouchers.cancel');
            Route::get('/deposit/voucher', 'vouchers')->name('vouchers.index');
            Route::post('/deposit/voucher', 'redeem')->middleware('throttle:8,1,voucher-redeem')->name('vouchers.redeem');
        });
    });

    Route::get('/dashboard', [MemberController::class, 'index'])->name('dashboard');
    Route::get('/beli', [MemberController::class, 'buy'])->middleware('can:active-account')->name('orders.create');
    Route::post('/favorit', [MemberController::class, 'favorite'])->middleware('throttle:90,1,prices-favorite')->name('prices.favorite');
    Route::get('/riwayat/{order}/beli-lagi', [MemberController::class, 'reorder'])->whereNumber('order')->middleware('can:active-account')->name('orders.repeat');
    Route::post('/order', [MemberController::class, 'order'])->middleware('throttle:30,1,orders-store')->name('orders.store');
    Route::get('/riwayat', [MemberController::class, 'history'])->name('orders.history');
    Route::get('/riwayat/status', [MemberController::class, 'orderStatus'])->middleware('throttle:60,1,order-status')->name('orders.status');
    Route::get('/riwayat/{order}', [MemberController::class, 'orderDetail'])->whereNumber('order')->name('orders.show');
    Route::post('/riwayat/{order}/data-produk', DigitalDeliveryController::class)->whereNumber('order')
        ->middleware(['can:active-account', 'throttle:10,1,order-delivery'])->name('orders.delivery');
    Route::get('/riwayat/unduh', [MemberController::class, 'export'])->middleware('throttle:10,1,history-csv')->name('orders.export');
    Route::get('/deposit', [DepositController::class, 'create'])->middleware('can:active-account')->name('deposits.create');
    Route::post('/deposit/rincian', [DepositController::class, 'preview'])->middleware('throttle:30,1,deposits-preview')->name('deposits.preview');
    Route::post('/deposit', [DepositController::class, 'store'])->middleware('throttle:5,1,deposits-store')->name('deposits.store');
    Route::get('/deposit/status', [DepositController::class, 'statuses'])->middleware('throttle:60,1,deposits-status')->name('deposits.status');
    Route::post('/deposit/{deposit}/bukti-binance', [DepositController::class, 'proof'])->whereNumber('deposit')
        ->middleware(['can:reseller', 'throttle:6,1,deposit-proof'])->name('deposits.binance');
    Route::get('/deposit/{deposit}', [DepositController::class, 'show'])->whereNumber('deposit')->name('deposits.show');
    Route::get('/deposit/{deposit}/dompet', [DepositController::class, 'wallet'])->whereNumber('deposit')
        ->middleware(['can:active-account', 'throttle:10,1,deposit-wallet'])->name('deposits.wallet');
    Route::get('/deposit/{deposit}/lanjutkan', [DepositController::class, 'continue'])->whereNumber('deposit')->middleware('throttle:10,1,deposits-continue')->name('deposits.continue');
    Route::get('/deposit/riwayat', [DepositController::class, 'history'])->name('deposits.history');
    Route::get('/mutasi', [MemberController::class, 'mutations'])->name('mutations.index');
    Route::get('/daftar-harga', [MemberController::class, 'prices'])->name('prices.index');
    Route::get('/laporan', [MemberController::class, 'report'])->name('reports.index');
    Route::controller(MemberInsightController::class)->group(function () {
        Route::get('/peringkat/{group}', 'ranking')->whereIn('group', array_keys(MemberInsights::GROUPS))->name('member.ranking');
        Route::get('/update-layanan/{group}', 'updates')->whereIn('group', array_keys(MemberInsights::GROUPS))->name('member.updates');
        Route::get('/monitoring/{group}', 'monitoring')->whereIn('group', array_keys(MemberInsights::GROUPS))->name('member.monitoring');
        Route::get('/notifikasi', 'notifications')->middleware('throttle:30,1,member-notifications')->name('member.notifications');
        Route::get('/pusat-informasi', 'announcements')->name('member.information');
        Route::get('/profile/aktivitas', 'activity')->name('member.activity');
    });
    Route::get('/integrasi', [CredentialController::class, 'index'])->name('credentials.index');
    Route::match(['get', 'post'], '/integrasi/playground', [IntegrationController::class, 'playground'])
        ->middleware('throttle:30,1,playground')->middleware('can:active-account')->name('integration.playground');
    Route::match(['get', 'post'], '/integrasi/contoh-callback', [IntegrationController::class, 'playground'])
        ->middleware(['throttle:30,1,callback-example', 'can:active-account'])->name('integration.callback');
    Route::get('/integrasi/webhook', [IntegrationController::class, 'monitor'])
        ->middleware('throttle:60,1,webhook-monitor')->name('integration.monitor');
    Route::get('/integrasi/sinkron-katalog', [ClientCatalogController::class, 'download'])->name('client.download');
    Route::get('/integrasi/produk.csv', [ClientCatalogController::class, 'csv'])->middleware('throttle:10,1,client-csv')->name('client.csv');
    Route::post('/integrasi', [CredentialController::class, 'store'])->middleware('throttle:5,1,credentials-store')->name('credentials.store');
    Route::post('/integrasi/{mode}/pengaturan', [CredentialController::class, 'update'])
        ->whereIn('mode', ['production', 'sandbox'])
        ->middleware(['can:active-account', 'throttle:5,1,credentials-settings'])->name('credentials.update');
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
    Route::get('/profile/akses-login', [MemberInsightController::class, 'sessions'])->name('member.sessions');
    Route::get('/profile/dua-langkah', [TwoFactorController::class, 'show'])->name('two-factor.show');
    Route::post('/profile/dua-langkah', [TwoFactorController::class, 'confirm'])->middleware('throttle:5,1,2fa-confirm')->name('two-factor.confirm');
    Route::delete('/profile/dua-langkah', [TwoFactorController::class, 'destroy'])->middleware('throttle:5,1,2fa-disable')->name('two-factor.destroy');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('can:active-account')->name('profile.destroy');
});

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
