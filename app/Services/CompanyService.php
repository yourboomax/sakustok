<?php

namespace App\Services;

use App\Models\User;
use App\Services\Suppliers\SupplierRegistry;
use App\Support\CategoryLabel;
use App\Support\GameRegion;
use App\Support\Seo;
use App\Support\ServiceBrand;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginated;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CompanyService
{
    public const CONTACT_RULES = [
        'address' => ['string', 'max:250'],
        'hotline' => ['string', 'max:30', 'regex:/\A\+?(?:[() .-]*[0-9]){6,15}[() .-]*\z/'],
        'support_email' => ['string', 'email:rfc', 'max:254'],
    ];

    /**
     * Katalog publik berupa ringkasan layanan per kategori (brand dan jumlah produk),
     * karena daftar per produk berisi belasan ribu baris dan membuat halaman berukuran megabyte.
     */
    public function catalog(): array
    {
        try {
            $query = $this->sellable();
        } catch (H2hException) {
            // Mode tak dikenali. Halaman publik tetap dapat dibuka tanpa penawaran.
            return [];
        }
        $rows = $query
            ->groupBy('c.type', 'p.brand')->orderBy('p.brand')
            ->get(['c.type', 'p.brand', DB::raw('COUNT(*) AS total')]);

        return $rows->groupBy('type')->all();
    }

    /** Kumpulan merek untuk pencarian beranda. Harga dan identitas pemasok tetap privat. */
    public function directory(): array
    {
        $categories = CategoryLabel::TYPES;
        $directory = [];
        $totals = array_fill_keys(array_keys($categories), 0);
        try {
            $rows = $this->sellable()->whereIn('c.type', array_keys($categories))
                ->groupBy('c.type', 'c.slug', 'c.name', 'p.brand')->orderBy('p.brand')->orderBy('c.slug')
                ->get(['c.type', 'c.slug', 'c.name as category', 'p.brand', DB::raw('COUNT(*) AS total')]);
        } catch (H2hException) {
            return compact('categories', 'directory', 'totals');
        }
        foreach ($rows as $row) {
            $url = preg_match('/^[a-z0-9-]{1,40}$/D', $row->slug)
                ? route('catalog.brand', [$row->slug, Seo::slug($row->brand)])
                : route('products.type', $row->type);
            $totals[$row->type] += (int) $row->total;
            $directory[] = [
                'type' => $row->type, 'slug' => $row->slug, 'category' => CategoryLabel::for($row->slug, $row->category),
                'name' => $row->brand, 'total' => (int) $row->total, 'url' => $url,
                'label' => ServiceBrand::label($row->brand),
                'logo' => ($logo = ServiceBrand::logo($row->brand)) === null ? null : asset($logo),
            ];
        }
        // Satu merek dapat ada di beberapa kategori. Yang produknya paling banyak mewakili merek itu di daftar awal.
        usort($directory, fn (array $a, array $b) => [ServiceBrand::order($a['name']), $b['total']] <=> [ServiceBrand::order($b['name']), $a['total']]);

        return compact('categories', 'directory', 'totals');
    }

    /**
     * Satu kategori untuk halaman /produk/{kategori}, atau null bila tidak ada produk siap jual.
     * Slug kategori dibatasi huruf, angka, dan tanda hubung agar aman dipakai di URL.
     */
    public function category(string $slug): ?array
    {
        if (! preg_match('/\A[a-z0-9-]{1,40}\z/D', $slug)) {
            return null;
        }
        $rows = $this->sellable()->where('c.slug', $slug)
            ->groupBy('c.id', 'c.slug', 'c.name', 'c.type', 'p.brand')->orderBy('p.brand')
            ->get(['c.slug', 'c.name', 'c.type', 'p.brand', DB::raw('COUNT(*) AS total')]);

        return $rows->isEmpty() ? null : [
            'slug' => $rows[0]->slug, 'name' => CategoryLabel::for($rows[0]->slug, $rows[0]->name), 'type' => $rows[0]->type, 'brands' => $rows,
        ];
    }

    /** Satu brand dalam kategori, atau null bila slug tidak dikenal atau tidak ada produk siap jual. */
    public function brand(string $category, string $brand): ?array
    {
        if (! preg_match('/\A[a-z0-9-]{1,40}\z/D', $brand)) {
            return null;
        }
        $category = $this->category($category);
        if ($category === null) {
            return null;
        }
        $match = $category['brands']->first(fn ($row) => Seo::slug($row->brand) === $brand);

        return $match === null ? null : [...$category, 'brand' => $match->brand, 'total' => (int) $match->total];
    }

    private const PUBLIC_FIELDS = [
        'p.name', 'p.brand', 'p.region', 'p.description', 'p.process_estimate', 'p.notes', 'c.type as category',
        'p.needs_zone', 'p.input_profile', 'p.zone_profile', 'p.zone_label',
    ];

    /** Satu baris per SKU. Harga akun tidak diambil dari basis data untuk halaman publik. */
    public function priceDirectory(array $filters): array
    {
        $catalog = $this->catalog();
        $categories = array_intersect_key(CategoryLabel::TYPES, $catalog);
        $counts = array_map(fn ($rows) => $rows->sum('total'), $catalog);
        $category = $filters['kategori'] ?? null;
        $brands = collect($category ? ($catalog[$category] ?? []) : collect($catalog)->flatten(1))
            ->pluck('brand')->uniqueStrict()->sortBy(ServiceBrand::order(...))->values()->all();
        $brand = in_array($filters['brand'] ?? null, $brands, true) ? $filters['brand'] : null;
        $search = $filters['q'] ?? '';
        $kind = GameRegion::applies($brand) ? ($filters['jenis_paket'] ?? null) : null;
        $regions = [];
        $region = null;
        if ($brands === []) {
            $products = new Paginated([], 0, 24);
        } else {
            $query = $this->sellable()->whereIn('c.type', array_keys($categories))
                ->when($category, fn ($query) => $query->where('c.type', $category))
                ->when($brand, fn ($query) => $query->where('p.brand', $brand));
            $regions = $brand ? GameRegion::totals(clone $query, $brand) : [];
            $region = isset($regions[$filters['region'] ?? '']) ? $filters['region'] : array_key_first($regions);
            if ($region !== null) {
                $query->where('p.region', $region === GameRegion::UNKNOWN ? null : $region);
            }
            VariantFilter::apply($query, $brand, $kind, $search);
            $products = $query->orderBy('p.brand')->orderBy('p.id')->paginate(24, [...self::PUBLIC_FIELDS, 'p.sku'])
                ->appends(array_diff_key($filters, ['page' => true]));
        }

        return compact('products', 'categories', 'counts', 'category', 'brands', 'brand', 'regions', 'region', 'kind', 'search');
    }

    public function brandProducts(string $category, string $brand, ?string $region = null, ?string $kind = null, string $search = ''): LengthAwarePaginator
    {
        $query = $this->sellable()->where('c.slug', $category)->where('p.brand', $brand)
            ->when($region, fn ($query) => $region === GameRegion::UNKNOWN ? $query->whereNull('p.region') : $query->where('p.region', $region));
        VariantFilter::apply($query, $brand, $kind, $search);
        $products = $query->orderBy('p.id')->get([...self::PUBLIC_FIELDS, 'p.sku'])->all();
        // Urutan alami membuat 5, 12, lalu 1.050 Diamonds. Urutan basis data menaruh 1.050 lebih dahulu.
        usort($products, fn (object $a, object $b) => strnatcasecmp(
            str_replace('.', '', ServiceBrand::package($a->name, $a->brand)), str_replace('.', '', ServiceBrand::package($b->name, $b->brand))));
        $page = Paginator::resolveCurrentPage();

        return (new Paginated(array_slice($products, ($page - 1) * 24, 24), count($products), 24, $page, ['path' => Paginator::resolveCurrentPath()]))
            ->withQueryString();
    }

    /** @return array<string, int> Jumlah produk per wilayah. Kosong untuk layanan yang tidak dipisah per wilayah. */
    public function brandRegions(string $category, string $brand): array
    {
        return GameRegion::totals($this->sellable()->where('c.slug', $category)->where('p.brand', $brand), $brand);
    }

    /** @return array<string, array{name: string, type: string, total: int}> */
    public function categoryIndex(): array
    {
        $rows = $this->sellable()->groupBy('c.slug', 'c.name', 'c.type')->orderBy('c.name')
            ->get(['c.slug', 'c.name', 'c.type', DB::raw('COUNT(*) AS total')]);
        $place = array_flip(array_keys(CategoryLabel::TYPES));

        $index = [];
        foreach ($rows->sortBy(fn ($row) => [$place[$row->type] ?? 99, -$row->total]) as $row) {
            $index[$row->slug] = ['name' => CategoryLabel::for($row->slug, $row->name), 'type' => $row->type, 'total' => (int) $row->total];
        }

        return $index;
    }

    /**
     * Hanya produk yang benar-benar bisa dijual: aktif, punya harga tier publik, dan
     * minimal satu seller aktif dengan harga di atas modal ditambah margin minimum.
     */
    private function sellable(): Builder
    {
        return DB::table('products as p')->whereNull('p.deleted_at')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->join('product_prices as prices', 'prices.product_id', '=', 'p.id')
            ->where('prices.tier', 'public')->where('p.environment', TradingMode::current())
            ->where('p.status', 'active')->where('c.type', '!=', 'sandbox')->whereNotNull('p.brand')
            ->whereExists(fn ($query) => $query->from('supplier_products as s')
                ->whereColumn('s.product_id', 'p.id')->where('s.is_active', true)->where('s.is_blocked', false)
                ->whereNotIn('s.supplier', ['sandbox', ...SupplierRegistry::hidden()])->where('s.cost', '>', 0)
                ->whereRaw(H2hPricing::coveredSql('prices')));
    }

    public function publicData(): array
    {
        $info = DB::table('settings')->whereIn('key', ['address', 'hotline', 'support_email', 'min_deposit', 'site_name', 'maintenance_message'])->pluck('value', 'key');
        // Pengaturan lama bisa berisi spasi atau tanda baca saja.
        foreach (self::CONTACT_RULES as $key => $rules) {
            if (blank($info[$key] ?? null) || Validator::make([$key => $info[$key]], [$key => $rules])->fails()) {
                $info->forget($key);
            }
        }

        return [
            'company' => $info,
            'siteName' => filled($info['site_name'] ?? null) ? $info['site_name'] : null,
            'maintenance' => filled($info['maintenance_message'] ?? null) ? $info['maintenance_message'] : null,
            'minimum' => (int) ($info['min_deposit'] ?? config('h2h.tripay.minimum')),
            'testimonials' => DB::table('testimonials')->where('published', true)->latest('updated_at')->limit(6)->get(['display_name', 'quote']),
        ];
    }

    public function contact(array $input): void
    {
        DB::table('contact_messages')->insert([...$input, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function subscribe(string $email): void
    {
        DB::table('newsletter_subscribers')->insertOrIgnore(['email' => strtolower($email), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function testimonial(User $user, array $input): void
    {
        abort_unless($user->role === 'member' && ! $user->isFrozen() && $user->hasVerifiedEmail(), 403);
        DB::transaction(function () use ($user, $input) {
            abort_unless(ActiveAccount::lock($user->id)->role === 'member', 403);
            DB::table('testimonials')->upsert([[
                'user_id' => $user->id, 'display_name' => $input['display_name'], 'quote' => $input['quote'],
                'published' => false, 'created_at' => now(), 'updated_at' => now(),
            ]], ['user_id'], ['display_name', 'quote', 'published', 'updated_at']);
        }, 3);
    }
}
