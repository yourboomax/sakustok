<?php

namespace App\Services;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ImportCatalogOffer
{
    public function __construct(private AdminCatalog $catalog) {}

    public function import(User $actor, int $offerId, array $input): Product
    {
        abort_unless($actor->isAdmin(), 403);
        $mode = TradingMode::guard();
        $source = CatalogSyncService::source();
        try {
            return DB::transaction(function () use ($actor, $offerId, $input, $mode, $source) {
                AdminAudit::authorize($actor);
                $offer = DB::table('catalog_offers')->where('source', $source)->where('environment', $mode)
                    ->where('id', $offerId)->lockForUpdate()->first();
                abort_unless($offer, 404);
                if (! $offer->available || (int) $offer->catalog_sync_id !== (int) $input['version']) {
                    throw new H2hException('22', 'Penawaran berubah atau tidak tersedia. Periksa katalog terbaru.');
                }
                if (SupplierProduct::where('supplier', $source)->where('buyer_sku_code', $offer->buyer_sku_code)->exists()) {
                    throw new H2hException('24', 'Kode pembeli sudah dipetakan ke produk lain.');
                }
                if ($input['target'] === 'new') {
                    $margin = (int) $input['margin'];
                    // Nama, merek, kategori dan SKU publik harus dikurasi, bukan diteruskan dari respons seller.
                    $product = $this->catalog->product($actor, [
                        'sku' => $input['sku'], 'name' => $input['name'], 'brand' => $input['brand'],
                        'category_id' => $input['category_id'], 'needs_zone' => (bool) $input['needs_zone'],
                        'min_margin' => $margin, 'price' => (int) $offer->cost + $margin,
                        'status' => 'inactive', 'locked' => true,
                    ]);
                } else {
                    $product = Product::where('environment', $mode)->where('sku', $input['existing_sku'])->lockForUpdate()->first();
                    if (! $product || $product->sellers()->where('supplier', '!=', $source)->exists()) {
                        throw new H2hException('21', 'SKU tidak ditemukan atau sumber seller berbeda. Gunakan SKU terpisah.');
                    }
                    if (OfferCategory::type($offer) === null
                        && ($product->status !== 'inactive' || ! $product->locked || $product->resume_on_sync)) {
                        throw new H2hException('22', 'Kategori perlu kurasi. Gunakan SKU baru atau SKU nonaktif yang terkunci tanpa pengaktifan otomatis.');
                    }
                }
                $priority = 1 + (int) $product->sellers()->max('priority');
                if ($priority > 9999) {
                    throw new H2hException('22', 'Atur ulang prioritas seller sebelum menambahkan pemetaan.');
                }
                $this->catalog->seller($actor, $product, [
                    'buyer_sku_code' => $offer->buyer_sku_code, 'seller_name' => $offer->seller_name,
                    'cost' => (int) $offer->cost, 'priority' => $priority, 'is_active' => true, 'is_blocked' => false,
                ], source: $source);
                AdminAudit::record($actor, 'catalog.imported', 'product', $product->id, [], [
                    'source' => $source, 'offer' => $offer->id, 'sync' => $offer->catalog_sync_id, 'priority' => $priority,
                ]);

                return $product;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new H2hException('24', 'SKU internal atau kode pembeli sudah terdaftar.', 409);
        }
    }
}
