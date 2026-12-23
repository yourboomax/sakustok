<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LegacyCategoryReview
{
    /** Tidak memanggil guard() di pratinjau karena guard dapat menginisialisasi trading_mode. */
    public function preview(User $actor, ?string $sku): Paginator
    {
        abort_unless($actor->isAdmin(), 403);

        return $this->rows()->when(filled($sku), fn ($q) => $q->where('p.sku', $sku))
            ->orderBy('p.id')->orderBy('s.id')->simplePaginate(20)->withQueryString()
            ->through(function ($row) use ($actor) {
                $row->token = $this->token($row, $actor);
                $row->detected_type = OfferCategory::type($row);

                return $row;
            });
    }

    private function rows(): Builder
    {
        return DB::table('products as p')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->join('supplier_products as s', 's.product_id', '=', 'p.id')
            ->join('catalog_offers as o', fn ($join) => $join->on('o.source', '=', 's.supplier')
                ->on('o.environment', '=', 'p.environment')->on('o.buyer_sku_code', '=', 's.buyer_sku_code'))
            ->join('product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'p.id')->where('pp.tier', 'public'))
            ->where('p.environment', TradingMode::current())->whereNull('p.deleted_at')
            ->where('s.supplier', CatalogSyncService::source())->where('c.type', 'ppob')
            ->select(['p.id', 'p.sku', 'p.name', 'p.brand as public_brand', 'p.environment', 'p.category_id',
                'p.status', 'p.locked', 'p.resume_on_sync', 'p.needs_zone', 'p.input_profile', 'p.zone_profile',
                'p.zone_label', 'p.updated_at', 'c.slug', 'c.name as category_name', 'pp.price', 'pp.min_margin',
                's.id as seller_id', 's.buyer_sku_code', 's.cost', 's.is_active', 's.is_blocked', 's.priority',
                'o.id as offer_id', 'o.source', 'o.catalog_sync_id', 'o.category', 'o.brand', 'o.product_name',
                'o.buyer_sku_code as offer_code', 'o.cost as offer_cost', 'o.available'])
            ->selectSub(DB::table('settings')->select('value')->where('key', 'trading_mode'), 'saved_mode')
            ->selectSub(DB::table('supplier_products')->selectRaw('count(*)')->whereColumn('product_id', 'p.id'), 'sellers')
            ->selectSub(DB::table('audit_logs')->select('id')->where(function ($q) {
                $q->where(fn ($q) => $q->where('subject_type', 'product')->whereColumn('subject_id', 'p.id')
                    ->whereIn('action', ['product.saved', 'catalog.imported', 'product.category_held']))
                    ->orWhere(fn ($q) => $q->where('subject_type', 'supplier_product')->whereColumn('subject_id', 's.id')
                        ->where('action', 'seller.saved'))
                    ->orWhere(fn ($q) => $q->where('subject_type', 'category')->whereColumn('subject_id', 'c.id')
                        ->where('action', 'category.saved'));
            })->limit(1), 'explicit_mapping');
    }

    /** Jejak pola impor lama hanya menyaring kandidat. Keputusan tetap per SKU oleh admin. */
    private function token(object $row, User $actor): ?string
    {
        $base = substr(strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $row->buyer_sku_code)), 0, 56);
        if ($row->saved_mode !== $row->environment || OfferCategory::type($row) !== null || $row->explicit_mapping || $row->locked
            || ! in_array($row->status, ['active', 'inactive'], true) || (int) $row->sellers !== 1
            || $row->sku !== $base || $row->offer_code !== $row->buyer_sku_code
            || $row->slug !== Str::slug($row->category) || $row->category_name !== Str::limit($row->category, 60, '')
            || $row->public_brand !== Str::limit($row->brand, 100, '') || $row->name !== Str::limit($row->product_name, 120, '')
            || $row->needs_zone || $row->input_profile !== 'numeric' || $row->zone_profile || $row->zone_label
            || ! $row->available || ! $row->is_active || $row->is_blocked || (int) $row->priority !== 1
            || $row->cost <= 0 || $row->cost !== $row->offer_cost) {
            return null;
        }

        return hash_hmac('sha256', json_encode([$actor->id, $row], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function hold(User $actor, int $productId, array $input): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::transaction(function () use ($actor, $productId, $input) {
            $stale = new H2hException('22', 'Data berubah atau SKU tidak memenuhi syarat. Periksa ulang pratinjau.');
            $admin = User::lockForUpdate()->findOrFail($actor->id);
            abort_unless($admin->isAdmin(), 403);
            $mode = TradingMode::current();
            if (DB::table('settings')->where('key', 'trading_mode')->sharedLock()->value('value') !== $mode) {
                throw $stale;
            }
            // Urutan sama dengan pemetaan katalog. Semua bukti dibaca ulang setelah kunci diperoleh.
            $offer = DB::table('catalog_offers')->where('source', CatalogSyncService::source())
                ->where('environment', $mode)->where('id', $input['offer_id'])->lockForUpdate()->first();
            $product = Product::where('environment', $mode)->lockForUpdate()->find($productId);
            if (! $offer || ! $product || $product->sku !== $input['sku']) {
                throw $stale;
            }
            $product->price()->lockForUpdate()->get();
            $product->sellers()->orderBy('id')->lockForUpdate()->get();
            $product->category()->sharedLock()->get();
            $row = $this->rows()->where('p.id', $productId)->where('o.id', $offer->id)->first();
            $token = $row ? $this->token($row, $admin) : null;
            if (! $token || ! hash_equals($token, $input['token'])) {
                throw $stale;
            }

            $changes = ['category_id' => null, 'status' => 'inactive', 'locked' => true, 'resume_on_sync' => false];
            $product->update($changes);
            AdminAudit::record($admin, 'product.category_held', 'product', $productId, (array) $row,
                [...$changes, 'sku' => $product->sku, 'reason' => $input['reason']]);
        }, 3);
    }
}
