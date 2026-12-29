<?php

namespace App\Actions;

use App\Models\Announcement;
use App\Models\BalanceMutation;
use App\Models\Deposit;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\CatalogService;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayChannels;
use App\Services\Deposits\TripaySandbox;
use App\Services\H2hException;
use App\Services\MemberInsights;
use App\Services\MemberServices;
use App\Services\ResellerTools;
use App\Services\TradingMode;
use App\Services\VariantFilter;
use App\Services\WalletService;
use App\Support\GameRegion;
use App\Support\ProductInputProfile;
use App\Support\ProductVariant;
use App\Support\ServiceBrand;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginated;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MemberPanel
{
    /** Urutan kategori mengikuti panel reseller pada umumnya: game dulu, lalu pulsa dan PPOB. */
    public const CATEGORIES = [
        'game' => 'Top up game', 'pulsa' => 'Pulsa', 'data' => 'Paket data',
        'voucher' => 'Voucher', 'ppob' => 'PPOB & tagihan', 'streaming' => 'Streaming', 'social' => 'Sosial Media',
        'digital' => 'Produk digital',
    ];

    public const STATUSES = ['pending' => 'Diproses', 'success' => 'Berhasil', 'failed' => 'Gagal'];

    public const PERIODS = ['today' => 'Hari ini', '7d' => '7 hari terakhir', '30d' => '30 hari terakhir', 'month' => 'Bulan ini'];

    private const PACKAGES = 48;

    public function __construct(private CatalogService $catalog, private WalletService $wallet) {}

    private function orders(User $user): Builder
    {
        return Transaction::where('user_id', $user->id)->where('mode', 'production');
    }

    public function home(User $user): array
    {
        $today = now('Asia/Jakarta')->startOfDay()->utc();
        $stats = $this->orders($user)->where('created_at', '>=', $today)
            ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN status = 'success' THEN ".Transaction::NET_PRICE.' ELSE 0 END) AS spent')
            ->first();
        $walletToday = BalanceMutation::where('user_id', $user->id)->where('created_at', '>=', $today)
            ->selectRaw("SUM(CASE WHEN type = 'adjustment' THEN amount ELSE 0 END) AS adjustment, SUM(CASE WHEN type IN ('refund', 'partial_refund') THEN amount ELSE 0 END) AS refund")->first();
        $tiles = MemberServices::tiles();
        $balance = $this->wallet->amount($user->id);

        return [
            'balance' => $balance, 'lowBalance' => ResellerTools::lowBalance($user, $balance),
            'ordersEnabled' => TradingMode::ordersEnabled(),
            'depositsEnabled' => TradingMode::depositProcessingEnabled() && DepositMethods::forMember($user) !== [],
            'today' => [
                'total' => (int) $stats->total, 'success' => (int) $stats->success, 'pending' => (int) $stats->pending,
                'spent' => (int) $stats->spent, 'refund' => (int) $walletToday->refund,
                'adjustment' => (int) $walletToday->adjustment,
            ],
            'serviceTiles' => $tiles, 'featured' => $this->featured(),
            'answeredTickets' => DB::table('member_tickets')->where('user_id', $user->id)->where('status', 'answered')->count(),
            'recent' => $this->orders($user)->with('product:id,name,brand')->latest('id')->limit(5)->get(),
            'recentDeposits' => Deposit::where('user_id', $user->id)->latest('id')->limit(3)->get(),
            'announcements' => Announcement::visible()->latest('published_at')->limit(3)->get(['id', 'title', 'body', 'level', 'published_at']),
        ];
    }

    /** Pintasan ke layanan yang paling sering dicari dan benar-benar ada di katalog. Satu merek tampil sekali. */
    private function featured(): array
    {
        $catalog = $this->catalog->brands('production');
        $brands = [];
        foreach (array_keys(self::CATEGORIES) as $category) {
            foreach ($catalog[$category] ?? [] as $item) {
                if (ServiceBrand::isFeatured($item['brand'])) {
                    $brands[ServiceBrand::label($item['brand'])] ??= ['brand' => $item['brand'], 'category' => $category];
                }
            }
        }
        usort($brands, fn (array $a, array $b) => ServiceBrand::order($a['brand']) <=> ServiceBrand::order($b['brand']));
        $games = array_values(array_filter($brands, fn (array $item) => $item['category'] === 'game'));
        $others = array_values(array_filter($brands, fn (array $item) => $item['category'] !== 'game'));

        // Separuh gim, separuh pulsa dan dompet, supaya baris ini tidak dipenuhi satu jenis layanan.
        return [...array_slice($games, 0, max(6, 12 - count($others))), ...array_slice($others, 0, max(6, 12 - count($games)))];
    }

    public function reorder(User $user, int $id): array
    {
        $previous = $this->orders($user)->where('status', 'success')->where('environment', TradingMode::guard())->findOrFail($id);
        abort_unless(Product::whereKey($previous->product_id)->where('sku', $previous->sku)->exists(), 404);

        return [...$this->buy($user, ['sku' => $previous->sku, 'repeat' => true]), 'previous' => $previous];
    }

    public function buy(User $user, array $filters): array
    {
        $selected = isset($filters['sku'])
            ? collect($this->catalog->products('production', ['sku' => $filters['sku']]))->firstWhere('status', 'active')
            : null;
        $category = $selected['category'] ?? $filters['layanan'] ?? null;
        $category = array_key_exists((string) $category, self::CATEGORIES) ? $category : array_key_first(self::CATEGORIES);
        $tabs = MemberServices::tabs();
        $wanted = $selected['brand'] ?? $filters['brand'] ?? '';
        $section = $selected ? null : ($filters['jenis'] ?? null);
        if ($section !== null && $tabs[$section]['type'] !== $category) {
            $section = null;
        }
        if ($selected) {
            // Pilihan lain di sekitar SKU ini tetap satu jenis dengannya.
            $slug = Product::where('sku', $selected['sku'])->join('categories', 'categories.id', '=', 'products.category_id')->value('categories.slug');
            $section = array_key_first(array_filter($tabs, fn (array $tab) => $tab['type'] === $category && in_array($slug, $tab['slugs'], true)));
        }
        // Pulsa, paket telepon dan masa aktif berbeda barang walaupun operatornya sama, jadi tidak pernah digabung.
        $section ??= MemberServices::defaultSection($category, $wanted, $tabs);
        $slugs = $section ? $tabs[$section]['slugs'] : [];
        $brands = $this->catalog->brands('production', $slugs)[$category] ?? [];
        usort($brands, fn (array $a, array $b) => ServiceBrand::order($a['brand'], $category) <=> ServiceBrand::order($b['brand'], $category));
        $brand = in_array($wanted, array_column($brands, 'brand'), true) ? $wanted : '';
        $regions = $this->catalog->regions('production', $category, $brand, $slugs);
        // Nominal langsung tampil begitu layanan dipilih. Akun lintas wilayah tidak bisa saling diisi, jadi tidak pernah dicampur.
        $region = $selected ? ($selected['region'] ?? GameRegion::UNKNOWN) : ($filters['region'] ?? null);
        $region = isset($regions[$region]) ? $region : array_key_first($regions);
        $search = trim($filters['q'] ?? '');
        $kinds = [];
        $kind = $selected ? null : ($filters['jenis_paket'] ?? null);
        // Beli lagi hanya menampilkan SKU asal. Tautan katalog tetap memberi pilihan nominal lain.
        $social = $category === 'social';
        $services = $social && $brand !== '' ? $this->catalog->services('production', $brand) : [];
        $service = $selected['service'] ?? (isset($services[$filters['tipe'] ?? '']) ? $filters['tipe'] : null);
        $pages = match (true) {
            $brand === '' || isset($filters['repeat']) => null,
            // Setiap layanan sosial media berbeda syarat dan kecepatannya, jadi tidak ada kembaran yang disatukan.
            $social => $this->catalog->paginate('production', ['category' => $category, 'brand' => $brand, 'service' => $service, 'q' => $search, 'cheapest' => true], self::PACKAGES),
            default => $this->packages(['category' => $category, 'brand' => $brand, 'slugs' => $slugs, 'region' => $region], $selected['sku'] ?? null, $search, $kind, $kinds),
        };
        $products = $pages?->items() ?? [];
        if ($selected && ! in_array($selected['sku'], array_column($products, 'sku'), true)) {
            array_unshift($products, $selected);
        }
        if ($products !== []) {
            $metaBySku = Product::with('category:id,type')
                ->whereIn('sku', array_column($products, 'sku'))
                ->get(['id', 'category_id', 'sku', 'brand', 'needs_zone', 'input_profile', 'zone_profile', 'zone_label'])
                ->keyBy('sku');
            $isGame = $category === 'game';
            $products = array_map(function (array $item) use ($metaBySku, $isGame): array {
                $profile = ProductInputProfile::forProduct($metaBySku->get($item['sku']));
                $variant = ProductVariant::describe($item, $profile);

                return [
                    ...$item,
                    'title' => ServiceBrand::product($item['name'], $item['brand']),
                    'package' => $variant['name'],
                    'variant' => $variant,
                    'destination_label' => $profile['destination']['field'] ?? ($isGame ? 'User ID' : 'ID tujuan atau nomor HP'),
                    'destination_pattern' => $profile['destination']['pattern'],
                    'destination_inputmode' => $profile['destination']['inputmode'],
                    'destination_placeholder' => $isGame && $profile['input_profile'] === 'numeric' ? 'Contoh: 123456789' : $profile['destination']['placeholder'],
                    'zone_pattern' => $profile['zone']['pattern'],
                    'zone_inputmode' => $profile['zone']['inputmode'],
                    'zone_placeholder' => $profile['zone']['placeholder'],
                    'zone_label' => $profile['zone_label'],
                ];
            }, $products);
        }

        return [
            'balance' => $this->wallet->amount($user->id),
            'ordersEnabled' => TradingMode::ordersEnabled(),
            'tabs' => array_filter($tabs, fn (array $tab, string $key) => $tab['count'] > 0 || $key === ($section ?? $category), ARRAY_FILTER_USE_BOTH),
            'phone' => in_array($section, MemberServices::PHONE, true),
            'brands' => $brands,
            'products' => $products,
            'initialCategory' => $category,
            'initialSection' => $section,
            'initialBrand' => $brand,
            'regions' => isset($filters['repeat']) ? array_intersect_key($regions, [$region => 0]) : $regions,
            'region' => $region,
            'pages' => $pages, 'search' => $search, 'kinds' => $kinds, 'kind' => $kind,
            'perThousand' => $social, 'services' => $services, 'service' => $service,
            'unavailable' => isset($filters['sku']) && ! $selected,
            'initialSku' => $selected['sku'] ?? '',
        ];
    }

    /** Satu baris per nominal. Layanan terbesar berisi sekitar seribu SKU, jadi penyaringan kembar cukup di memori. */
    private function packages(array $filters, ?string $selected, string $search, ?string &$kind, array &$kinds): LengthAwarePaginator
    {
        // Kembaran yang sedang tidak bisa dipesan tidak boleh menutupi SKU lain yang siap, walaupun lebih murah.
        [$ready, $closed] = collect($this->catalog->products('production', $filters + ['cheapest' => true]))
            ->partition(fn (array $item) => $item['status'] === 'active');
        $items = [...$ready, ...$closed];
        $kinds = VariantFilter::kinds($items);
        $kind = in_array($kind, $kinds, true) ? $kind : null;
        // Filter dahulu agar SKU yang merinci bonus tidak tertutup oleh paket bertotal sama.
        if ($search !== '' || $kind !== null) {
            $items = array_filter($items, fn (array $item) => VariantFilter::matches($item, $kind, $search));
        }
        $packages = ServiceBrand::distinct($items, $selected);
        $page = Paginator::resolveCurrentPage();

        return (new Paginated(array_slice($packages, ($page - 1) * self::PACKAGES, self::PACKAGES), count($packages), self::PACKAGES, $page, [
            'path' => Paginator::resolveCurrentPath(),
        ]))->withQueryString();
    }

    private function categoryCounts(array $catalog): array
    {
        return array_map(fn (array $brands) => array_sum(array_column($brands, 'total')), $catalog);
    }

    public function history(User $user, array $filters): LengthAwarePaginator
    {
        return $this->filteredOrders($user, $filters)->with('product:id,name,brand,deleted_at')->latest('id')->paginate(20)->withQueryString();
    }

    public function orderDetail(User $user, int $id): ?Transaction
    {
        // Ownership lewat relasi user: ID pesanan milik orang lain selalu 404.
        return $this->orders($user)->with(['product:id,name,brand,region,description,process_estimate,notes', 'attempts' => fn ($query) => $query->oldest('id')])->find($id);
    }

    /** Status terbaru untuk polling JSON halaman riwayat; hanya milik user sendiri. */
    public function orderStatuses(User $user, array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($id) => is_int($id) || ctype_digit((string) $id)));
        if ($ids === []) {
            return [];
        }

        return $this->orders($user)->whereKey($ids)->get(['id', 'product_id', 'status', 'sn', 'sn_release_hash', 'sn_approval_id', 'cost', 'max_cost', 'needs_review', 'message', 'finalized_at', 'price', 'quantity', 'delivered_quantity', 'refunded_amount'])
            ->map(fn (Transaction $order) => [
                'id' => $order->id, 'status' => $order->status,
                ...($order->quantity === null ? [] : ['price' => $order->price, ...$order->quantityData()]),
                'label' => self::STATUSES[$order->status] ?? $order->status,
                'message' => $order->message,
                'finalized_at' => $order->finalized_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s \W\I\B'),
                'sn' => $order->memberSn(), 'needs_review' => (bool) $order->needs_review,
            ])->all();
    }

    /** Pertahankan format CSV lama bila tidak ada pesanan per jumlah. Pesanan baru masuk ekspor berikutnya. */
    public function orderExport(User $user, array $filters): array
    {
        $query = $this->filteredOrders($user, $filters);
        $last = (clone $query)->max('id') ?? 0;
        $query->where('id', '<=', $last);

        return [$query->with('product:id,name')->lazyByIdDesc(500), (clone $query)->whereNotNull('quantity')->exists()];
    }

    public function filteredOrders(User $user, array $filters): Builder
    {
        $query = $this->orders($user);
        if (isset($filters['grup'])) {
            MemberInsights::filter($query, $filters['grup']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->utc());
        }
        if (isset($filters['until'])) {
            $query->where('created_at', '<', Carbon::parse($filters['until'], 'Asia/Jakarta')->startOfDay()->addDay()->utc());
        }
        if (filled($filters['q'] ?? null)) {
            $search = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('ref_id', 'like', $search)->orWhere('trx_id', 'like', $search)
                ->orWhere('destination', 'like', $search)->orWhere('sku', 'like', $search));
        }

        return $query;
    }

    public function deposit(User $user): array
    {
        $service = app(DepositService::class);
        $quota = $service->quota();
        $count = $service->activeInvoiceCount($user->id);
        $groups = $channels = $held = [];
        $unavailable = false;
        $enabled = TradingMode::depositProcessingEnabled();
        if ($enabled && TripayChannels::enabled()) {
            try {
                $channels = app(TripayChannels::class)->available();
            } catch (H2hException) {
                $unavailable = true;
            }
        }
        $methods = DepositMethods::forMember($user);
        if (TripayChannels::enabled()) {
            $held = array_intersect_key($methods, array_filter($channels, fn ($channel) => $channel['held']));
            $methods = array_diff_key(array_intersect_key($methods, $channels + [BinancePay::METHOD => true]), $held);
        }
        foreach ($methods as $code => $label) {
            $group = match (TripayChannels::kind($code)) {
                'binance' => 'Binance Pay', 'qr' => 'QRIS', 'va' => 'Virtual Account',
                'store' => 'Gerai', 'wallet' => 'Dompet digital', default => 'Lainnya',
            };
            $groups[$group][$code] = $label;
        }

        return [
            'balance' => $this->wallet->amount($user->id),
            'depositsEnabled' => $groups !== [] && $enabled,
            'channelLimits' => array_intersect_key($channels, $methods),
            'channelsUnavailable' => $unavailable,
            'heldChannels' => $held,
            'tripayEntry' => app(TripaySandbox::class)->memberEntry($user),
            'minimum' => app(AdminOperations::class)->settings()['min_deposit'],
            'methodGroups' => $groups,
            'recent' => Deposit::where('user_id', $user->id)->latest('id')->limit(5)->get(),
            'activeInvoices' => $count,
            'invoiceQuota' => $quota,
            'quotaFull' => $quota > 0 && $count >= $quota,
        ];
    }

    public function deposits(User $user): LengthAwarePaginator
    {
        return Deposit::where('user_id', $user->id)->latest('id')->paginate(20);
    }

    public function mutations(User $user, array $filters): array
    {
        return [
            'balance' => $this->wallet->amount($user->id),
            'mutations' => BalanceMutation::where('user_id', $user->id)
                ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
                ->latest('id')->paginate(25)->withQueryString(),
        ];
    }

    public function prices(User $user, array $filters): array
    {
        $catalog = $this->catalog->brands('production');
        $tabs = MemberServices::tabs();
        [$category, $slugs, $value] = MemberServices::resolve($filters['kategori'] ?? null, $filters['brand'] ?? '', $tabs);
        $types = isset($filters['grup']) ? MemberInsights::categories($filters['grup']) : [];
        if ($types) {
            $catalog = array_intersect_key($catalog, array_flip($types));
            $tabs = array_filter($tabs, fn (array $tab) => in_array($tab['type'], $types, true));
        }
        $listed = $slugs ? array_intersect_key($this->catalog->brands('production', $slugs), $catalog) : $catalog;
        $brands = $category ? array_column($listed[$category] ?? [], 'brand') : array_merge(...array_values(array_map(fn ($rows) => array_column($rows, 'brand'), $catalog)));
        $brands = array_values(array_unique($brands));
        natcasesort($brands);
        $brands = array_values($brands);
        // Kategori yang diganti tidak boleh menyisakan layanan atau wilayah lama yang membuat daftar kosong.
        $brand = in_array($filters['brand'] ?? null, $brands, true) ? $filters['brand'] : null;
        $regions = $brand === null ? [] : $this->catalog->regions('production', $category, $brand, $slugs);
        $region = isset($regions[$filters['region'] ?? '']) ? $filters['region'] : null;
        $kinds = $brand === null ? [] : $this->catalog->kinds('production', ['category' => $category, 'slugs' => $slugs, 'categories' => $types, 'brand' => $brand, 'region' => $region]);
        $kind = in_array($filters['jenis_paket'] ?? null, $kinds, true) ? $filters['jenis_paket'] : null;
        $services = $brand === null ? [] : $this->catalog->services('production', $brand);
        $service = isset($services[$filters['tipe'] ?? '']) ? $filters['tipe'] : null;

        return [
            'services' => $services, 'service' => $service, 'kinds' => $kinds, 'kind' => $kind, 'search' => $filters['q'] ?? '',
            'ordersEnabled' => TradingMode::ordersEnabled(),
            'brands' => $brands, 'brand' => $brand, 'regions' => $regions, 'region' => $region,
            'products' => $this->catalog->paginate('production', [
                'member' => $user->id, 'favorites' => $filters['favorit'] ?? false,
                'category' => $category, 'slugs' => $slugs, 'categories' => $types, 'brand' => $brand, 'region' => $region, 'q' => $filters['q'] ?? null,
                'cheapest' => $brand !== null && ! isset($filters['urut']), 'kind' => $kind, 'service' => $service, 'sort' => $filters['urut'] ?? null,
                'available' => $filters['tersedia'] ?? false,
            ]),
            'counts' => $this->categoryCounts($catalog), 'tabs' => $tabs, 'category' => $value,
        ];
    }

    public function report(User $user, string $period, ?string $group = null): array
    {
        $now = now('Asia/Jakarta');
        $start = match ($period) {
            '7d' => $now->copy()->subDays(6)->startOfDay(),
            '30d' => $now->copy()->subDays(29)->startOfDay(),
            'month' => $now->copy()->startOfMonth(),
            default => $now->copy()->startOfDay(),
        };
        $orders = $this->orders($user)->where('transactions.created_at', '>=', $start->copy()->utc());
        if ($group) {
            MemberInsights::filter($orders, $group);
        }
        $totals = (clone $orders)->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN status = 'success' THEN ".Transaction::NET_PRICE.' ELSE 0 END) AS spent')->first();
        $byBrand = (clone $orders)->join('products', 'products.id', '=', 'transactions.product_id')
            ->groupBy('products.brand')->orderByDesc('spent')->orderBy('products.brand')
            ->selectRaw("products.brand AS brand, COUNT(*) AS total, SUM(CASE WHEN transactions.status = 'success' THEN 1 ELSE 0 END) AS success, SUM(CASE WHEN transactions.status = 'success' THEN ".Transaction::NET_PRICE.' ELSE 0 END) AS spent')
            ->limit(20)->get();
        $total = (int) $totals->total;

        return [
            'period' => $period, 'start' => $start, 'group' => $group,
            'totals' => [
                'total' => $total, 'success' => (int) $totals->success, 'failed' => (int) $totals->failed,
                'pending' => (int) $totals->pending, 'spent' => (int) $totals->spent,
                'rate' => $total > 0 ? intdiv((int) $totals->success * 100, $total) : null,
            ],
            'byBrand' => $byBrand,
        ];
    }

    public function integration(User $user): array
    {
        return [
            'credentials' => $user->apiCredentials()->get()->keyBy('mode'),
            'requests' => DB::table('api_logs')->where('user_id', $user->id)->latest('id')->limit(10)->get(),
            'deliveries' => DB::table('webhook_deliveries')->join('transactions', 'transactions.id', '=', 'transaction_id')
                ->where('transactions.user_id', $user->id)->latest('webhook_deliveries.id')->limit(10)
                ->get(['webhook_deliveries.id', 'webhook_deliveries.transaction_id', 'ref_id', 'attempt', 'http_status', 'delivered_at',
                    'outcome', 'next_retry_at', 'claim_token', 'post_started_at']),
        ];
    }
}
