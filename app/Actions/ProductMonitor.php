<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Services\CatalogSyncService;
use App\Services\H2hPricing;
use App\Services\Suppliers\PartnerNotifications;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kondisi jual setiap SKU: pemasok yang sedang melayani, margin, dan alasan bila tidak bisa dijual.
 * Aturannya sama dengan pembelian, jadi SKU berstatus siap di sini memang dapat dipesan.
 */
final class ProductMonitor
{
    public const STATES = ['ready' => 'Siap dijual', 'blocked' => 'Aktif tanpa pemasok', 'inactive' => 'Nonaktif'];

    private const PER_PAGE = 30;

    public function index(array $filters): array
    {
        // Ringkasan per merek hanya ratusan baris, jadi tab dan halaman dihitung dari satu kueri.
        $groups = DB::query()->fromSub($this->products($filters), 'items')
            ->when($filters['state'] ?? null, fn ($query, $state) => match ($state) {
                'ready' => $query->where('status', 'active')->whereNotNull('route'),
                'blocked' => $query->where('status', 'active')->whereNull('route'),
                default => $query->where('status', '!=', 'active'),
            })
            ->when($filters['source'] ?? null, fn ($query, $source) => $query->where('route', $source))
            ->groupBy('category', 'brand')->orderBy('category')->orderBy('brand')
            ->selectRaw("category, brand, COUNT(*) AS total,
                SUM(CASE WHEN status = 'active' AND route IS NOT NULL THEN 1 ELSE 0 END) AS ready,
                SUM(CASE WHEN status = 'active' AND route IS NULL THEN 1 ELSE 0 END) AS blocked,
                SUM(CASE WHEN status = 'active' AND route = 'vip' THEN 1 ELSE 0 END) AS vip,
                MIN(CASE WHEN status = 'active' AND route IS NOT NULL THEN price END) AS lowest")
            ->get();
        $selected = $filters['category'] ?? null;
        $rows = $selected ? $groups->where('category', $selected === 'none' ? null : $selected)->values() : $groups;
        $page = Paginator::resolveCurrentPage();

        return [
            // Pembelian memeriksa jalur utama lebih dulu, termasuk untuk SKU yang dilayani pemasok lain.
            'accepting' => TradingMode::ordersEnabled(), 'suppliers' => $this->suppliers(), 'states' => self::STATES,
            'notifications' => SupplierRegistry::enabled(SupplierRegistry::OMNISAKU) ? app(PartnerNotifications::class)->summary() : null,
            'tabs' => $groups->groupBy(fn ($row) => $row->category ?? 'none')->map(fn (Collection $rows) => (int) $rows->sum('total'))->all(),
            'totals' => ['total' => (int) $rows->sum('total'), 'ready' => (int) $rows->sum('ready'), 'blocked' => (int) $rows->sum('blocked')],
            'brands' => new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page,
                ['path' => Paginator::resolveCurrentPath(), 'query' => array_filter($filters, fn ($value) => $value !== null)]),
        ];
    }

    public function brand(string $category, string $brand): array
    {
        $products = Product::where('environment', TradingMode::current())->where('brand', $brand)
            ->when($category === 'none', fn ($query) => $query->whereNull('category_id'),
                fn ($query) => $query->whereHas('category', fn ($query) => $query->where('type', $category)))
            ->with(['price', 'sellers' => fn ($query) => $query->where('supplier', '!=', 'sandbox')
                ->orderByRaw(SupplierRegistry::RANK_SQL)->orderBy('priority')->orderBy('cost')->orderBy('id')])
            ->orderBy('sku')->paginate(self::PER_PAGE)->withQueryString();
        abort_if($products->total() === 0, 404);
        $closed = SupplierRegistry::hidden();

        return ['category' => $category, 'brand' => $brand, 'accepting' => TradingMode::ordersEnabled(),
            'products' => $products->through(fn (Product $product) => $this->inspect($product, $closed))];
    }

    private function inspect(Product $product, array $closed): array
    {
        $price = $product->price;
        $ceiling = $price ? H2hPricing::ceiling($price->price, $price->min_margin, $price->markup_bps) : 0;
        $route = null;
        $sellers = [];
        foreach ($product->sellers as $seller) {
            $issue = $this->issue($seller, $closed, $ceiling);
            $route ??= $issue === null ? $seller : null;
            $sellers[] = [
                'label' => SupplierRegistry::LABELS[$seller->supplier] ?? $seller->supplier, 'code' => $seller->buyer_sku_code, 'cost' => $seller->cost,
                'state' => $issue ?? match (true) {
                    ! $route->is($seller) => 'Cadangan siap',
                    $product->status === 'active' => 'Melayani pesanan',
                    default => 'Siap bila SKU diaktifkan',
                }, 'ready' => $issue === null,
                'margin' => $price ? $price->price - $seller->cost : null,
            ];
        }

        return [
            'product' => $product, 'price' => $price, 'sellers' => $sellers,
            'reason' => match (true) {
                $product->status !== 'active' => $product->resume_on_sync ? 'Dijeda otomatis sampai pemasok tersedia' : 'Dinonaktifkan admin atau menunggu kurasi',
                $sellers === [] => 'Belum dipetakan ke pemasok',
                $route === null => 'Tidak ada pemasok yang memenuhi syarat',
                default => null,
            },
        ];
    }

