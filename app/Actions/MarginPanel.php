<?php

namespace App\Actions;

use App\Models\Product;
use App\Services\CatalogRepricer;
use App\Services\H2hException;
use App\Services\H2hPricing;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use App\Support\ServiceBrand;
use Illuminate\Support\Facades\DB;

final class MarginPanel
{
    private const SAMPLES = 4;

    public function index(array $input, bool $preview = false): array
    {
        $mode = TradingMode::current();
        $rules = H2hPricing::rules($mode);
        $brands = $this->brands($mode, $rules);
        $selected = $input['brand'] ?? '';
        if ($preview && trim($selected) === '') {
            throw new H2hException('23', 'Pilih merek dari katalog.');
        }
        $key = $selected === '' ? H2hPricing::ALL : H2hPricing::brand($selected);
        if ($key !== H2hPricing::ALL && ! isset($brands[$key])) {
            // Tautan lama boleh menunjuk merek yang sudah tidak ada. Pratinjau tidak boleh diam-diam berganti cakupan.
            $key = $preview ? throw new H2hException('23', 'Merek tidak ditemukan. Pilih merek dari katalog.') : H2hPricing::ALL;
        }

        return [
            'brands' => $brands, 'default' => $rules[H2hPricing::ALL] ?? null, 'selected' => $key,
            'input' => $input, 'rules' => $rules,
            'unset' => array_sum(array_column(array_filter($brands, fn ($row) => $row['rates'] === null), 'auto')),
            'pending' => $this->pending($mode, $rules),
            'preview' => $preview ? $this->preview($mode, $rules, $key, $input['basic'], $input['special']) : null,
        ];
    }

    /** @return array<string, array{label: string, total: int, auto: int, own: bool, rates: ?array}> */
    private function brands(string $mode, array $rules): array
    {
        $rows = [];
        $counts = Product::where('environment', $mode)->has('price')->toBase()->groupBy('brand')->orderBy('brand')
            ->selectRaw('brand, COUNT(*) AS total, SUM(CASE WHEN locked THEN 0 ELSE 1 END) AS auto')->get();
        foreach ($counts as $count) {
            $key = H2hPricing::brand((string) $count->brand);
            $rows[$key] ??= ['label' => $key === '' ? 'Tanpa merek' : ServiceBrand::label($count->brand), 'total' => 0, 'auto' => 0,
                'own' => isset($rules[$key]), 'rates' => H2hPricing::rule($rules, $key)];
            $rows[$key]['total'] += (int) $count->total;
            $rows[$key]['auto'] += (int) $count->auto;
        }
        uasort($rows, fn ($a, $b) => [$b['own'], mb_strtolower($a['label'])] <=> [$a['own'], mb_strtolower($b['label'])]);

        return $rows;
    }

    /** SKU aktif yang harganya belum memakai persentase terbaru. */
    private function pending(string $mode, array $rules): int
    {
        return (int) DB::table('products as p')->join('product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'p.id')->where('pp.tier', 'public'))
            ->where('p.environment', $mode)->where('p.status', 'active')->where('p.locked', false)->whereNull('p.deleted_at')
            ->groupBy('p.brand', 'pp.markup_bps', 'pp.special_bps')
            ->selectRaw('p.brand, pp.markup_bps, pp.special_bps, COUNT(*) AS total, SUM(CASE WHEN pp.min_margin > 0 OR pp.special_price IS NULL THEN 1 ELSE 0 END) AS padded')->get()
            ->sum(function ($row) use ($rules) {
                $rule = H2hPricing::rule($rules, (string) $row->brand);

                return $rule === null ? 0 : ([$rule['basic_bps'], $rule['special_bps']] === [(int) $row->markup_bps, (int) $row->special_bps]
                    ? (int) $row->padded : (int) $row->total);
            });
    }

    private function preview(string $mode, array $rules, string $brand, string $basic, string $special): array
    {
        $rates = H2hPricing::rates($basic, $special);
        $targets = CatalogRepricer::targets($mode, $brand, $rules);
        $auto = (clone $targets)->where('locked', false);
        $eligible = (clone $auto)->whereHas('sellers', fn ($query) => $query->available()->where('supplier', '!=', 'sandbox')->reorder());
        $price = fn (string $direction) => (clone $eligible)->with(['price', 'sellers'])
            ->join('product_prices as sort', fn ($join) => $join->on('sort.product_id', '=', 'products.id')->where('sort.tier', 'public'))
            ->select('products.*')->orderBy('sort.price', $direction)->orderBy('products.id')->limit(self::SAMPLES)->get();
        $hidden = SupplierRegistry::closed();
        // Contoh termurah dan termahal, karena persentase paling terasa bedanya di kedua ujung harga.
        $samples = $price('asc')->concat($price('desc')->reverse())->unique('id')->map(function (Product $product) use ($rates, $hidden) {
            $cost = CatalogRepricer::seller($product, $hidden)?->cost;
            if ($cost === null) {
                return null;
            }
            $new = H2hPricing::quote('', $cost, 0, [H2hPricing::ALL => $rates]);

            return ['product' => $product, 'cost' => $cost, 'basic' => $new['price'], 'special' => $new['special_price'],
                'oldBasic' => $product->price->price, 'oldSpecial' => $product->price->special_price ?? $product->price->price];
        })->filter()->values();

        return ['rates' => $rates, 'count' => $eligible->count(), 'auto' => $auto->count(), 'locked' => $targets->where('locked', true)->count(), 'samples' => $samples];
    }
}
