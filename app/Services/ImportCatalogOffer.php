<?php

namespace App\Services;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Suppliers\OmnisakuOffer;
use App\Services\Suppliers\SupplierRegistry;
use App\Support\ProductInputProfile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ImportCatalogOffer
{
    public function __construct(private AdminCatalog $catalog) {}

    public function import(User $actor, int $offerId, array $input): Product
    {
        abort_unless($actor->isAdmin(), 403);
        $mode = TradingMode::guard();
        try {
            return DB::transaction(function () use ($actor, $offerId, $input, $mode) {
                AdminAudit::authorize($actor);
                $offer = DB::table('catalog_offers')->whereIn('source', CatalogSyncService::sources())->where('environment', $mode)
                    ->where('id', $offerId)->lockForUpdate()->first();
                abort_unless($offer, 404);
                $source = $offer->source;
                $terms = $offer->terms === null ? null : json_decode($offer->terms, true);
                $mixed = false;
                if (! $offer->available || (int) $offer->catalog_sync_id !== (int) $input['version']) {
                    throw new H2hException('22', 'Penawaran berubah atau tidak tersedia. Periksa katalog terbaru.');
                }
                if (SupplierProduct::where('supplier', $source)->where('buyer_sku_code', $offer->buyer_sku_code)->exists()) {
                    throw new H2hException('24', 'Kode pembeli sudah dipetakan ke produk lain.');
                }
                if ($input['target'] === 'new') {
                    $margin = (int) $input['margin'];
                    $quote = H2hPricing::quote($input['brand'], (int) $offer->cost, $margin, H2hPricing::rules($mode));
                    // Nama, merek, kategori dan SKU publik harus dikurasi, bukan diteruskan dari respons seller.
                    $product = $this->catalog->product($actor, [
                        'sku' => $input['sku'], 'name' => $input['name'], 'brand' => $input['brand'],
                        'category_id' => $input['category_id'], 'needs_zone' => (bool) $input['needs_zone'],
                        'min_margin' => $margin, 'price' => $quote['price'],
                        'status' => 'inactive', 'locked' => true,
                        ...($terms !== null ? OmnisakuOffer::attributes($terms) : (ProductInputProfile::forSupplier($source, $offer->brand) ?? [])),
                    ]);
                    $product->price()->update($quote);
                } else {
                    $product = Product::where('environment', $mode)->where('sku', $input['existing_sku'])->lockForUpdate()->first();
                    $suppliers = $product?->sellers()->distinct()->pluck('supplier')->all() ?? [];
                    $others = array_diff($suppliers, [$source]);
                    // Dua kode dari VIP selalu berarti dua paket, jadi kesetaraannya juga harus dinyatakan.
                    $mixed = $others !== [] || ($source === SupplierRegistry::VIP && $suppliers !== []);
                    // Hanya Digiflazz dan VIP yang boleh saling menggantikan. Satu SKU digital berisi satu paket Omnisaku.
                    if (! $product || ($source === SupplierRegistry::OMNISAKU && $suppliers !== [])
                        || ($others !== [] && array_diff([$source, ...$others], [CatalogSyncService::source(), SupplierRegistry::VIP]) !== [])) {
                        throw new H2hException('21', 'SKU tidak ditemukan atau sumber seller berbeda. Gunakan SKU terpisah.');
                    }
                    if ($mixed && $this->differs($product, $source, $offer)) {
                        throw new H2hException('23', 'Kategori atau format tujuan penawaran ini berbeda dari SKU. Gunakan SKU terpisah.');
                    }
                    // Nama yang mirip bukan bukti barangnya sama. Kesetaraan harus dinyatakan admin dan diaudit.
                    if ($mixed && ! ($input['equivalent'] ?? false)) {
                        throw new H2hException('23', 'Pastikan merek, nominal, wilayah dan format tujuan sama persis, lalu centang pernyataan kesetaraan.');
                    }
                    if (OfferCategory::type($offer) === null
                        && ($product->status !== 'inactive' || ! $product->locked || $product->resume_on_sync)) {
                        throw new H2hException('22', 'Kategori perlu kurasi. Gunakan SKU baru atau SKU nonaktif yang terkunci tanpa pengaktifan otomatis.');
                    }
                }
                if (($terms['type'] ?? null) === 'sosmed') {
                    if ($input['target'] !== 'new' || $product->category()->value('type') !== 'social') {
                        throw new H2hException('23', 'Gunakan SKU baru dengan kategori Sosial Media.');
                    }
                    $product->update(OmnisakuOffer::attributes($terms));
                }
                $priority = 1 + (int) $product->sellers()->max('priority');
                if ($priority > 9999) {
                    throw new H2hException('22', 'Atur ulang prioritas seller sebelum menambahkan pemetaan.');
                }
                $this->catalog->seller($actor, $product, [
                    'buyer_sku_code' => $offer->buyer_sku_code, 'seller_name' => $offer->seller_name,
                    'cost' => (int) $offer->cost, 'priority' => $priority, 'is_active' => true, 'is_blocked' => false,
                    'terms' => $terms,
                ], source: $source);
                AdminAudit::record($actor, 'catalog.imported', 'product', $product->id, [], [
                    'source' => $source, 'offer' => $offer->id, 'sync' => $offer->catalog_sync_id, 'priority' => $priority,
                    ...($mixed ? ['equivalent' => true, 'package' => $offer->brand.' · '.$offer->product_name] : []),
                ]);

                return $product;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new H2hException('24', 'SKU internal atau kode pembeli sudah terdaftar.', 409);
        }
    }

    /**
     * Perbedaan yang pasti dapat dibaca mesin. Robux via username, voucher dan via login berbagi nama
     * yang sama, jadi pernyataan admin saja tidak cukup untuk menggabungkannya.
     */
    private function differs(Product $product, string $source, object $offer): bool
    {
        $type = OfferCategory::type($offer);
        $current = $product->category()->value('type');
        $username = (ProductInputProfile::forSupplier($source, $offer->brand)['input_profile'] ?? null) === 'username';

        return ($type !== null && $current !== null && $type !== $current) || $username !== ($product->input_profile === 'username');
    }
}
