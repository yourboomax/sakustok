<?php

use App\Http\Controllers\Api\H2hController;
use App\Http\Controllers\DepositController;
use App\Http\Middleware\AuthenticateH2h;
use App\Http\Requests\DigiflazzCallbackRequest;
use App\Services\TransactionProcessor;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(AuthenticateH2h::class)->controller(H2hController::class)->group(function () {
    Route::get('balance', 'balance');
    Route::get('products', 'products');
    Route::get('products/{sku}', 'product');
    Route::get('categories', 'categories');
    Route::post('check-id', 'checkId');
    Route::post('transactions', 'store');
    Route::post('transactions/search', 'searchOrders');
    Route::post('transactions/delivery', 'delivery');
    Route::get('transactions/{ref_id}', 'show');
    Route::post('mutations/search', 'searchMutations');
});

Route::post('callbacks/tripay', [DepositController::class, 'callback'])->name('callbacks.tripay');

Route::post('callbacks/digiflazz', function (DigiflazzCallbackRequest $request, TransactionProcessor $processor) {
    // Jangan pakai input(): middleware global sudah memangkas spasi dan mengubah string kosong.
    $processor->callback($request->rawData(), $request->getContent());

    return ['success' => true];
});
