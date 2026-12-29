<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SupplierProduct;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Menerapkan margin yang baru disimpan ke harga jual tanpa menunggu katalog pemasok.
 * Modal tidak pernah diubah di sini, dan SKU yang dikunci admin selalu dilewati.
 */
final class CatalogRepricer
{
    private const CHUNK = 500;

    /** Seller yang modalnya menentukan harga. Urutannya sama dengan SupplierProduct::available(). */
    public static function seller(Product $product, array $closed): ?SupplierProduct
    {
        return $product->sellers
            ->filter(fn ($s) => $s->supplier !== 'sandbox' && ! in_array($s->supplier, $closed, true) && $s->is_active && ! $s->is_blocked && $s->cost > 0)
            ->sortBy(fn ($s) => [SupplierRegistry::rank($s->supplier), (int) $s->priority, $s->cost, $s->id])->first();
    }

    /** SKU otomatis yang mengikuti tarif ini. Tarif semua produk melewati merek yang punya tarif sendiri. */
    public static function targets(string $mode, string $brand, array $rules): Builder
    {
        $names = Product::where('environment', $mode)->whereNotNull('brand')->distinct()->pluck('brand');
        $query = Product::where('environment', $mode)->has('price');
        if ($brand !== H2hPricing::ALL) {
            return $query->whereIn('brand', $names->filter(fn ($name) => H2hPricing::brand($name) === H2hPricing::brand($brand))->values());
        }
        $own = $names->filter(fn ($name) => isset($rules[H2hPricing::brand($name)]))->values();

        return $query->where(fn ($q) => $q->whereNull('brand')->orWhereNotIn('brand', $own));
    }

    /**
     * Berhenti setelah batas waktu dan mengembalikan ID terakhir, supaya worker sempat mengirim pesanan di antaranya.
     *
     * @return array{changed: int, next: ?int}
     */
    public function run(string $brand, int $after = 0, int $seconds = 5): array
    {
        $mode = TradingMode::guard();
        $targets = self::targets($mode, $brand, H2hPricing::rules($mode))->where('locked', false);
        $stop = microtime(true) + $seconds;
        $changed = 0;
        do {
            $ids = (clone $targets)->where('id', '>', $after)->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
            if ($ids === []) {
                return ['changed' => $changed, 'next' => null];
            }
            $changed += DB::transaction(fn () => $this->apply($mode, $ids), 3);
            $after = (int) end($ids);
        } while (microtime(true) < $stop);

        return ['changed' => $changed, 'next' => $after];
    }

    private function apply(string $mode, array $ids): int
    {
        // Tarif dibaca ulang per bagian, jadi perubahan yang disimpan di tengah proses langsung dipakai.
        $rules = H2hPricing::rules($mode);
        $closed = SupplierRegistry::closed();
        $products = Product::whereKey($ids)->where('environment', $mode)->where('locked', false)->orderBy('id')->lockForUpdate()->with([
            'price' => fn ($query) => $query->lockForUpdate(),
            'sellers' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
        ])->get();
        $prices = $changes = [];
        foreach ($products as $product) {
            $price = $product->price;
            $seller = self::seller($product, $closed);
            if (! $price || ! $seller) {
                continue;
            }
            $old = [$price->price, $price->special_price];
            if (! $price->fill(H2hPricing::reprice($price, (string) $product->brand, $seller->cost, $rules))->isDirty()) {
                continue;
            }
            $prices[] = [...$price->only(['id', 'product_id', 'tier', 'price', 'min_margin', 'markup_bps', 'special_bps', 'special_price']),
                'created_at' => $price->created_at, 'updated_at' => now()];
            if ($old !== [$price->price, $price->special_price]) {
                $changes[] = [
                    'product_id' => $product->id, 'previous_price' => $old[0], 'price' => $price->price,
                    'previous_special_price' => $old[1], 'special_price' => $price->special_price,
                    'previous_status' => $product->status, 'status' => $product->status, 'created_at' => now(),
                ];
            }
        }
        foreach (array_chunk($prices, 100) as $rows) {
            ProductPrice::upsert($rows, ['id'], ['price', 'min_margin', 'markup_bps', 'special_bps', 'special_price', 'updated_at']);
        }
        foreach (array_chunk($changes, 100) as $rows) {
            DB::table('catalog_changes')->insert($rows);
        }

        return count($changes);
    }
}
