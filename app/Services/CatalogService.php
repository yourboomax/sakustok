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
        return DB::table('products as p')->whereNull('p.deleted_at')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.environment', $this->environment($mode))->whereNotNull('p.brand')
            ->groupBy('c.type', 'p.brand')->orderBy('c.type')->orderBy('p.brand')
            ->get(['c.type', 'p.brand', DB::raw('COUNT(*) AS total')])
            ->groupBy('type')->map(fn ($rows) => $rows->map(fn ($row) => ['brand' => $row->brand, 'total' => (int) $row->total])->values()->all())
            ->all();
    }

    public function setFavorite(int $userId, string $sku, bool $save): void
    {
        DB::transaction(function () use ($userId, $sku, $save) {
            ActiveAccount::lock($userId);
            $id = Product::where('environment', $this->environment('production'))->where('sku', $sku)->firstOrFail()->id;
            $key = ['user_id' => $userId, 'product_id' => $id];
            if ($save) {
                DB::table('product_favorites')->upsert([$key], array_keys($key), ['product_id']);
            } else {
                DB::table('product_favorites')->where($key)->delete();
            }
        }, 3);
    }

    private function query(string $mode, array $filters): Builder
    {
        // Seller harus menutup harga modal plus margin minimum; sama dengan aturan saat pesanan dibuat.
        $supplier = $mode === 'sandbox' ? "s.supplier = 'sandbox'" : "s.supplier <> 'sandbox'";
        $covered = "EXISTS (SELECT 1 FROM supplier_products s WHERE s.product_id = p.id AND $supplier AND s.is_active = ? AND s.is_blocked = ?"
            .' AND s.cost > 0 AND s.cost <= pp.price - CASE WHEN pp.min_margin > 0 THEN pp.min_margin ELSE 0 END)';
        $query = DB::table('products as p')->whereNull('p.deleted_at')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'p.id')->where('pp.tier', 'public'))
            ->where('p.environment', $this->environment($mode))
            ->select('p.sku', 'p.name', 'p.description', 'p.process_estimate', 'p.notes', 'p.brand', 'p.needs_zone', 'p.status', 'c.type as category', 'pp.price')
            ->selectRaw($covered.' AS covered', [true, false])
            ->when($filters['category'] ?? null, fn ($query, $type) => $query->where('c.type', $type))
            ->when($filters['brand'] ?? null, fn ($query, $brand) => $query->where('p.brand', $brand))
            ->when(isset($filters['sku']), fn ($query) => $query->where('p.sku', $filters['sku']))
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters) {
                $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(LOWER(p.sku) LIKE ? ESCAPE '!' OR LOWER(p.name) LIKE ? ESCAPE '!')", [$term, $term]);
            })
            ->orderBy('p.brand')->orderBy('p.sku');
        if (isset($filters['member'])) {
            $query->leftJoin('product_favorites as f', fn ($join) => $join->on('f.product_id', '=', 'p.id')->where('f.user_id', $filters['member']))
                ->addSelect('f.product_id as favorite_id')
                ->when($filters['favorites'], fn ($query) => $query->whereNotNull('f.product_id'));
        }
        if ($filters['available'] ?? false) {
            $query->where('p.status', 'active')->whereRaw($covered, [true, false])
                ->when(! $this->sellable($mode), fn ($query) => $query->whereRaw('1 = 0'));
        }

        return $query->when($filters['limit'] ?? null, fn ($query, $limit) => $query->limit($limit));
    }

    private function present(object $row, bool $sellable): array
    {
        $available = $sellable && $row->status === 'active' && (bool) $row->covered;

        return [
            ...(property_exists($row, 'favorite_id') ? ['favorite' => $row->favorite_id !== null] : []),
            'sku' => $row->sku, 'name' => $row->name, 'brand' => $row->brand, 'needs_zone' => (bool) $row->needs_zone,
            'description' => $row->description, 'notes' => $row->notes,
            'process_estimate' => $row->process_estimate === null ? null : (int) $row->process_estimate,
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
        return $this->offer($sku, $mode);
    }

    public function lockForOrder(int $productId, string $sku, string $mode): Product
    {
        return $this->offer($sku, $mode, $productId);
    }

    private function offer(string $sku, string $mode, ?int $lockId = null): Product
    {
        $environment = $this->environment($mode);
        $lock = $lockId !== null;
        // Setiap relasi dibaca dengan kueri terpisah. Di InnoDB SELECT biasa
        // masih dapat memakai snapshot lama walau produk sudah dikunci.
        $product = Product::with([
            'price' => fn ($price) => $price->when($lock, fn ($query) => $query->sharedLock()),
            'sellers' => fn ($seller) => $seller->available()->where('supplier', $mode === 'sandbox' ? '=' : '!=', 'sandbox')
                ->when($lock, fn ($query) => $query->sharedLock()),
        ])->when($lock, fn ($query) => $query->whereKey($lockId)->sharedLock())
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
