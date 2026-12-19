<?php

namespace App\Services;

use App\Models\Product;

class CatalogService
{
    public function products(string $mode): array
    {
        if (! in_array($mode, ['production', 'sandbox'], true)) {
            throw new H2hException('13', 'Mode katalog tidak diizinkan.', 403);
        }
        $environment = $mode === 'sandbox' ? 'sandbox' : TradingMode::guard();
        // Daftar harga tetap tampil, tetapi status 'active' hanya bila pesanan benar-benar bisa diproses.
        $sellable = $mode === 'sandbox' || TradingMode::ordersEnabled();

        return Product::with(['category', 'price', 'sellers' => fn ($seller) => $seller->available()])
            ->where('environment', $environment)->orderBy('brand')->orderBy('sku')->get()
            ->map(function (Product $product) use ($sellable) {
                $price = $product->price?->price ?? 0;
                $available = $sellable && $product->status === 'active' && $product->sellers->contains(
                    fn ($seller) => $seller->cost <= $price - max(0, $product->price?->min_margin ?? 0)
                );

                return [
                    ...$product->only('sku', 'name', 'brand', 'needs_zone'),
                    'category' => $product->category?->type,
                    'price' => $price, 'status' => $available ? 'active' : 'inactive',
                ];
            })->values()->all();
    }

    public function product(string $sku, string $mode): Product
    {
        $environment = $mode === 'sandbox' ? 'sandbox' : TradingMode::guard();
        $product = Product::with(['price', 'sellers' => fn ($seller) => $seller->available()->when($mode === 'production', fn ($query) => $query->where('supplier', '!=', 'sandbox'))])
            ->where('environment', $environment)->where('sku', $sku)->first();
        if (! $product || $product->sku !== $sku) {
            throw new H2hException('21', 'Produk tidak ditemukan.', 404);
        }
        if ($product->status !== 'active' || ! $product->price || $product->price->price <= 0) {
            throw new H2hException('22', 'Produk sedang tidak tersedia.');
        }

        return $product;
    }

    public function checkId(array $input, string $mode): array
    {
        $product = $this->product($input['sku'], $mode);
        if ($product->needs_zone !== isset($input['zone'])) {
            throw new H2hException('23', 'Periksa User ID dan Zone ID.');
        }
        if ($product->environment !== 'sandbox' && ! ($product->environment === 'mock' && app()->runningUnitTests())) {
            throw new H2hException('22', 'Verifikasi nama pemain belum tersedia.', 503);
        }

        return [...$input, 'nickname' => 'Sandbox-'.substr($input['destination'], -4), 'simulated' => true];
    }
}
