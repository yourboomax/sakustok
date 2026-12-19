<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CatalogService
{
    /**
     * Katalog berisi belasan ribu produk, jadi dibaca lewat satu query baris datar.
     * Memuat model Eloquent beserta relasinya memakan ±100 MB dan beberapa detik per permintaan.
     */
    public function products(string $mode, array $filters = []): array
    {
        $sellable = $this->sellable($mode);

        return $this->query($mode, $filters)->get()->map(fn (object $row) => $this->present($row, $sellable))->all();
    }

    public function paginate(string $mode, array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $sellable = $this->sellable($mode);

        return $this->query($mode, $filters)->paginate($perPage)->withQueryString()
            ->through(fn (object $row) => $this->present($row, $sellable));
    }

    /** Ringkasan layanan per kategori: [kategori => [[brand, jumlah produk], ...]]. */
    public function brands(string $mode): array
    {
        return DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.environment', $this->environment($mode))->whereNotNull('p.brand')
            ->groupBy('c.type', 'p.brand')->orderBy('c.type')->orderBy('p.brand')
            ->get(['c.type', 'p.brand', DB::raw('COUNT(*) AS total')])
            ->groupBy('type')->map(fn ($rows) => $rows->map(fn ($row) => ['brand' => $row->brand, 'total' => (int) $row->total])->values()->all())
            ->all();
    }

    private function query(string $mode, array $filters): Builder
    {
        // Seller harus menutup harga modal plus margin minimum; sama dengan aturan saat pesanan dibuat.
        $covered = 'EXISTS (SELECT 1 FROM supplier_products s WHERE s.product_id = p.id AND s.is_active = ? AND s.is_blocked = ?'
            .' AND s.cost > 0 AND s.cost <= pp.price - CASE WHEN pp.min_margin > 0 THEN pp.min_margin ELSE 0 END)';
        $query = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'p.id')->where('pp.tier', 'public'))
            ->where('p.environment', $this->environment($mode))
            ->select('p.sku', 'p.name', 'p.brand', 'p.needs_zone', 'p.status', 'c.type as category', 'pp.price')
            ->selectRaw($covered.' AS covered', [true, false])
            ->when($filters['category'] ?? null, fn ($query, $type) => $query->where('c.type', $type))
            ->when($filters['brand'] ?? null, fn ($query, $brand) => $query->where('p.brand', $brand))
            ->when($filters['sku'] ?? null, fn ($query, $sku) => $query->where('p.sku', $sku))
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('p.sku', 'like', '%'.addcslashes($q, '%_\\').'%')->orWhere('p.name', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->orderBy('p.brand')->orderBy('p.sku');
        if ($filters['available'] ?? false) {
            $query->where('p.status', 'active')->whereRaw($covered, [true, false]);
        }

        return $query->when($filters['limit'] ?? null, fn ($query, $limit) => $query->limit($limit));
    }

    private function present(object $row, bool $sellable): array
    {
        $available = $sellable && $row->status === 'active' && (bool) $row->covered;

        return [
            'sku' => $row->sku, 'name' => $row->name, 'brand' => $row->brand, 'needs_zone' => (bool) $row->needs_zone,
            'category' => $row->category, 'price' => (int) ($row->price ?? 0), 'status' => $available ? 'active' : 'inactive',
        ];
    }

    private function environment(string $mode): string
    {
        if (! in_array($mode, ['production', 'sandbox'], true)) {
            throw new H2hException('13', 'Mode katalog tidak diizinkan.', 403);
        }

        return $mode === 'sandbox' ? 'sandbox' : TradingMode::guard();
    }

    // Daftar harga tetap tampil, tetapi status 'active' hanya bila pesanan benar-benar bisa diproses.
    private function sellable(string $mode): bool
    {
        $this->environment($mode);

        return $mode === 'sandbox' || TradingMode::ordersEnabled();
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
