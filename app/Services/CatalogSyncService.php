<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\SharedCatalog;
use App\Services\Suppliers\SupplierDriver;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class CatalogSyncService
{
    public static function source(): string
    {
        $source = config('h2h.catalog_driver') ?: (app()->runningUnitTests() ? config('h2h.driver') : 'digiflazz');
        if (! in_array($source, ['mock', 'digiflazz'], true) || ($source === 'mock' && TradingMode::current() !== 'mock')) {
            throw new H2hException('99', 'Sumber katalog tidak sesuai dengan mode transaksi.');
        }

        return $source;
    }

    /** Sumber utama dan pemasok pelengkap yang dinyalakan. Setiap sumber disinkronkan sendiri-sendiri. */
    public static function sources(): array
    {
        return [self::source(), ...array_values(array_filter(SupplierRegistry::TRACKED, SupplierRegistry::enabled(...)))];
    }

    public static function ready(?string $source = null): bool
    {
        if (in_array($source, SupplierRegistry::TRACKED, true)) {
            return SupplierRegistry::enabled($source);
        }

        return self::source() === 'mock' ? app()->runningUnitTests() : (filled(config('h2h.username')) && filled(DigiflazzDriver::readKey()));
    }

    public function run(?User $actor = null, ?string $source = null): array
    {
        $mode = TradingMode::guard();
        $source ??= self::source();
        if (! in_array($source, self::sources(), true)) {
            throw new H2hException('99', 'Sumber katalog ini belum diaktifkan di server.');
        }
        $tracked = in_array($source, SupplierRegistry::TRACKED, true);
        if ($actor) {
            abort_unless($actor->isAdmin(), 403);
        }
        if (! self::ready($source)) {
            throw new H2hException('99', 'Lengkapi DIGIFLAZZ_USERNAME dan DIGIFLAZZ_CATALOG_KEY (atau DIGIFLAZZ_API_KEY) di server sebelum sinkronisasi.');
        }
        $lock = Cache::lock('catalog:sync', 600);
        if (! $lock->get()) {
            throw new H2hException('29', 'Sinkronisasi sedang berjalan. Tunggu hingga selesai.', 429);
        }
        try {
            // Batas daftar harga penuh berlaku bersama untuk scheduler, CLI, dan tombol admin.
            if ((($source === 'digiflazz' && ! SharedCatalog::enabled()) || $source === SupplierRegistry::VIP) && DB::table('catalog_syncs')->where('source', $source)
                ->where('created_at', '>', now()->subMinutes(5))->exists()) {
                throw new H2hException('29', 'Tunggu lima menit sejak permintaan '.SupplierRegistry::LABELS[$source].' terakhir.', 429);
            }
            // Kewenangan, baris sinkronisasi dan auditnya satu transaksi. Tidak ada permintaan ke pemasok
            // tanpa jejak siapa yang memulainya.
            $id = DB::transaction(function () use ($actor, $source, $mode) {
                if ($actor) {
                    AdminAudit::authorize($actor);
                }
                $id = DB::table('catalog_syncs')->insertGetId([
                    'source' => $source, 'environment' => $mode, 'actor_id' => $actor?->id,
                    'status' => 'running', 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($actor) {
                    AdminAudit::record($actor, 'catalog.sync_started', 'catalog_sync', $id, [], ['source' => $source]);
                }

                return $id;
            }, 3);
            try {
                $driver = match (true) {
                    $tracked => SupplierRegistry::driver($source),
                    $source === config('h2h.driver') => app(SupplierDriver::class),
                    default => app(DigiflazzDriver::class),
                };
                $shared = $source === 'digiflazz' && SharedCatalog::enabled() ? SharedCatalog::read() : null;
                $offers = $this->normalize($shared['rows'] ?? $driver->pricelist());

                // Satu transaksi untuk seluruh katalog: harga dan ketersediaan berganti sekaligus, dan
                // pencabutan akses atau audit yang gagal membatalkan semuanya.
                return DB::transaction(function () use ($id, $mode, $source, $tracked, $offers, $actor, $shared) {
                    if ($actor) {
                        AdminAudit::authorize($actor);
                    }
                    if ($shared !== null) {
                        SharedCatalog::record($shared['fetched_at_ms']);
                    }
                    // Dibaca sebelum katalog ditimpa, karena nama lama hanya ada di sana.
                    $changed = $tracked ? $this->changedPackages($mode, $source, $offers) : [];
                    $this->storeOffers($id, $mode, $source, $offers);
                    $stats = $this->updateMappings($mode, $source, $offers, $changed);
                    DB::table('catalog_syncs')->where('id', $id)->update([...$stats, 'status' => 'success', 'updated_at' => now(),
                        'message' => $changed ? count($changed).' kode berganti paket di pemasok dan ditahan. Cocokkan isinya di halaman produk sebelum membuka blokir.' : null]);
                    if ($actor) {
                        AdminAudit::record($actor, 'catalog.synced', 'catalog_sync', $id, [], ['source' => $source, ...$stats]);
                    }

                    return $stats;
                }, 3);
            } catch (Throwable $error) {
                $message = $error instanceof H2hException ? $error->getMessage() : 'Sinkronisasi gagal. Data katalog sebelumnya dipertahankan.';
                DB::transaction(function () use ($id, $actor, $source, $message) {
                    DB::table('catalog_syncs')->where('id', $id)->update(['status' => 'failed', 'message' => $message, 'updated_at' => now()]);
                    if ($actor) {
                        AdminAudit::note($actor, 'catalog.failed', 'catalog_sync', $id, ['source' => $source, 'message' => $message]);
                    }
                }, 3);
                if (! $error instanceof H2hException) {
                    report($error);
                }
                throw new H2hException('99', $message, 503);
            }
        } finally {
            $lock->release();
        }
    }

    private function normalize(array $rows): array
    {
        if (! array_is_list($rows) || ! $rows) {
            $message = match ($rows['rc'] ?? $rows['error'] ?? null) {
                '41' => 'Signature ditolak. Pastikan key yang dipasang sesuai mode koneksi aktif di Digiflazz (Development atau Production).',
                '42' => 'Username Buyer belum sesuai dengan pengaturan koneksi.',
                '45' => 'IP server ditolak. Periksa whitelist IP pada mode kunci yang digunakan.',
                '83' => 'Batas permintaan daftar harga tercapai. Tunggu minimal lima menit.',
                'network' => 'Koneksi pemasok terputus. Harga terakhir dipertahankan.',
                default => 'Katalog kosong atau tidak valid. Harga terakhir dipertahankan.',
            };
            throw new H2hException('99', $message);
        }
        $offers = [];
        $codes = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new H2hException('99', 'Baris katalog tidak valid.');
            }
            $record = [];
            foreach (['buyer_sku_code', 'product_name', 'brand', 'category', 'seller_name'] as $field) {
                $value = $row[$field] ?? null;
                if (! is_string($value) || trim($value) === '' || mb_strlen($value) > ($field === 'buyer_sku_code' ? 128 : 255)) {
                    throw new H2hException('99', 'Data katalog tidak lengkap. Perubahan dibatalkan.');
                }
                $record[$field] = trim($value);
            }
            $code = $record['buyer_sku_code'];
            $identity = mb_strtolower($code);
            if (isset($codes[$identity])) {
                throw new H2hException('99', 'Ada kode pembeli ganda. Periksa pemetaan di akun Buyer.');
            }
            $codes[$identity] = true;
            foreach (['buyer_product_status', 'seller_product_status', 'unlimited_stock'] as $field) {
                if (! is_bool($row[$field] ?? null)) {
                    throw new H2hException('99', 'Status atau stok katalog tidak valid.');
                }
            }
            $cost = $row['price'] ?? null;
            $stock = $row['stock'] ?? null;
            if (! $this->wholeNumber($cost) || (int) $cost > 1000000000 || (! $row['unlimited_stock'] && ! $this->wholeNumber($stock))) {
                throw new H2hException('99', 'Harga atau stok katalog tidak valid. Perubahan dibatalkan.');
            }
            $offers[$code] = [...$record, 'cost' => (int) $cost,
                'available' => $cost > 0 && $row['buyer_product_status'] && $row['seller_product_status']
                    && ($row['unlimited_stock'] || (int) $stock > 0),
            ];
        }

        return $offers;
    }

    private function wholeNumber(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string) $value);
    }

    private function storeOffers(int $id, string $mode, string $source, array $offers): void
    {
        $now = now();
        foreach (array_chunk($offers, 100) as $batch) {
            $records = array_map(fn ($offer) => [
                ...$offer, 'source' => $source, 'environment' => $mode, 'catalog_sync_id' => $id,
                'created_at' => $now, 'updated_at' => $now,
            ], $batch);
            DB::table('catalog_offers')->upsert($records, ['source', 'environment', 'buyer_sku_code'], [
                'product_name', 'brand', 'category', 'seller_name', 'cost', 'available', 'catalog_sync_id', 'updated_at',
            ]);
        }
        DB::table('catalog_offers')->where('source', $source)->where('environment', $mode)
            ->where('catalog_sync_id', '!=', $id)->update(['available' => false, 'updated_at' => $now]);
    }

    /**
     * VIP pernah memakai ulang satu kode untuk paket lain. Tanpa pemeriksaan ini member membayar satu
     * paket dan menerima paket berbeda, sementara modal barunya terlihat wajar.
     *
     * @return array<string, array{before: string, after: string}> kode terpetakan yang isinya berganti
     */
    private function changedPackages(string $mode, string $source, array $offers): array
    {
        $changed = [];
        $label = fn (string $brand, string $name) => trim(preg_replace('/\s+/u', ' ', $brand.' · '.$name));
        $known = DB::table('catalog_offers as o')->join('supplier_products as s', fn ($join) => $join
            ->on('s.supplier', '=', 'o.source')->on('s.buyer_sku_code', '=', 'o.buyer_sku_code'))
            ->where('o.source', $source)->where('o.environment', $mode)->get(['o.buyer_sku_code', 'o.brand', 'o.product_name']);
        foreach ($known as $old) {
            $offer = $offers[$old->buyer_sku_code] ?? null;
            $before = $label($old->brand, $old->product_name);
            $after = $offer ? $label($offer['brand'], $offer['product_name']) : $before;
            if (mb_strtolower($before) !== mb_strtolower($after)) {
                $changed[$old->buyer_sku_code] = compact('before', 'after');
            }
        }

        return $changed;
    }

    private function updateMappings(string $mode, string $source, array $offers, array $changed): array
    {
        $stats = ['received' => count($offers), 'mapped' => 0, 'repriced' => 0, 'unavailable' => 0];
        $rules = H2hPricing::rules($mode);
        $closed = SupplierRegistry::closed($source);
        // Subquery whereIn, bukan whereHas: EXISTS berkorelasi dipindai ulang untuk setiap baris produk di SQLite
        // (O(n^2) pada ratusan ribu baris), sedangkan subquery materialized sekali di awal.
        Product::where('environment', $mode)
            ->whereIn('id', fn ($q) => $q->select('product_id')->from('supplier_products')->where('supplier', $source))
            ->with([
                'price' => fn ($query) => $query->lockForUpdate(),
                'sellers' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
            ])->lockForUpdate()->chunkById(150, function ($products) use (&$stats, $source, $offers, $changed, $rules, $closed) {
                $changes = [];
                foreach ($products as $product) {
                    $old = [$product->price?->price, $product->price?->special_price, $product->status];
                    foreach ($product->sellers as $seller) {
                        if ($seller->supplier !== $source) {
                            continue;
                        }
                        $offer = $offers[$seller->buyer_sku_code] ?? null;
                        if ($offer) {
                            $stats['mapped']++;
                            $seller->seller_name = $offer['seller_name'];
                            if ($offer['cost'] > 0) {
                                $seller->cost = $offer['cost'];
                            }
                        }
                        $seller->is_active = $offer['available'] ?? false;
                        if (isset($changed[$seller->buyer_sku_code])) {
                            $package = $changed[$seller->buyer_sku_code];
                            // Blokir admin tidak pernah dibuka sinkronisasi, jadi kode ini menunggu keputusan manusia.
                            $seller->is_blocked = true;
                            DB::table('audit_logs')->insert([
                                'action' => 'seller.package_changed', 'subject_type' => 'supplier_product', 'subject_id' => $seller->id,
                                'before' => json_encode(['package' => $package['before']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                                'after' => json_encode(['package' => $package['after'], 'source' => $source, 'product' => $product->id], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                                'created_at' => now(),
                            ]);
                        }
                        if ($seller->isDirty()) {
                            $seller->save();
                        }
                    }
                    $available = $product->sellers->filter(fn ($s) => $s->supplier !== 'sandbox' && ! in_array($s->supplier, $closed, true) && $s->is_active && ! $s->is_blocked && $s->cost > 0);
                    // Urutan yang sama dengan SupplierProduct::available(), termasuk VIP di belakang Digiflazz.
                    $best = $available->sortBy(fn ($s) => [SupplierRegistry::rank($s->supplier), (int) $s->priority, $s->cost, $s->id])->first();
                    if (! $product->locked && $best && $product->price) {
                        $quote = H2hPricing::quote((string) $product->brand, $best->cost, $product->price->min_margin, $rules);
                        if ($product->price->fill($quote)->isDirty()) {
                            $product->price->save();
                            $stats['repriced']++;
                        }
                    }
                    // Hanya jeda oleh sinkronisasi yang boleh dipulihkan otomatis.
                    if (! $product->locked && $product->status === 'active' && (! $best || ! $product->price)) {
                        $product->update(['status' => 'inactive', 'resume_on_sync' => true]);
                    } elseif (! $product->locked && $product->status === 'inactive' && $product->resume_on_sync && $best && $product->price) {
                        $product->update(['status' => 'active', 'resume_on_sync' => false]);
                    }
                    if ($old !== [$product->price?->price, $product->price?->special_price, $product->status]) {
                        $changes[] = [
                            'product_id' => $product->id, 'previous_price' => $old[0], 'price' => $product->price?->price,
                            'previous_special_price' => $old[1], 'special_price' => $product->price?->special_price,
                            'previous_status' => $old[2], 'status' => $product->status, 'created_at' => now(),
                        ];
                    }
                    $ceiling = $product->price ? H2hPricing::ceiling($product->price->price, $product->price->min_margin, $product->price->markup_bps) : 0;
                    if ($product->status !== 'active' || ! $available->contains(fn ($s) => $s->cost <= $ceiling)) {
                        $stats['unavailable']++;
                    }
                }
                foreach (array_chunk($changes, 100) as $batch) {
                    DB::table('catalog_changes')->insert($batch);
                }
            });

        return $stats;
    }
}
