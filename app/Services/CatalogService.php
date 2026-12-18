<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Support\Facades\DB;

class CatalogService
{
    public function products(string $mode): array
    {
        $environment = $mode === 'sandbox' ? 'sandbox' : TradingMode::guard();

        return Product::with(['category', 'price', 'sellers' => fn ($seller) => $seller->available()])
            ->where('environment', $environment)->orderBy('brand')->get()
            ->map(function (Product $product) {
                $price = $product->price?->price ?? 0;
                $available = $product->status === 'active' && $product->sellers->contains(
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
        $product = Product::with(['price', 'sellers' => fn ($seller) => $seller->available()])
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
        if (! in_array($product->environment, ['mock', 'sandbox'], true)) {
            throw new H2hException('22', 'Verifikasi nama pemain belum tersedia.', 503);
        }

        return [...$input, 'nickname' => 'Simulasi-'.substr($input['destination'], -4), 'simulated' => true];
    }

    public function sync(SupplierDriver $driver): void
    {
        $environment = TradingMode::guard();
        $rows = $driver->pricelist();
        if (! array_is_list($rows) || $rows === []) {
            throw new H2hException('99', 'Sinkronisasi harga dibatalkan: katalog tidak valid.');
        }
        $prices = collect($rows)->keyBy('buyer_sku_code');
        DB::transaction(function () use ($prices, $environment) {
            $products = Product::with(['price', 'sellers'])->where('environment', $environment)->lockForUpdate()->get();
            foreach ($products as $product) {
                foreach ($product->sellers as $seller) {
                    $row = $prices->get($seller->buyer_sku_code);
                    $cost = $row['price'] ?? null;
                    $active = (is_int($cost) || is_string($cost)) && ctype_digit((string) $cost)
                        && $cost > 0 && $cost <= 1000000000 && ($row['buyer_product_status'] ?? false) === true
                        && ($row['seller_product_status'] ?? false) === true
                        && (($row['unlimited_stock'] ?? false) === true || (int) ($row['stock'] ?? 0) > 0);
                    $seller->update([
                        'is_active' => $active, 'cost' => $active ? (int) $cost : $seller->cost,
                        'seller_name' => $row['seller_name'] ?? $seller->seller_name,
                    ]);
                }
                $best = $product->sellers->filter(fn ($seller) => $seller->is_active && ! $seller->is_blocked)
                    ->sortBy([['priority', 'asc'], ['cost', 'asc']])->first();
                if (! $product->locked && $best && $product->price) {
                    $product->price->update(['price' => $best->cost + max(0, $product->price->min_margin)]);
                }
                if (! $product->locked && $product->status !== 'disturbed') {
                    $product->update(['status' => $best && $product->price ? 'active' : 'inactive']);
                }
            }
        });
    }
}
