<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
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

    public function import(?User $actor, int $margin): array
    {
        abort_if($actor && ! $actor->isAdmin(), 403);
        if ($margin < 0 || $margin > 1000000000) {
            throw new H2hException('23', 'Margin tidak valid.');
        }
        $mode = TradingMode::guard();
        $source = CatalogSyncService::source();
        $stats = ['created' => 0, 'curated' => 0, 'pending_curation' => 0, 'skipped' => 0];
        // SKU dimuat sekali. Kategori dibaca sekali per batch di dalam transaksi.
        $this->usedSkus = array_fill_keys(Product::withTrashed()->pluck('sku')->all(), true);

        $eligible = DB::table('catalog_offers as o')->where('o.source', $source)->where('o.environment', $mode)
            ->where('o.available', true)->where('o.cost', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('supplier_products as s')
                ->whereColumn('s.buyer_sku_code', 'o.buyer_sku_code')->whereColumn('s.supplier', 'o.source'));
        (clone $eligible)->select('o.id')->orderBy('o.id')
            ->chunkById(200, function ($batch) use ($eligible, $mode, $source, $margin, &$stats) {
                $used = $this->usedSkus;
                $stats = DB::transaction(function () use ($batch, $eligible, $mode, $source, $margin, $stats, $used) {
                    // Sinkronisasi dapat mengganti kategori dan modal sejak pemilihan batch.
                    $offers = (clone $eligible)->whereIn('o.id', $batch->pluck('id'))->orderBy('o.id')->lockForUpdate()->get();
                    $this->categoryCache = Category::orderBy('id')->sharedLock()->get()->keyBy('slug')->all();
                    $this->usedSkus = $used;
                    foreach ($offers as $offer) {
                        $sku = $this->sku($offer->buyer_sku_code);
                        if ($sku === null) {
                            $stats['skipped']++;

                            continue;
                        }
                        $category = $this->category($offer);
                        $inputRule = ProductInputProfile::forOffer($offer->brand, $category?->type);
                        $product = Product::create([
                            'sku' => $sku, 'environment' => $mode, 'category_id' => $category?->id,
                            'name' => Str::limit($offer->product_name, 120, ''), 'brand' => Str::limit($offer->brand, 100, ''),
                            'needs_zone' => $inputRule['needs_zone'],
                            'input_profile' => $inputRule['input_profile'],
                            'zone_profile' => $inputRule['zone_profile'],
                            'zone_label' => $inputRule['zone_label'],
                            // Produk tanpa aturan input jelas masuk kurasi (nonaktif + terkunci).
                            'status' => $inputRule['curated'] ? 'active' : 'inactive',
                            'locked' => ! $inputRule['curated'],
                        ]);
                        $product->price()->create(['tier' => 'public', 'price' => (int) $offer->cost + $margin, 'min_margin' => $margin]);
                        $product->sellers()->create([
                            'supplier' => $source, 'buyer_sku_code' => $offer->buyer_sku_code, 'seller_name' => $offer->seller_name,
                            'cost' => (int) $offer->cost, 'priority' => 1, 'is_active' => true, 'is_blocked' => false,
                        ]);
                        $stats['created']++;
                        if ($inputRule['curated']) {
                            $stats['curated']++;
                        } else {
                            $stats['pending_curation']++;
                        }
                    }

                    return $stats;
                }, 3);
            }, 'o.id', 'id');

        $after = ['source' => $source, 'margin' => $margin, ...$stats];
        if ($actor) {
            AdminAudit::record($actor, 'catalog.imported_all', 'catalog', 0, [], $after);
        } else {
            DB::table('audit_logs')->insert([
                'action' => 'catalog.imported_all', 'subject_type' => 'catalog', 'subject_id' => 0,
                'after' => json_encode([...$after, 'via' => 'cli'], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }

        return $stats;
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
