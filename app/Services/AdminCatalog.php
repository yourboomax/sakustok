<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Support\Facades\DB;

class AdminCatalog
{
    public function category(User $admin, array $input, ?Category $category = null): void
    {
        DB::transaction(function () use ($admin, $input, $category) {
            AdminAudit::authorize($admin);
            $category = $category ? Category::where('type', '!=', 'sandbox')->lockForUpdate()->findOrFail($category->id) : new Category;
            if ($category->exists && $input['type'] !== 'social' && Product::withTrashed()->where('category_id', $category->id)->whereNotNull('min_qty')->exists()) {
                throw new H2hException('23', 'Kategori berisi layanan per 1.000. Jenisnya harus tetap Sosial Media.');
            }
            $before = $category->getAttributes();
            $category->fill($input)->save();
            AdminAudit::record($admin, 'category.saved', 'category', $category->id, $before, $input);
        });
    }

    public function product(User $admin, array $input, ?Product $product = null): Product
    {
        return DB::transaction(function () use ($admin, $input, $product) {
            AdminAudit::authorize($admin);
            $mode = TradingMode::guard();
            $product = $product ? Product::where('environment', $mode)->lockForUpdate()->findOrFail($product->id) : new Product(['environment' => $mode, 'sku' => $input['sku']]);
            $product->load(['price', 'sellers']);
            $before = $product->toArray();
            if ($product->perThousand() && ((int) $input['category_id'] !== $product->category_id || $input['needs_zone']
                || (array_key_exists('input_profile', $input) && $input['input_profile'] !== 'social') || isset($input['zone_profile']) || isset($input['zone_label']))) {
                throw new H2hException('23', 'Kategori dan format tujuan layanan per 1.000 harus mengikuti katalog.');
            }
            $auto = $input['locked'] ? null : $this->automatic($product, $input['brand']);
            $price = $auto['price'] ?? (int) $input['price'];
            [$margin, $markup] = $auto ? [0, $auto['markup_bps']] : $this->margin($product, $input, $price);
            $ceiling = H2hPricing::ceiling($price, $margin, $markup);
            if ($input['status'] === 'active' && ! $product->sellers->contains(
                fn ($seller) => $seller->supplier !== 'sandbox' && $seller->is_active && ! $seller->is_blocked
                    && $seller->cost > 0 && $seller->cost <= $ceiling
            )) {
                throw new H2hException('22', 'Aktifkan setelah ada seller di bawah harga dan margin.');
            }
            $before['price'] = $product->price?->price;
            $product->fill([
                'category_id' => $input['category_id'], 'name' => $input['name'], 'brand' => $input['brand'],
                ...array_intersect_key($input, array_flip(['description', 'process_estimate', 'notes'])),
                'needs_zone' => $input['needs_zone'],
                'input_profile' => array_key_exists('input_profile', $input) ? $input['input_profile'] : $product->input_profile,
                'zone_profile' => array_key_exists('zone_profile', $input) ? $input['zone_profile'] : $product->zone_profile,
                'zone_label' => array_key_exists('zone_label', $input) ? $input['zone_label'] : $product->zone_label,
                'status' => $input['status'], 'locked' => $input['locked'], 'resume_on_sync' => false,
            ])->save();
            $manual = $product->wasChanged('brand') || $price !== $product->price?->price
                || (isset($input['min_margin']) && $margin !== $product->price?->min_margin);
            $product->price()->updateOrCreate(['tier' => 'public'], [
                'price' => $price, 'min_margin' => $margin, 'markup_bps' => $markup, ...($auto ?? ($manual ? ['special_price' => null, 'special_bps' => 0] : [])),
            ]);
            AdminAudit::record($admin, 'product.saved', 'product', $product->id, $before, [...$input, 'price' => $price, 'resume_on_sync' => false]);

            return $product;
        }, 3);
    }

    /** Harga otomatis langsung mengikuti persentase saat disimpan. Null bila tarif atau pemasoknya belum ada. */
    private function automatic(Product $product, string $brand): ?array
    {
        $rules = H2hPricing::rules($product->environment);
        $seller = CatalogRepricer::seller($product, SupplierRegistry::closed());

        return H2hPricing::rule($rules, $brand) && $seller ? H2hPricing::quote($brand, $seller->cost, 0, $rules) : null;
    }

    /**
     * Harga yang dikunci adalah keputusan admin, jadi batasnya hanya modal. SKU otomatis tetap memakai
     * tambahan rupiahnya sampai persentase diisi, supaya harganya tidak jatuh ke modal.
     *
     * @return array{int, int} margin rupiah dan tarif persen yang disimpan
     */
    private function margin(Product $product, array $input, int $price): array
    {
        $current = $product->price;
        $markup = $current?->markup_bps ?? 0;
        if ($current && $current->special_price !== null && $price === $current->price && $product->brand === $input['brand']) {
            return [$current->min_margin, $markup];
        }
        if (isset($input['min_margin'])) {
            return [(int) $input['min_margin'], $markup];
        }
        if ($input['locked']) {
            return $current && $price === $current->price ? [$current->min_margin, $markup] : [0, 0];
        }

        return [$current && ! $product->locked ? $current->min_margin
            : (app(AdminOperations::class)->settings()['default_margin'] ?? 0), $markup];
    }

