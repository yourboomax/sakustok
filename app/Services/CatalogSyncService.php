<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\SupplierDriver;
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

    public static function ready(): bool
    {
        return self::source() === 'mock' ? app()->runningUnitTests() : (filled(config('h2h.username')) && filled(DigiflazzDriver::readKey()));
    }

    public function run(?User $actor = null): array
    {
        $mode = TradingMode::guard();
        $source = self::source();
        if ($actor) {
            abort_unless($actor->isAdmin(), 403);
        }
        if (! self::ready()) {
            throw new H2hException('99', 'Lengkapi DIGIFLAZZ_USERNAME dan DIGIFLAZZ_CATALOG_KEY (atau DIGIFLAZZ_API_KEY) di server sebelum sinkronisasi.');
        }
        $lock = Cache::lock('catalog:sync', 600);
        if (! $lock->get()) {
            throw new H2hException('29', 'Sinkronisasi sedang berjalan. Tunggu hingga selesai.', 429);
        }
        try {
            // Batas daftar harga penuh berlaku bersama untuk scheduler, CLI, dan tombol admin.
            if ($source === 'digiflazz' && DB::table('catalog_syncs')->where('source', $source)
                ->where('created_at', '>', now()->subMinutes(5))->exists()) {
                throw new H2hException('29', 'Tunggu lima menit sejak permintaan Digiflazz terakhir.', 429);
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
                $driver = $source === config('h2h.driver') ? app(SupplierDriver::class) : app(DigiflazzDriver::class);
                $offers = $this->normalize($driver->pricelist());

                // Satu transaksi untuk seluruh katalog: harga dan ketersediaan berganti sekaligus, dan
                // pencabutan akses atau audit yang gagal membatalkan semuanya.
                return DB::transaction(function () use ($id, $mode, $source, $offers, $actor) {
                    if ($actor) {
                        AdminAudit::authorize($actor);
                    }
                    $this->storeOffers($id, $mode, $source, $offers);
                    $stats = $this->updateMappings($mode, $source, $offers);
                    DB::table('catalog_syncs')->where('id', $id)->update([...$stats, 'status' => 'success', 'updated_at' => now()]);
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

    private function updateMappings(string $mode, string $source, array $offers): array
    {
        $stats = ['received' => count($offers), 'mapped' => 0, 'repriced' => 0, 'unavailable' => 0];
        // Subquery whereIn, bukan whereHas: EXISTS berkorelasi dipindai ulang untuk setiap baris produk di SQLite
        // (O(n^2) pada ratusan ribu baris), sedangkan subquery materialized sekali di awal.
        Product::where('environment', $mode)
            ->whereIn('id', fn ($q) => $q->select('product_id')->from('supplier_products')->where('supplier', $source))
            ->with([
                'price' => fn ($query) => $query->lockForUpdate(),
                'sellers' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
            ])->lockForUpdate()->chunkById(150, function ($products) use (&$stats, $source, $offers) {
                foreach ($products as $product) {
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
                        if ($seller->isDirty()) {
                            $seller->save();
                        }
                    }
                    $available = $product->sellers->filter(fn ($s) => $s->supplier !== 'sandbox' && $s->is_active && ! $s->is_blocked && $s->cost > 0);
                    $best = $available
                        ->sortBy([['priority', 'asc'], ['cost', 'asc'], ['id', 'asc']])->first();
                    if (! $product->locked && $best && $product->price) {
                        $price = $best->cost + max(0, $product->price->min_margin);
                        if ($product->price->price !== $price) {
                            $product->price->update(['price' => $price]);
                            $stats['repriced']++;
                        }
                    }
                    // Hanya jeda oleh sinkronisasi yang boleh dipulihkan otomatis.
                    if (! $product->locked && $product->status === 'active' && (! $best || ! $product->price)) {
                        $product->update(['status' => 'inactive', 'resume_on_sync' => true]);
                    } elseif (! $product->locked && $product->status === 'inactive' && $product->resume_on_sync && $best && $product->price) {
                        $product->update(['status' => 'active', 'resume_on_sync' => false]);
                    }
                    $ceiling = $product->price ? $product->price->price - max(0, $product->price->min_margin) : 0;
                    if ($product->status !== 'active' || ! $available->contains(fn ($s) => $s->cost <= $ceiling)) {
                        $stats['unavailable']++;
                    }
                }
            });

        return $stats;
    }
}
