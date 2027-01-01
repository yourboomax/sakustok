<?php

use App\Http\Controllers\Api\H2hController;
use App\Http\Controllers\DepositController;
use App\Http\Controllers\TripaySandboxController;
use App\Http\Middleware\AuthenticateH2h;
use App\Http\Requests\DigiflazzCallbackRequest;
use App\Http\Requests\OmnisakuWebhookRequest;
use App\Services\Suppliers\PartnerNotifications;
use App\Services\TransactionProcessor;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(AuthenticateH2h::class)->controller(H2hController::class)->group(function () {
    Route::get('balance', 'balance');
    Route::get('products', 'products');
    Route::get('products/{sku}', 'product');
    Route::get('services', 'services')->name('h2h.services');
    Route::get('categories', 'categories');
    Route::post('check-id', 'checkId');
    Route::post('transactions', 'store');
    Route::post('transactions/search', 'searchOrders');
    Route::post('transactions/delivery', 'delivery');
    Route::get('transactions/{ref_id}', 'show');
    Route::post('mutations/search', 'searchMutations');
});

Route::post('webhooks/omnisaku', function (OmnisakuWebhookRequest $request, PartnerNotifications $notifications) {
    $notifications->receive($request->validated());

    return ['success' => true];
})->name('webhooks.omnisaku');

Route::post('callbacks/tripay', [DepositController::class, 'callback'])->name('callbacks.tripay');
// Alamat yang didaftarkan untuk simulasi. Tidak meneruskan notifikasi ke deposit produksi.
Route::post('tripay/callback', [TripaySandboxController::class, 'callback'])->name('tripay.sandbox.callback');

Route::post('callbacks/digiflazz', function (DigiflazzCallbackRequest $request, TransactionProcessor $processor) {
    // Jangan pakai input(): middleware global sudah memangkas spasi dan mengubah string kosong.
    $processor->callback($request->rawData(), $request->getContent());

    return ['success' => true];
});