    public function archiveProduct(User $actor, int $id, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $reason) {
            AdminAudit::authorize($actor);
            $product = Product::where('environment', TradingMode::guard())->lockForUpdate()->findOrFail($id);
            $product->delete();
            AdminAudit::record($actor, 'product.archived', 'product', $id, ['deleted_at' => null], [
                'sku' => $product->sku, 'reason' => $reason, 'deleted_at' => $product->deleted_at->toIso8601String(),
            ]);
        }, 3);
    }

    public function restoreProduct(User $actor, int $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            AdminAudit::authorize($actor);
            $product = Product::onlyTrashed()->where('environment', TradingMode::guard())->lockForUpdate()->findOrFail($id);
            $before = ['sku' => $product->sku, 'deleted_at' => $product->deleted_at->toIso8601String()];
            $product->restore();
            AdminAudit::record($actor, 'product.restored', 'product', $id, $before, ['deleted_at' => null]);
        }, 3);
    }

    private function priorities(Product $product): array
    {
        return $product->sellers()->orderBy('id')->lockForUpdate()->pluck('priority', 'id')
            ->map(fn ($priority) => (int) $priority)->all();
    }

    private function logPriority(User $actor, SupplierProduct $seller, array $before, array $after): void
    {
        DB::table('seller_order_logs')->insert([
            'product_id' => $seller->product_id, 'supplier_product_id' => $seller->id, 'actor_id' => $actor->id,
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function restore(User $actor, Product $product, int $logId, string $reason, string $requestId): void
    {
        DB::transaction(function () use ($actor, $product, $logId, $reason, $requestId) {
            AdminAudit::authorize($actor, exclusive: true);
            $product = Product::where('environment', TradingMode::guard())->lockForUpdate()->findOrFail($product->id);
            $log = DB::table('seller_order_logs')->where('id', $logId)->where('product_id', $product->id)->first();
            abort_unless($log, 404);
            $seller = $product->sellers()->lockForUpdate()->findOrFail($log->supplier_product_id);
            abort_unless(User::lockForUpdate()->findOrFail($actor->id)->isAdmin(), 403);
            if (DB::table('audit_logs')->where('request_id', $requestId)->exists()) {
                throw new H2hException('24', 'Pemulihan sudah diproses. Muat ulang riwayat.', 409);
            }
            $target = json_decode($log->before, true, flags: JSON_THROW_ON_ERROR);
            $expected = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
            $current = $this->priorities($product);
            if ($expected != $current || ! isset($target[$seller->id]) || $current[$seller->id] === $target[$seller->id]) {
                throw new H2hException('24', 'Urutan seller sudah berubah. Periksa riwayat terbaru.', 409);
            }
            $seller->update(['priority' => $target[$seller->id]]);
            $result = $this->priorities($product);
            $this->logPriority($actor, $seller, $current, $result);
            AdminAudit::record($actor, 'seller.priority.restored', 'supplier_product', $seller->id,
                ['priorities' => $current], ['priorities' => $result, 'log' => $logId, 'reason' => $reason], $requestId);
        }, 3);
    }

    public function seller(User $admin, Product $product, array $input, ?SupplierProduct $seller = null, ?string $source = null): void
    {
        DB::transaction(function () use ($admin, $product, $input, $seller, $source) {
            AdminAudit::authorize($admin);
            $product = Product::where('environment', TradingMode::guard())->lockForUpdate()->findOrFail($product->id);
            $seller = $seller ? $product->sellers()->lockForUpdate()->findOrFail($seller->id)
                : $product->sellers()->make(['supplier' => $source ?? CatalogSyncService::source(), 'buyer_sku_code' => $input['buyer_sku_code']]);
            // Kode manual tidak membawa pernyataan kesetaraan. SKU VIP atau Omnisaku hanya dipetakan dari katalog.
            if (! $seller->exists && $source === null && $product->sellers()->whereIn('supplier', SupplierRegistry::TRACKED)->exists()) {
                throw new H2hException('22', 'SKU ini memakai pemasok lain. Tambahkan seller lewat Katalog pemasok.');
            }
            // Modal menjadi batas harga pesanan. Untuk pemasok ini nilainya hanya boleh berasal dari katalognya.
            if ($seller->exists && in_array($seller->supplier, SupplierRegistry::TRACKED, true)) {
                $input = array_intersect_key($input, array_flip(['priority', 'is_blocked']));
            }
            abort_if($product->sellers()->where('priority', $input['priority'])->where('id', '!=', $seller->id)->exists(), 422,
                'Nomor prioritas sudah dipakai seller lain pada SKU ini.');
            $priorities = $this->priorities($product);
            $before = $seller->getAttributes();
            $product->load('price');
            $seller->fill($input)->save();
            // Cadangan VIP boleh lebih mahal. Pembelian tetap menolaknya sampai harga jual menutup modalnya.
            if ($product->status === 'active' && $seller->is_active && ! $seller->is_blocked && SupplierRegistry::rank($seller->supplier) === 0) {
                $margin = max(0, $product->price?->min_margin ?? 0);
                if ($product->price && $seller->cost > H2hPricing::ceiling($product->price->price, $margin, $product->price->markup_bps)) {
                    throw new H2hException('22', 'Harga jual tidak mencakup modal seller dan margin minimum.');
                }
            }
            $result = $this->priorities($product);
            if ($priorities !== $result) {
                $this->logPriority($admin, $seller, $priorities, $result);
            }
            $ceiling = $product->price ? H2hPricing::ceiling($product->price->price, $product->price->min_margin, $product->price->markup_bps) : 0;
            $before['product_status'] = $product->status;
            if ($product->status === 'active' && ! $product->sellers()->available()->where('supplier', '!=', 'sandbox')->where('cost', '<=', $ceiling)->exists()) {
                $product->update(['status' => 'inactive']);
            }
            AdminAudit::record($admin, 'seller.saved', 'supplier_product', $seller->id, $before, [...$input, 'product_status' => $product->status]);
        }, 3);
    }
}
