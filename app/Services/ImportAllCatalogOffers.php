<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Suppliers\OmnisakuOffer;
use App\Services\Suppliers\SupplierRegistry;
use App\Support\ProductInputProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportAllCatalogOffers
{
    public const INVALID_MARGIN = 'Margin harus berupa digit rupiah dari 0 sampai 1000000000 tanpa pemisah.';

    /** @var array<string, bool> */
    private array $usedSkus = [];

    /** @var array<string, Category> */
    private array $categoryCache = [];

    public function parseMargin(mixed $value): ?int
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/\A[0-9]+\z/', (string) $value)) {
            return null;
        }

        return (int) $value <= 1000000000 ? (int) $value : null;
    }

    public function parseDefaultMargin(mixed $value): ?int
    {
        $margin = $this->parseMargin($value);

        return $margin !== null && $margin <= 10000000 ? $margin : null;
    }

    public function import(?User $actor, int $margin, ?string $source = null): array
    {
        abort_if($actor && ! $actor->isAdmin(), 403);
        if ($margin < 0 || $margin > 1000000000) {
            throw new H2hException('23', 'Margin tidak valid.');
        }
        $mode = TradingMode::guard();
        $source ??= CatalogSyncService::source();
        if (! in_array($source, CatalogSyncService::sources(), true)) {
            throw new H2hException('99', 'Sumber katalog ini belum diaktifkan di server.');
        }
        // Daftar VIP banyak mengulang barang Digiflazz. Impor massal akan membuat SKU ganda.
        if ($source === SupplierRegistry::VIP) {
            throw new H2hException('22', 'VIP Payment hanya pelengkap. Petakan penawarannya satu per satu.');
        }
        $stats = ['created' => 0, 'curated' => 0, 'pending_curation' => 0, 'skipped' => 0];
        // SKU dimuat sekali. Kategori dibaca sekali per batch di dalam transaksi.
        $this->usedSkus = array_fill_keys(Product::withTrashed()->pluck('sku')->all(), true);

        $eligible = DB::table('catalog_offers as o')->where('o.source', $source)->where('o.environment', $mode)
            ->where('o.available', true)->where('o.cost', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('supplier_products as s')
                ->whereColumn('s.buyer_sku_code', 'o.buyer_sku_code')->whereColumn('s.supplier', 'o.source'));
        (clone $eligible)->select('o.id')->orderBy('o.id')
            ->chunkById(200, function ($batch) use ($actor, $eligible, $mode, $source, $margin, &$stats) {
                $used = $this->usedSkus;
                $stats = DB::transaction(function () use ($actor, $batch, $eligible, $mode, $source, $margin, $stats, $used) {
                    // Kewenangan admin dibaca ulang di setiap batch sebelum produk dibuat.
                    if ($actor) {
                        AdminAudit::authorize($actor);
                    }
                    $before = $stats;
                    // Sinkronisasi dapat mengganti kategori dan modal sejak pemilihan batch.
                    $offers = (clone $eligible)->whereIn('o.id', $batch->pluck('id'))->orderBy('o.id')->lockForUpdate()->get();
                    $this->categoryCache = Category::orderBy('id')->sharedLock()->get()->keyBy('slug')->all();
                    $this->usedSkus = $used;
                    $rules = H2hPricing::rules($mode);
                    foreach ($offers as $offer) {
                        $sku = $this->sku($source === SupplierRegistry::OMNISAKU ? Str::after($offer->buyer_sku_code, ':') : $offer->buyer_sku_code);
                        if ($sku === null) {
                            $stats['skipped']++;

                            continue;
                        }
                        $category = $this->category($offer);
                        $terms = $offer->terms === null ? null : json_decode($offer->terms, true);
                        // Format tujuan dan wilayah dari katalog Omnisaku sudah pasti. Sebagai pelengkap, harganya tetap diperiksa admin dahulu.
                        $inputRule = $terms !== null ? ['curated' => $category !== null && $source === CatalogSyncService::source(), ...OmnisakuOffer::attributes($terms)]
                            : ProductInputProfile::forOffer($offer->brand, $category?->type);
                        $product = Product::create([
                            'sku' => $sku, 'environment' => $mode, 'category_id' => $category?->id,
                            'name' => Str::limit($offer->product_name, 120, ''), 'brand' => Str::limit($offer->brand, 100, ''),
                            ...(array_key_exists('region', $inputRule) ? ['region' => $inputRule['region']] : []),
                            'needs_zone' => $inputRule['needs_zone'],
                            'input_profile' => $inputRule['input_profile'],
                            'zone_profile' => $inputRule['zone_profile'],
                            'zone_label' => $inputRule['zone_label'],
                            // Produk tanpa aturan input jelas masuk kurasi (nonaktif + terkunci).
                            'status' => $inputRule['curated'] ? 'active' : 'inactive',
                            'locked' => ! $inputRule['curated'],
                        ]);
                        $quote = H2hPricing::quote((string) $product->brand, (int) $offer->cost, $margin, $rules);
                        $product->price()->create(['tier' => 'public', 'min_margin' => $margin, ...$quote]);
                        $product->sellers()->create([
                            'supplier' => $source, 'buyer_sku_code' => $offer->buyer_sku_code, 'seller_name' => $offer->seller_name,
                            'cost' => (int) $offer->cost, 'priority' => 1, 'is_active' => true, 'is_blocked' => false, 'terms' => $terms,
                        ]);
                        $stats['created']++;
                        if ($inputRule['curated']) {
                            $stats['curated']++;
                        } else {
                            $stats['pending_curation']++;
                        }
                    }
                    // Setiap batch membawa auditnya sendiri. Bila proses berhenti di tengah, produk yang
                    // sudah dibuat tetap tercatat pelaksananya; batch yang auditnya gagal dibatalkan.
                    $done = array_map(fn ($after, $was) => $after - $was, $stats, $before);
                    $this->audit($actor, 'catalog.import_batch', ['source' => $source, 'margin' => $margin,
                        'offers' => [(int) $batch->first()->id, (int) $batch->last()->id], ...array_combine(array_keys($stats), $done)]);

                    return $stats;
                }, 3);
            }, 'o.id', 'id');

        DB::transaction(fn () => $this->audit($actor, 'catalog.imported_all', ['source' => $source, 'margin' => $margin, ...$stats]));

        return $stats;
    }

    private function audit(?User $actor, string $action, array $after): void
    {
        $actor ? AdminAudit::record($actor, $action, 'catalog', 0, [], $after)
            : AdminAudit::note(null, $action, 'catalog', 0, [...$after, 'via' => 'cli']);
    }

    private function sku(string $code): ?string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $code) ?? '');
        if ($base === '') {
            return null;
        }
        $base = substr($base, 0, 56);
        $sku = $base;
        for ($i = 2; isset($this->usedSkus[$sku]); $i++) {
            if ($i > 99) {
                return null;
            }
            $sku = $base.'-'.$i;
        }
        $this->usedSkus[$sku] = true;

        return $sku;
    }

    private function category(object $offer): ?Category
    {
        $type = OfferCategory::type($offer);
        if ($type === null) {
            return null;
        }
        $label = Str::squish($offer->category);
        $slug = Str::slug($label);
        $category = $this->categoryCache[$slug] ??= Category::firstOrCreate(
            ['slug' => $slug],
            ['name' => $label, 'type' => $type],
        );

        return $category->type === $type ? $category : null;
    }
}
