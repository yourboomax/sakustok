<?php

namespace App\Http\Controllers\Api;

use App\Actions\ApiHistory;
use App\Http\Requests\Api\DeliveryRequest;
use App\Http\Requests\Api\SearchHistoryRequest;
use App\Http\Requests\CheckIdRequest;
use App\Http\Requests\OrderRequest;
use App\Models\Transaction;
use App\Services\ApiOrderAccess;
use App\Services\CatalogService;
use App\Services\DigitalDelivery;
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
        $products = $catalog->products($mode, ['special' => $request->user()->isSpecial(), 'per_thousand' => false]);
        $response = response()->json([
            ...$this->ok($products),
            'meta' => ['mode' => $mode, 'currency' => 'IDR', 'count' => count($products), 'full' => true],
        ]);
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Layanan per 1.000 dipisah dari products() supaya klien lama tidak membacanya sebagai harga satu pesanan.
     * Isinya puluhan ribu baris, jadi JSON disusun bertahap tanpa menampung seluruh baris.
     */
    public function services(Request $request, CatalogService $catalog): JsonResponse
    {
        $mode = $request->attributes->get('mode');
        $count = 0;
        $body = '{"success":true,"code":"00","data":[';
        foreach ($catalog->lazy($mode, ['special' => $request->user()->isSpecial(), 'per_thousand' => true]) as $row) {
            $body .= ($count++ === 0 ? '' : ',').json_encode(array_diff_key($row, ['region' => true, 'nominal' => true, 'needs_zone' => true]), JSON_THROW_ON_ERROR);
        }
        $body .= '],"meta":'.json_encode(['mode' => $mode, 'currency' => 'IDR', 'count' => $count, 'full' => true, 'price_unit' => 'per_1000'], JSON_THROW_ON_ERROR).'}';
        $response = JsonResponse::fromJsonString($body);
        $response->setEtag(hash('sha256', $body));
        $response->isNotModified($request);

        return $response;
    }

    public function product(Request $request, string $sku, CatalogService $catalog): array
    {
        return $this->ok($catalog->detail($sku, $request->attributes->get('mode'), $request->user()->isSpecial()));
    }

    public function categories(Request $request, CatalogService $catalog): array
    {
        return $this->ok($catalog->categories($request->attributes->get('mode'), $request->user()->isSpecial()));
    }

    public function searchOrders(SearchHistoryRequest $request, ApiHistory $history): array
    {
        return ['success' => true, 'code' => '00', ...$history->orders($request->user(), $request->attributes->get('mode'), $request->validated())];
    }

    public function searchMutations(SearchHistoryRequest $request, ApiHistory $history): array
    {
        return ['success' => true, 'code' => '00', ...$history->mutations($request->user(), $request->attributes->get('mode'), $request->validated())];
    }

    public function delivery(DeliveryRequest $request, TransactionService $transactions, DigitalDelivery $delivery): array
    {
        $order = $transactions->find($request->user(), $request->validated('ref_id'), $request->attributes->get('mode'));

        return $this->ok(['trx_id' => $order->trx_id, 'ref_id' => $order->ref_id, 'accounts' => $delivery->open($request->user(), $order, 'api')]);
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
