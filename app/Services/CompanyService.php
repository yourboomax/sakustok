<?php

namespace App\Services;

use App\Models\User;
use App\Services\Suppliers\SupplierRegistry;
use App\Support\CategoryLabel;
use App\Support\GameRegion;
use App\Support\ProductVariant;
use App\Support\Seo;
use App\Support\ServiceBrand;
use App\Support\SocialService;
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
        'support_whatsapp' => ['string', 'regex:/\A628[0-9]{7,12}\z/'],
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
        $rows = GameRegion::cards($query->orderBy('p.brand'), ['c.type', 'p.brand']);

        return $rows->groupBy('type')->all();
    }

    /** Kumpulan merek untuk pencarian beranda. Harga dan identitas pemasok tetap privat. */
    public function directory(): array
    {
        $categories = CategoryLabel::TYPES;
        $directory = [];
        $totals = array_fill_keys(array_keys($categories), 0);
        try {
            $rows = GameRegion::cards($this->sellable()->whereIn('c.type', array_keys($categories))->orderBy('p.brand')->orderBy('c.slug'),
                ['c.type', 'c.slug', 'c.name', 'p.brand']);
        } catch (H2hException) {
            return compact('categories', 'directory', 'totals');
        }
        foreach ($rows as $row) {
            $url = preg_match('/^[a-z0-9-]{1,40}$/D', $row->slug)
                ? route('catalog.brand', [$row->slug, Seo::slug($row->brand), 'region' => $row->region])
                : route('products.type', $row->type);
            $totals[$row->type] += (int) $row->total;
            $directory[] = [
                'type' => $row->type, 'slug' => $row->slug, 'category' => CategoryLabel::for($row->slug, $row->name),
                'name' => $row->brand, 'total' => (int) $row->total, 'url' => $url,
                'label' => ServiceBrand::label($row->brand),
                ...($row->region ? ['region' => $row->region, 'market' => GameRegion::label($row->region, $row->brand)] : []),
                'logo' => ($logo = ServiceBrand::logo($row->brand)) === null ? null : asset($logo),
            ];
        }
        // Pertahankan urutan wilayah, bukan urutan besar kecilnya jumlah paket.
        usort($directory, fn (array $a, array $b) => [ServiceBrand::order($a['name'], $a['type']), isset($a['region']) ? 0 : -$a['total']]
            <=> [ServiceBrand::order($b['name'], $b['type']), isset($b['region']) ? 0 : -$b['total']]);

        return compact('categories', 'directory', 'totals');
    }

    /**
     * Satu kategori untuk halaman /produk/{kategori}, atau null bila tidak ada produk siap jual.
     * Slug kategori dibatasi huruf, angka, dan tanda hubung agar aman dipakai di URL.
     */
    public function category(string $slug, bool $byRegion = false): ?array
    {
        if (! preg_match('/\A[a-z0-9-]{1,40}\z/D', $slug)) {
            return null;
        }
        $rows = GameRegion::cards($this->sellable()->where('c.slug', $slug)->orderBy('p.brand'),
            ['c.slug', 'c.name', 'c.type', 'p.brand'], $byRegion);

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
        'p.name', 'p.brand', 'p.region', 'p.nominal', 'p.description', 'p.process_estimate', 'p.notes', 'c.type as category',
        'p.needs_zone', 'p.input_profile', 'p.zone_profile', 'p.zone_label', 'p.service', 'p.min_qty', 'p.max_qty', 'p.extra_input',
    ];

    /** Satu baris per SKU. Harga akun tidak diambil dari basis data untuk halaman publik. */
    public function priceDirectory(array $filters): array
    {
        $catalog = $this->catalog();
        $categories = array_intersect_key(CategoryLabel::TYPES, $catalog);
        $tabs = $catalog === [] ? [] : MemberServices::tabs($this->sellable()->whereIn('c.type', array_keys($categories))->reorder()
            ->groupBy('c.type', 'c.slug')->get(['c.type', 'c.slug', DB::raw('COUNT(*) AS total')]));
        [$type, $slugs, $category] = $tabs === [] ? [null, [], null] : MemberServices::resolve($filters['kategori'] ?? null, $filters['brand'] ?? '', $tabs);
        $listed = $slugs ? GameRegion::cards($this->sellable()->whereIn('c.slug', $slugs)->orderBy('p.brand'), ['c.type', 'p.brand'])->groupBy('type')->all() : $catalog;
        $brands = collect($type ? ($listed[$type] ?? []) : collect($catalog)->flatten(1))
            ->pluck('brand')->uniqueStrict()->sortBy(fn ($name) => ServiceBrand::order($name, $type))->values()->all();
        $brand = in_array($filters['brand'] ?? null, $brands, true) ? $filters['brand'] : null;
        $search = $filters['q'] ?? '';
        $kind = null;
        $kinds = [];
        $regions = [];
        $region = null;
        $services = [];
        $service = null;
        if ($brands === []) {
            $products = new Paginated([], 0, 24);
        } else {
            $query = $this->sellable()->whereIn('c.type', array_keys($categories))
                ->when($type, fn ($query) => $query->where('c.type', $type))
                ->when($slugs, fn ($query) => $query->whereIn('c.slug', $slugs))
                ->when($brand, fn ($query) => $query->where('p.brand', $brand));
            $regions = $brand ? GameRegion::totals(clone $query, $brand) : [];
            $region = isset($regions[$filters['region'] ?? '']) ? $filters['region'] : array_key_first($regions);
            if ($region !== null) {
                $query->where('p.region', $region === GameRegion::UNKNOWN ? null : $region);
            }
            $kinds = $brand ? VariantFilter::kinds(VariantFilter::games($query)->cursor()) : [];
            $kind = in_array($filters['jenis_paket'] ?? null, $kinds, true) ? $filters['jenis_paket'] : null;
            $services = $brand ? self::serviceTotals($query) : [];
            $service = isset($services[$filters['tipe'] ?? '']) ? $filters['tipe'] : null;
            $query->when($service, fn ($query) => $query->where('p.service', $service));
            VariantFilter::apply($query, $brand, $kind, $search);
            $products = $query->orderBy('p.brand')->orderBy('p.id')->paginate(24, [...self::PUBLIC_FIELDS, 'p.sku'])
                ->appends(array_diff_key($filters, ['page' => true]));
        }

        return compact('products', 'categories', 'tabs', 'category', 'brands', 'brand', 'regions', 'region', 'kinds', 'kind', 'services', 'service', 'search');
    }

    /** @return array<string, int> jumlah layanan per jenis, hanya untuk platform sosial media */
    private static function serviceTotals(Builder $query): array
    {
        $totals = (clone $query)->reorder()->whereNotNull('p.service')->groupBy('p.service')->pluck(DB::raw('COUNT(*) AS total'), 'p.service')->map(fn ($total) => (int) $total)->all();

        return array_replace(array_intersect_key(SocialService::TYPES, $totals), array_intersect_key($totals, SocialService::TYPES));
    }

    /** @return array<string, int> */
    public function brandServices(string $category, string $brand): array
    {
        return self::serviceTotals($this->brandQuery($category, $brand, null));
    }

    public function brandProducts(string $category, string $brand, ?string $region = null, ?string $kind = null, string $search = '', ?string $service = null): LengthAwarePaginator
    {
        $query = $this->brandQuery($category, $brand, $region)->when($service, fn ($query) => $query->where('p.service', $service));
        VariantFilter::apply($query, $brand, $kind, $search);
        if ((clone $query)->whereNotNull('p.min_qty')->exists()) {
            // Satu platform dapat berisi ribuan layanan, jadi urutan dan halamannya dikerjakan basis data.
            return $query->orderBy('p.name')->orderBy('p.id')->paginate(24, [...self::PUBLIC_FIELDS, 'p.sku'])->withQueryString();
        }
        $products = $query->orderBy('p.id')->get([...self::PUBLIC_FIELDS, 'p.sku'])->keyBy('sku')->all();
        $names = array_map(fn (object $row) => str_replace('.', '', ProductVariant::name($row)), $products);
        // Urutan alami membuat 5, 12, lalu 1.050 Diamonds. Urutan basis data menaruh 1.050 lebih dahulu.
        uasort($names, strnatcasecmp(...));
        $products = array_map(fn (string|int $sku) => $products[$sku], array_keys($names));
        $page = Paginator::resolveCurrentPage();

        return (new Paginated(array_slice($products, ($page - 1) * 24, 24), count($products), 24, $page, ['path' => Paginator::resolveCurrentPath()]))
            ->withQueryString();
    }

    /** @return list<string> Jenis paket yang dapat dipilih. Kosong untuk layanan selain gim. */
    public function brandKinds(string $category, string $brand, ?string $region): array
    {
        return VariantFilter::kinds(VariantFilter::games($this->brandQuery($category, $brand, $region))->cursor());
    }

    private function brandQuery(string $category, string $brand, ?string $region): Builder
    {
        return $this->sellable()->where('c.slug', $category)->where('p.brand', $brand)
            ->when($region, fn ($query) => $region === GameRegion::UNKNOWN ? $query->whereNull('p.region') : $query->where('p.region', $region));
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
        $info = DB::table('settings')->whereIn('key', [...array_keys(self::CONTACT_RULES), 'min_deposit', 'site_name', 'maintenance_message'])->pluck('value', 'key');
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

    public function supportWhatsapp(?iterable $company = null): ?array
    {
        $number = $company === null
            ? DB::table('settings')->where('key', 'support_whatsapp')->value('value')
            : ($company['support_whatsapp'] ?? null);
        if (! is_string($number) || ! preg_match('/\A628[0-9]{7,12}\z/', $number)) {
            return null;
        }

        return ['url' => 'https://wa.me/'.$number, 'number' => '0'.substr($number, 2)];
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
