<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Suppliers\VipDriver;
use App\Support\GamePackage;
use App\Support\GameRegion;
use App\Support\ProductInputProfile;
use App\Support\ProductVariant;
use App\Support\SocialInput;
use App\Support\SocialService;
use Closure;
use Generator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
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

    /**
     * Baris yang sama dengan products(), dibaca satu per satu. Layanan sosial media berisi puluhan ribu SKU,
     * jadi menampung semuanya sebagai array menghabiskan memori proses web.
     */
    public function lazy(string $mode, array $filters = []): Generator
    {
        $sellable = $this->sellable($mode);
        foreach ($this->query($mode, $filters)->cursor() as $row) {
            yield $this->present($row, $sellable);
        }
    }

    /** Jumlah layanan per jenis pada satu platform, dalam urutan tampilnya. @return array<string, int> */
    public function services(string $mode, string $brand): array
    {
        $totals = DB::table('products as p')->whereNull('p.deleted_at')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.environment', $this->environment($mode))->where('p.brand', $brand)->where('c.type', 'social')->where('p.status', 'active')
            ->whereNotNull('p.service')->groupBy('p.service')->pluck(DB::raw('COUNT(*) AS total'), 'p.service')->map(fn ($total) => (int) $total)->all();

        return array_replace(array_intersect_key(SocialService::TYPES, $totals), array_intersect_key($totals, SocialService::TYPES));
    }

    /** Ringkasan layanan per kategori: [kategori => [[brand, jumlah produk], ...]]. */
    public function brands(string $mode, array $slugs = []): array
    {
        $query = DB::table('products as p')->whereNull('p.deleted_at')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.environment', $this->environment($mode))->whereNotNull('p.brand')
            ->when($slugs, fn ($query) => $query->whereIn('c.slug', $slugs))
            ->orderBy('c.type')->orderBy('p.brand');

        return GameRegion::cards($query, ['c.type', 'p.brand'])
            ->groupBy('type')->map(fn ($rows) => $rows->map(fn ($row) => ['brand' => $row->brand, 'total' => (int) $row->total, 'region' => $row->region])->values()->all())
            ->all();
    }

    /**
     * Pilihan wilayah pada satu layanan. Kosong untuk layanan yang tidak dipisah per wilayah.
     *
     * @return array<string, int>
     */
    public function regions(string $mode, ?string $category, string $brand, array $slugs = []): array
    {
        if ($brand === '') {
            return [];
        }

        return GameRegion::totals(DB::table('products as p')->whereNull('p.deleted_at')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.environment', $this->environment($mode))->where('p.brand', $brand)
            ->when($category, fn ($query) => $query->where('c.type', $category))
            ->when($slugs, fn ($query) => $query->whereIn('c.slug', $slugs)), $brand);
    }

    /**
     * Jenis paket yang dapat dipilih pada satu layanan. Kosong untuk layanan selain gim.
     *
     * @return list<string>
     */
    public function kinds(string $mode, array $filters): array
    {
        return VariantFilter::kinds(VariantFilter::games($this->query($mode, $filters))->cursor());
    }

    /** Satu produk beserta format tujuannya, untuk diperiksa reseller sebelum memesan. */
    public function detail(string $sku, string $mode, bool $special): array
    {
        $row = $this->products($mode, ['sku' => $sku, 'special' => $special])[0] ?? null;
        // Kolasi MySQL tidak membedakan huruf besar dan kecil, sedangkan pemesanan membedakannya.
        if ($row === null || $row['sku'] !== $sku) {
            throw new H2hException('21', 'Produk tidak ditemukan.', 404);
        }
        $profile = ProductInputProfile::forProduct(Product::with('category:id,type')->where('sku', $sku)->firstOrFail());
        $field = fn (string $key) => [
            'format' => $profile[$key === 'zone' ? 'zone_profile' : 'input_profile'], 'pattern' => '^'.$profile[$key]['pattern'].'$',
        ];

        return [...$row, 'destination' => $field('destination'),
            'zone' => $row['needs_zone'] ? [...$field('zone'), 'label' => $profile['zone_label']] : null];
    }

    /** Kategori dan merek yang saat ini benar-benar dapat dipesan. */
    public function categories(string $mode, bool $special): array
    {
        return DB::query()->fromSub($this->query($mode, ['available' => true, 'special' => $special])->reorder(), 'items')
            ->groupBy('category', 'brand')->orderBy('category')->orderBy('brand')->get(['category', 'brand', DB::raw('COUNT(*) AS total')])
            ->groupBy('category')->map(fn ($rows, $category) => [
                'category' => $category ?: null, 'products' => (int) $rows->sum('total'),
                'brands' => $rows->map(fn ($row) => ['brand' => $row->brand, 'products' => (int) $row->total])->values()->all(),
            ])->values()->all();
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
        // Nama pemasok hanya berasal dari konstanta kode.
        $supplier = $mode === 'sandbox' ? "s.supplier = 'sandbox'"
            : "s.supplier NOT IN ('".implode("', '", ['sandbox', ...SupplierRegistry::closed()])."')";
        $special = $mode === 'production' && ($filters['special'] ?? false) === true;
        $covered = "EXISTS (SELECT 1 FROM supplier_products s WHERE s.product_id = p.id AND $supplier AND s.is_active = ? AND s.is_blocked = ?"
            .' AND s.cost > 0 AND '.H2hPricing::coveredSql('pp', $special).')';
        $query = DB::table('products as p')->whereNull('p.deleted_at')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'p.id')->where('pp.tier', 'public'))
            ->where('p.environment', $this->environment($mode))
            ->select('p.sku', 'p.name', 'p.description', 'p.process_estimate', 'p.notes', 'p.brand', 'p.region', 'p.nominal', 'p.needs_zone', 'p.status', 'c.type as category',
                'p.service', 'p.min_qty', 'p.max_qty', 'p.extra_input')
            ->selectRaw(H2hPricing::priceSql('pp', $special).' AS price')
            ->selectRaw($covered.' AS covered', [true, false])
            ->when($filters['slugs'] ?? null, fn ($query, $slugs) => $query->whereIn('c.slug', $slugs))
            ->when($filters['categories'] ?? null, fn ($query, $types) => $query->whereIn('c.type', $types))
            ->when($filters['category'] ?? null, fn ($query, $type) => $query->where('c.type', $type))
            ->when($filters['brand'] ?? null, fn ($query, $brand) => $query->where('p.brand', $brand))
            ->when($filters['service'] ?? null, fn ($query, $service) => $query->where('p.service', $service))
            // Harga per 1.000 tidak boleh tercampur dengan harga per pesanan tanpa keterangan satuannya.
            ->when(isset($filters['per_thousand']), fn ($query) => $filters['per_thousand'] ? $query->whereNotNull('p.min_qty') : $query->whereNull('p.min_qty'))
            ->when($filters['region'] ?? null, fn ($query, $region) => $region === GameRegion::UNKNOWN
                ? $query->whereNull('p.region') : $query->where('p.region', $region))
            ->when(isset($filters['sku']), fn ($query) => $query->where('p.sku', $filters['sku']))
            ->when($filters['sort'] ?? null, function ($query, $sort) {
                match ($sort) {
                    'termurah' => $query->orderBy('pp.price'), 'termahal' => $query->orderByDesc('pp.price'),
                    'nama' => $query->orderBy('p.name'),
                };
            })
            // Pembeli membandingkan nominal, jadi yang siap dipesan dan termurah tampil lebih dahulu.
            ->when($filters['cheapest'] ?? false, fn ($query) => $query->orderByRaw("CASE WHEN p.status = 'active' THEN 0 ELSE 1 END")
                ->orderByRaw('COALESCE(pp.price, 0)'))
            ->orderBy('p.brand')->orderBy('p.sku');
        if (isset($filters['member'])) {
            $query->addSelect('p.input_profile', 'p.zone_profile', 'p.zone_label')
                ->selectRaw(H2hPricing::priceSql('pp', true).' AS special_price');
            $query->leftJoin('product_favorites as f', fn ($join) => $join->on('f.product_id', '=', 'p.id')->where('f.user_id', $filters['member']))
                ->addSelect('f.product_id as favorite_id')
                ->when($filters['favorites'], fn ($query) => $query->whereNotNull('f.product_id'));
        }
        if ($filters['available'] ?? false) {
            $query->where('p.status', 'active')->whereRaw($covered, [true, false])
                ->when(! $this->sellable($mode), fn ($query) => $query->whereRaw('1 = 0'));
        }

        VariantFilter::apply($query, $filters['brand'] ?? null, $filters['kind'] ?? null, $filters['q'] ?? null);

        return $query->when($filters['limit'] ?? null, fn ($query, $limit) => $query->limit($limit));
    }

    private function present(object $row, bool $sellable): array
    {
        $available = $sellable && $row->status === 'active' && (bool) $row->covered;

        return [
            ...(property_exists($row, 'favorite_id') ? ['favorite' => $row->favorite_id !== null, 'special_price' => (int) $row->special_price,
                'variant' => ProductVariant::describe($row)] : []),
            'sku' => $row->sku, 'name' => $row->name, 'brand' => $row->brand, 'region' => $row->region,
            'nominal' => GamePackage::stored($row), 'needs_zone' => (bool) $row->needs_zone,
            'description' => $row->description, 'notes' => $row->notes,
            'process_estimate' => $row->process_estimate === null ? null : (int) $row->process_estimate,
            'category' => $row->category, 'price' => (int) ($row->price ?? 0), 'status' => $available ? 'active' : 'inactive',
            ...($row->min_qty === null ? [] : [
                'price_unit' => 'per_1000', 'service' => $row->service, 'min_qty' => (int) $row->min_qty, 'max_qty' => (int) $row->max_qty,
                'extra_data' => SocialInput::describe($row->extra_input),
            ]),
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
        $zone = $input['zone'] ?? null;
        $seller = $product->sellers->first();
        if ($seller?->supplier === SupplierRegistry::OMNISAKU) {
            if (! ($seller->terms['nickname'] ?? false)) {
                throw new H2hException('22', 'Produk ini tidak memiliki cek nama pemain.', 503);
            }

            return $this->identity($input, [$seller->terms['region'], $product->brand],
                fn () => app(OmnisakuDriver::class)->nickname($seller->buyer_sku_code, $seller->terms, $input['destination'], $zone));
        }
        if ($product->environment !== 'sandbox' && ! ($product->environment === 'mock' && app()->runningUnitTests())) {
            $game = config('partners.vip.nickname.'.H2hPricing::brand((string) $product->brand));
            if (! VipDriver::enabled() || ! is_string($game)) {
                throw new H2hException('22', 'Verifikasi nama pemain belum tersedia.', 503);
            }

            return $this->identity($input, [$game], fn () => app(VipDriver::class)->nickname($game, $input['destination'], $zone));
        }

        return [...$input, 'nickname' => 'Player-'.substr($input['destination'], -4), 'simulated' => true];
    }

    /** Akun yang sama pada gim yang sama cukup ditanyakan sekali dalam sepuluh menit. */
    private function identity(array $input, array $game, Closure $lookup): array
    {
        $key = 'nickname:'.hash('sha256', json_encode([...$game, $input['destination'], $input['zone'] ?? null], JSON_THROW_ON_ERROR));
        $nickname = Cache::remember($key, 600, $lookup);
        if ($nickname === null) {
            throw new H2hException('23', 'Nama pemain tidak ditemukan. Periksa ID dan zona.');
        }

        return [...$input, 'nickname' => $nickname, 'simulated' => false];
    }
}
