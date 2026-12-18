<?php

namespace App\Services\Suppliers;

class MockDriver implements SupplierDriver
{
    public const PRODUCTS = [
        'TEST-SUCCESS' => ['Uji berhasil', 1000],
        'TEST-FAILED' => ['Uji gagal', 1000],
        'TEST-PENDING' => ['Uji tertunda', 1000],
        'TEST-TIMEOUT' => ['Uji koneksi terputus', 1000],
    ];

    public function transact(array $request): array
    {
        if ($request['buyer_sku_code'] === 'TEST-TIMEOUT') {
            return ['error' => 'network'];
        }
        [$status, $code] = match ($request['buyer_sku_code']) {
            'TEST-FAILED' => ['Gagal', '02'],
            'TEST-PENDING' => ['Pending', '03'],
            default => ['Sukses', '00'],
        };

        return [...$request, 'status' => $status, 'rc' => $code, 'price' => $request['max_price'], 'sn' => 'SBX-'.substr($request['ref_id'], -10), 'tele' => '@demo', 'wa' => '0800000000'];
    }

    public function pricelist(): array
    {
        return array_map(fn ($item) => [
            'buyer_product_status' => true, 'seller_product_status' => true, 'unlimited_stock' => true,
            'seller_name' => 'Simulasi A', 'category' => 'Games', ...$item,
        ], [
            ['buyer_sku_code' => 'DEMO-ML86', 'price' => 19000, 'brand' => 'Mobile Legends', 'product_name' => '86 Diamonds'],
            ['buyer_sku_code' => 'DEMO-ML172', 'price' => 38000, 'brand' => 'Mobile Legends', 'product_name' => '172 Diamonds'],
            ['buyer_sku_code' => 'DEMO-FF70', 'price' => 9000, 'brand' => 'Free Fire', 'product_name' => '70 Diamonds'],
            ['buyer_sku_code' => 'DEMO-TSEL10', 'price' => 10500, 'brand' => 'Telkomsel', 'category' => 'Pulsa', 'product_name' => 'Pulsa 10.000'],
            ['buyer_sku_code' => 'DEMO-ML86-B', 'price' => 18900, 'brand' => 'Mobile Legends', 'product_name' => '86 Diamonds', 'seller_name' => 'Simulasi B'],
            ['buyer_sku_code' => 'DEMO-TSEL20', 'price' => 20200, 'brand' => 'Telkomsel', 'category' => 'Pulsa', 'product_name' => 'Pulsa 20.000'],
        ]);
    }

    public function balance(): ?int
    {
        return 1234567;
    }
}
