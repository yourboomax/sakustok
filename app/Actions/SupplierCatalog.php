<?php

namespace App\Actions;

use App\Models\Category;
use App\Services\AdminOperations;
use App\Services\CatalogSyncService;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SupplierCatalog
{
    private function offers(string $source): Builder
    {
        return DB::table('catalog_offers as o')
            ->leftJoin('supplier_products as s', fn ($join) => $join->on('s.buyer_sku_code', '=', 'o.buyer_sku_code')->on('s.supplier', '=', 'o.source'))
            ->leftJoin('products as p', 'p.id', '=', 's.product_id')
            ->leftJoin('product_prices as price', fn ($join) => $join->on('price.product_id', '=', 'p.id')->where('price.tier', 'public'))
            ->where('o.source', $source)->where('o.environment', TradingMode::current())
            ->select('o.*', 'p.id as product_id', 'p.deleted_at as archived_at', 'p.sku', 'p.locked', 's.is_blocked', 'price.price as selling_price', 'price.min_margin');
    }

    public function index(array $filters): array
    {
        $source = $filters['source'] ?? CatalogSyncService::source();
        $mode = TradingMode::current();
        $query = $this->offers($source);
        match ($filters['status'] ?? null) {
            'new' => $query->whereNull('s.id')->where('o.available', true),
            'mapped' => $query->whereNotNull('s.id'),
            'unavailable' => $query->where('o.available', false),
            default => null,
        };
        if (filled($filters['q'] ?? null)) {
            $search = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->where('o.product_name', 'like', $search)->orWhere('o.brand', 'like', $search)
                ->orWhere('o.buyer_sku_code', 'like', $search)->orWhere('o.seller_name', 'like', $search)->orWhere('p.sku', 'like', $search));
        }
        if (filled($filters['category'] ?? null)) {
            $query->where('o.category', $filters['category']);
        }

        return [
            'source' => $source, 'ready' => CatalogSyncService::ready($source),
            'sources' => array_intersect_key(SupplierRegistry::LABELS, array_flip(CatalogSyncService::sources())),
            'margin' => app(AdminOperations::class)->settings()['default_margin'],
            'unmapped' => $this->offers($source)->whereNull('s.id')->where('o.available', true)->where('o.cost', '>', 0)->count(),
            'offers' => $query->orderBy('o.brand')->orderBy('o.cost')->orderBy('o.id')->paginate(25)->withQueryString(),
            'categories' => DB::table('catalog_offers')->where('source', $source)->where('environment', $mode)
                ->distinct()->orderBy('category')->pluck('category', 'category')->all(),
            'history' => DB::table('catalog_syncs')->where('source', $source)->where('environment', $mode)->latest('id')->limit(5)->get(),
        ];
    }

    public function detail(int $id, AdminOperations $operations): array
    {
        $source = DB::table('catalog_offers')->where('id', $id)->whereIn('source', CatalogSyncService::sources())->value('source');
        abort_unless($source, 404);
        $offer = $this->offers($source)->where('o.id', $id)->first();
        abort_unless($offer && ! $offer->product_id && $offer->available, 404);

        return [
            'offer' => $offer, 'margin' => $operations->settings()['default_margin'], 'brandNames' => AdminPanel::brandNames(),
            'categories' => Category::where('type', '!=', 'sandbox')->orderBy('name')->pluck('name', 'id')->all(),
        ];
    }
}
