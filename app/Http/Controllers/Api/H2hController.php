<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\CheckIdRequest;
use App\Http\Requests\OrderRequest;
use App\Models\Transaction;
use App\Services\ApiOrderAccess;
use App\Services\CatalogService;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class H2hController
{
    public function balance(Request $request, WalletService $wallet): array
    {
        $mode = $request->attributes->get('mode');

        return $this->ok(['mode' => $mode, 'balance' => $mode === 'sandbox' ? 1000000 : $wallet->amount($request->user()->id)]);
    }

    public function products(Request $request, CatalogService $catalog): JsonResponse
    {
        $mode = $request->attributes->get('mode');
        $products = $catalog->products($mode);
        $response = response()->json([
            ...$this->ok($products),
            'meta' => ['mode' => $mode, 'currency' => 'IDR', 'count' => count($products), 'full' => true],
        ]);
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function checkId(CheckIdRequest $request, CatalogService $catalog): array
    {
        return $this->ok($catalog->checkId($request->validated(), $request->attributes->get('mode')));
    }

    public function store(OrderRequest $request, TransactionService $transactions): array
    {
        $access = new ApiOrderAccess($request->attributes->get('api_key_hash'), $request->ip());

        return $this->order($transactions->create($request->user(), $request->validated(), $request->attributes->get('mode'), access: $access));
    }

    public function show(Request $request, string $ref_id, TransactionService $transactions): array
    {
        return $this->order($transactions->find($request->user(), $ref_id, $request->attributes->get('mode')));
    }

    private function ok(array $data): array
    {
        return ['success' => true, 'code' => '00', 'data' => $data];
    }

    private function order(Transaction $order): array
    {
        return $order->status === 'failed'
            ? ['success' => false, 'code' => '30', 'data' => $order->memberData()]
            : $this->ok($order->memberData());
    }
}