    private function issue(SupplierProduct $seller, array $closed, int $ceiling): ?string
    {
        return match (true) {
            in_array($seller->supplier, $closed, true) => 'Jalur pemasok ditutup',
            $seller->is_blocked => in_array($seller->supplier, SupplierRegistry::TRACKED, true) ? 'Ditahan: diblokir admin atau paketnya berganti' : 'Diblokir admin',
            ! $seller->is_active => 'Tidak tersedia di pemasok',
            $seller->cost <= 0 => 'Modal belum valid',
            $seller->cost > $ceiling => 'Modal melewati batas harga jual',
            default => null,
        };
    }

    private function products(array $filters): Builder
    {
        // Pemasok pertama yang lolos seluruh syarat pembelian. Null berarti SKU tidak dapat dipesan. Jalur utama yang
        // sedang ditutup diberitahukan sekali di atas halaman, bukan sebagai ribuan SKU tanpa pemasok.
        $route = DB::table('supplier_products as s')->select('s.supplier')->whereColumn('s.product_id', 'p.id')
            ->whereNotIn('s.supplier', ['sandbox', ...SupplierRegistry::hidden()])
            ->where('s.is_active', true)->where('s.is_blocked', false)->where('s.cost', '>', 0)
            ->whereRaw(H2hPricing::coveredSql('pp'))
            ->orderByRaw(SupplierRegistry::RANK_SQL)->orderBy('s.priority')->orderBy('s.cost')->orderBy('s.id')->limit(1);

        return DB::table('products as p')->whereNull('p.deleted_at')->where('p.environment', TradingMode::current())
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'p.id')->where('pp.tier', 'public'))
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters) {
                $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(LOWER(p.brand) LIKE ? ESCAPE '!' OR LOWER(p.name) LIKE ? ESCAPE '!' OR LOWER(p.sku) LIKE ? ESCAPE '!')", [$term, $term, $term]);
            })
            ->select('c.type as category', 'p.brand', 'p.status', 'pp.price')->selectSub($route, 'route');
    }

    /** Kesehatan tiap pemasok, termasuk yang belum dinyalakan supaya admin tahu jalurnya ada. */
    private function suppliers(): array
    {
        $mode = TradingMode::current();
        $primary = CatalogSyncService::source();
        $sources = $primary === SupplierRegistry::OMNISAKU ? [$primary] : [$primary, ...SupplierRegistry::TRACKED];
        $closed = SupplierRegistry::closed();
        $offers = DB::table('catalog_offers')->where('environment', $mode)->whereIn('source', $sources)->groupBy('source')
            ->selectRaw('source, SUM(CASE WHEN available = ? THEN 1 ELSE 0 END) AS available', [true])->pluck('available', 'source');
        $mapped = DB::table('supplier_products as s')->join('products as p', 'p.id', '=', 's.product_id')->whereNull('p.deleted_at')
            ->where('p.environment', $mode)->whereIn('s.supplier', $sources)->groupBy('s.supplier')
            ->selectRaw('s.supplier, COUNT(DISTINCT s.product_id) AS total, SUM(CASE WHEN s.is_blocked = ? THEN 1 ELSE 0 END) AS held', [true])->get()->keyBy('supplier');
        $attempts = DB::table('transaction_attempts as a')->join('supplier_products as s', 's.id', '=', 'a.supplier_product_id')
            ->join('transactions as t', 't.id', '=', 'a.transaction_id')->where('t.environment', $mode)->where('t.mode', 'production')
            ->where('a.created_at', '>=', now()->subDay())->groupBy('s.supplier', 'a.result')
            ->selectRaw('s.supplier, a.result, COUNT(*) AS total')->get()->groupBy('supplier');
        $last = DB::table('catalog_syncs')->whereIn('id', DB::table('catalog_syncs')->where('environment', $mode)->whereIn('source', $sources)
            ->groupBy('source')->selectRaw('MAX(id)'))->get(['source', 'status', 'message', 'accepting', 'created_at'])->keyBy('source');

        return array_map(function (string $source) use ($primary, $closed, $offers, $mapped, $attempts, $last) {
            $enabled = $source === $primary ? CatalogSyncService::ready() : SupplierRegistry::enabled($source);
            $results = $attempts->get($source, collect())->pluck('total', 'result');
            $sync = $last->get($source);

            return [
                'source' => $source, 'label' => SupplierRegistry::LABELS[$source], 'enabled' => $enabled,
                'open' => $enabled && ($source === $primary ? TradingMode::ordersEnabled() : ! in_array($source, $closed, true)),
                'offers' => (int) $offers->get($source), 'mapped' => (int) $mapped->get($source)?->total,
                'held' => (int) $mapped->get($source)?->held,
                'success' => (int) $results->get('success'), 'failed' => (int) $results->get('failed'), 'pending' => (int) $results->get('pending'),
                'refused' => $sync?->accepting !== null && ! $sync->accepting,
                'sync' => $sync ? ['status' => $sync->status, 'message' => $sync->message, 'at' => Carbon::parse($sync->created_at)] : null,
            ];
        }, $sources);
    }
}
