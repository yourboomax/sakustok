<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\OmnisakuOffer;
use App\Services\Suppliers\SharedCatalog;
use App\Services\Suppliers\SupplierClosed;
use App\Services\Suppliers\SupplierDriver;
use App\Services\Suppliers\SupplierRegistry;
use App\Support\SocialInput;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class CatalogSyncService
{
    /** Paksa pengolahan penuh sesekali, supaya perubahan admin pada produk tetap diterapkan walaupun katalognya sama. */
    private const FULL_HOURS = 6;

    /** Dipakai bersama penerapan margin, supaya dua proses tidak menulis harga yang sama. */
    public const LOCK = 'catalog:sync';

    private const LOCK_SECONDS = 600;

    /** Naikkan bila aturan penerjemahan penawaran berubah, supaya katalog yang sama diolah ulang. */
    private const REVISION = 6;

    public static function source(): string
    {
        if (SupplierRegistry::primary() === SupplierRegistry::OMNISAKU) {
            return SupplierRegistry::OMNISAKU;
        }
        $source = config('h2h.catalog_driver') ?: (app()->runningUnitTests() ? config('h2h.driver') : 'digiflazz');
        if (! in_array($source, ['mock', 'digiflazz'], true) || ($source === 'mock' && TradingMode::current() !== 'mock')) {
            throw new H2hException('99', 'Sumber katalog tidak sesuai dengan mode transaksi.');
        }

        return $source;
    }

    /** Sumber utama dan pemasok pelengkap yang dinyalakan. Setiap sumber disinkronkan sendiri-sendiri. */
    public static function sources(): array
    {
        if (self::source() === SupplierRegistry::OMNISAKU) {
            return [SupplierRegistry::OMNISAKU];
        }

        return [self::source(), ...array_values(array_filter(SupplierRegistry::TRACKED, SupplierRegistry::enabled(...)))];
    }

    public static function ready(?string $source = null): bool
    {
        $source ??= self::source();
        if (in_array($source, SupplierRegistry::TRACKED, true)) {
            return SupplierRegistry::enabled($source);
        }

        return $source === 'mock' ? app()->runningUnitTests() : (filled(config('h2h.username')) && filled(DigiflazzDriver::readKey()));
    }

    /** Cron hosting berjalan tiap 5 atau 6 menit, jadi jadwalnya dihitung dari sinkronisasi terakhir, bukan dari menit jam. */
    public static function due(string $source, int $minutes): bool
    {
        return ! DB::table('catalog_syncs')->where('source', $source)->where('created_at', '>', now()->subMinutes($minutes))->exists();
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
            throw new H2hException('99', $source === SupplierRegistry::OMNISAKU
                ? 'Pasang OMNISAKU_MODE dan OMNISAKU_KEYS di server sebelum sinkronisasi.'
                : 'Lengkapi DIGIFLAZZ_USERNAME dan DIGIFLAZZ_CATALOG_KEY (atau DIGIFLAZZ_API_KEY) di server sebelum sinkronisasi.');
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new H2hException('29', 'Sinkronisasi sedang berjalan. Tunggu hingga selesai.', 429);
        }
        try {
            $renewAt = now()->addSeconds(intdiv(self::LOCK_SECONDS, 2));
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
                $version = null;
                if ($driver instanceof OmnisakuDriver) {
                    DB::table('catalog_syncs')->where('id', $id)->update(['accepting' => $driver->accepting()]);
                    $version = $this->version($driver->version(), $mode);
                    if (! $actor && ($same = $this->unchanged($mode, $source, $version))) {
                        DB::table('catalog_syncs')->where('id', $id)->update([...$same, 'status' => 'success', 'updated_at' => now(), 'message' => 'Katalog tidak berubah.']);

                        return [...$same, 'created' => 0];
                    }
                }
                $shared = $source === 'digiflazz' && SharedCatalog::enabled() ? SharedCatalog::read() : null;
                $rows = $shared['rows'] ?? $driver->pricelist();
                $offers = $this->normalize($rows);
                if ($driver instanceof OmnisakuDriver && $shared === null) {
                    // Unduhan puluhan halaman bisa melewati masa kunci. Jangan timpa hasil proses berikutnya.
                    if (! $lock->isOwnedByCurrentProcess() || (now()->gte($renewAt) && ! $lock->refresh())) {
                        throw new H2hException('29', 'Kunci sinkronisasi berakhir saat mengunduh katalog. Harga terakhir dipertahankan.');
                    }
                    $version = $this->version($rows->getReturn(), $mode);
                }
                unset($rows);

                // Satu transaksi untuk seluruh katalog: harga dan ketersediaan berganti sekaligus, dan
                // pencabutan akses atau audit yang gagal membatalkan semuanya.
                $stats = DB::transaction(function () use ($id, $mode, $source, $offers, $actor, $shared, $version) {
                    if ($actor) {
                        AdminAudit::authorize($actor);
                    }
                    if ($shared !== null) {
                        SharedCatalog::record($shared['fetched_at_ms']);
                    }
                    // Dibaca sebelum katalog ditimpa, karena nama lama hanya ada di sana.
                    // Kode Omnisaku tidak pernah dipakai ulang untuk paket lain, jadi nama yang dirapikan bukan paket berbeda.
                    $changed = $source === SupplierRegistry::VIP ? $this->changedPackages($mode, $source, $offers) : [];
                    $renamed = $source === SupplierRegistry::OMNISAKU ? $this->renamed($mode, $source, $offers) : [];
                    $this->storeOffers($id, $mode, $source, $offers);
                    $stats = $this->updateMappings($mode, $source, $offers, $changed, $renamed);
                    DB::table('catalog_syncs')->where('id', $id)->update([...$stats, 'status' => 'success', 'version' => $version, 'updated_at' => now(),
                        'message' => $changed ? count($changed).' kode berganti paket di pemasok dan ditahan. Cocokkan isinya di halaman produk sebelum membuka blokir.' : null]);
                    if ($actor) {
                        AdminAudit::record($actor, 'catalog.synced', 'catalog_sync', $id, [], ['source' => $source, ...$stats]);
                    }

                    return $stats;
                }, 3);

                // Seluruh katalog berasal dari satu pemasok, jadi paket baru langsung mendapat SKU dan harga bawaan.
                return [...$stats, 'created' => $source === SupplierRegistry::OMNISAKU && self::source() === $source
                    ? app(ImportAllCatalogOffers::class)->import($actor, app(AdminOperations::class)->settings()['default_margin'], $source)['created'] : 0];
            } catch (Throwable $error) {
                $message = $error instanceof H2hException ? $error->getMessage() : 'Sinkronisasi gagal. Data katalog sebelumnya dipertahankan.';
                DB::transaction(function () use ($id, $actor, $source, $message, $error) {
                    DB::table('catalog_syncs')->where('id', $id)->update(['status' => 'failed', 'message' => $message, 'updated_at' => now(),
                        ...($error instanceof SupplierClosed ? ['accepting' => false] : [])]);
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

    /** Tarif dan margin ikut menentukan harga jual, jadi perubahannya juga membatalkan "katalog tidak berubah". */
    private function version(?string $catalog, string $mode): ?string
    {
        return $catalog === null ? null : hash('sha256', json_encode([self::REVISION, $catalog, H2hPricing::rules($mode),
            app(AdminOperations::class)->settings()['default_margin']], JSON_THROW_ON_ERROR));
    }

    /** @return array{received: int, mapped: int, repriced: int, unavailable: int}|null */
    private function unchanged(string $mode, string $source, ?string $version): ?array
    {
        $last = $version === null ? null : DB::table('catalog_syncs')->where('source', $source)->where('environment', $mode)
            ->where('status', 'success')->whereNotNull('version')->where(fn ($q) => $q->whereNull('message')->orWhere('message', '!=', 'Katalog tidak berubah.'))->latest('id')->first(['version', 'received', 'mapped', 'unavailable', 'created_at']);

        return $last && $last->version === $version && $last->created_at > now()->subHours(self::FULL_HOURS)->toDateTimeString()
            ? ['received' => (int) $last->received, 'mapped' => (int) $last->mapped, 'repriced' => 0, 'unavailable' => (int) $last->unavailable] : null;
    }

    private function normalize(iterable $rows): CatalogSnapshot
    {
        if (is_array($rows) && (! array_is_list($rows) || ! $rows)) {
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
        $offers = new CatalogSnapshot;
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
            foreach (['buyer_product_status', 'seller_product_status', 'unlimited_stock'] as $field) {
                if (! is_bool($row[$field] ?? null)) {
                    throw new H2hException('99', 'Status atau stok katalog tidak valid.');
                }
            }
            $cost = $row['price'] ?? null;
            $stock = $row['stock'] ?? null;
            if (! $this->wholeNumber($cost) || (int) $cost > (($row['terms']['type'] ?? null) === 'sosmed' ? H2hPricing::MAX_PRICE : 1000000000) || (! $row['unlimited_stock'] && ! $this->wholeNumber($stock))) {
                throw new H2hException('99', 'Harga atau stok katalog tidak valid. Perubahan dibatalkan.');
            }
            if (! $offers->append([...$record, 'cost' => (int) $cost,
                'available' => $cost > 0 && $row['buyer_product_status'] && $row['seller_product_status']
                    && ($row['unlimited_stock'] || (int) $stock > 0),
                'terms' => $row['terms'] ?? null,
            ])) {
                throw new H2hException('99', 'Ada kode pembeli ganda. Periksa pemetaan di akun Buyer.');
            }
        }
        if (! count($offers)) {
            throw new H2hException('99', 'Katalog kosong atau tidak valid. Harga terakhir dipertahankan.');
        }

        return $offers;
    }

    private function wholeNumber(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string) $value);
    }

    private function storeOffers(int $id, string $mode, string $source, CatalogSnapshot $offers): void
    {
        $now = now();
        foreach ($offers->batches(100) as $batch) {
            $records = array_map(fn ($offer) => [
                ...$offer, 'terms' => $offer['terms'] === null ? null : json_encode($offer['terms'], JSON_THROW_ON_ERROR), 'source' => $source, 'environment' => $mode, 'catalog_sync_id' => $id,
                'created_at' => $now, 'updated_at' => $now,
            ], $batch);
            DB::table('catalog_offers')->upsert($records, ['source', 'environment', 'buyer_sku_code'], [
                'product_name', 'brand', 'category', 'seller_name', 'cost', 'available', 'terms', 'catalog_sync_id', 'updated_at',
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
    private function changedPackages(string $mode, string $source, CatalogSnapshot $offers): array
    {
        $changed = [];
        $label = fn (string $brand, string $name) => trim(preg_replace('/\s+/u', ' ', $brand.' · '.$name));
        $known = DB::table('catalog_offers as o')->join('supplier_products as s', fn ($join) => $join
            ->on('s.supplier', '=', 'o.source')->on('s.buyer_sku_code', '=', 'o.buyer_sku_code'))
            ->where('o.source', $source)->where('o.environment', $mode)->get(['o.buyer_sku_code', 'o.brand', 'o.product_name']);
        foreach ($known as $old) {
            $offer = $offers->get($old->buyer_sku_code);
            $before = $label($old->brand, $old->product_name);
            $after = $offer ? $label($offer['brand'], $offer['product_name']) : $before;
            if (mb_strtolower($before) !== mb_strtolower($after)) {
                $changed[$old->buyer_sku_code] = compact('before', 'after');
            }
        }

        return $changed;
    }

    /**
     * Penulisan lama paket yang nama atau mereknya dirapikan, di pemasok maupun di penerjemah katalog.
     *
     * @return array<string, array{name: string, brand: string}>
     */
    private function renamed(string $mode, string $source, CatalogSnapshot $offers): array
    {
        $renamed = [];
        $known = DB::table('catalog_offers')->where('source', $source)->where('environment', $mode)->select('buyer_sku_code', 'product_name', 'brand');
        foreach ($known->addSelect('id')->lazyById(500) as $old) {
            $offer = $offers->get($old->buyer_sku_code);
            if ($offer && [$offer['product_name'], $offer['brand']] !== [$old->product_name, $old->brand]) {
                $renamed[$old->buyer_sku_code] = ['name' => $old->product_name, 'brand' => $old->brand];
            }
        }

        return $renamed;
    }

    private function updateMappings(string $mode, string $source, CatalogSnapshot $offers, array $changed, array $renamed): array
    {
        $stats = ['received' => count($offers), 'mapped' => 0, 'repriced' => 0, 'unavailable' => 0];
        $rules = H2hPricing::rules($mode);
        $closed = SupplierRegistry::closed($source);
        $airtime = $source === SupplierRegistry::OMNISAKU
            ? Category::where('slug', 'pulsa')->where('type', 'pulsa')->value('id') : null;
        $transfer = null;
        // Subquery whereIn, bukan whereHas: EXISTS berkorelasi dipindai ulang untuk setiap baris produk di SQLite
        // (O(n^2) pada ratusan ribu baris), sedangkan subquery materialized sekali di awal.
        Product::where('environment', $mode)
            ->whereIn('id', fn ($q) => $q->select('product_id')->from('supplier_products')->where('supplier', $source))
            ->with([
                'price' => fn ($query) => $query->lockForUpdate(),
                'sellers' => fn ($query) => $query->orderBy('id')->lockForUpdate(),
            ])->lockForUpdate()->chunkById(150, function ($products) use (&$stats, $source, $offers, $changed, $renamed, $rules, $closed, $airtime, &$transfer) {
                $changes = [];
                foreach ($products as $product) {
                    $old = [$product->price?->price, $product->price?->special_price, $product->status];
                    foreach ($product->sellers as $seller) {
                        if ($seller->supplier !== $source) {
                            continue;
                        }
                        $offer = $offers->get($seller->buyer_sku_code);
                        if ($offer) {
                            $stats['mapped']++;
                            $seller->seller_name = $offer['seller_name'];
                            if ($offer['cost'] > 0) {
                                $seller->cost = $offer['cost'];
                            }
                            if ($offer['terms'] !== null) {
                                $seller->terms = $offer['terms'];
                                // Isian yang berubah di pemasok harus diminta dengan format baru sejak pesanan berikutnya.
                                if (! $product->locked && $offer['terms']['input'] !== null
                                    && $product->perThousand() === ($offer['terms']['type'] === 'sosmed')) {
                                    $product->fill(OmnisakuOffer::attributes($offer['terms']));
                                    // Pemetaan lama menggabungkan pulsa transfer ke pulsa biasa. Gunakan kategori resmi,
                                    // bukan tebakan dari nominal, dan jangan timpa hasil kurasi atau SKU yang dikunci.
                                    if ($airtime !== null && $product->category_id == $airtime && $offer['category'] === 'Pulsa Transfer'
                                        && $offer['terms']['type'] === 'ppob' && Str::after($seller->buyer_sku_code, ':') === $product->sku) {
                                        $transfer ??= Category::firstOrCreate(['slug' => 'pulsa-transfer'], ['type' => 'pulsa', 'name' => 'Pulsa Transfer']);
                                        if ($transfer->type !== 'pulsa') {
                                            throw new H2hException('23', 'Periksa jenis kategori Pulsa Transfer.');
                                        }
                                        $product->category_id = $transfer->id;
                                        AdminAudit::note(null, 'product.transfer_classified', 'product', $product->id,
                                            ['category_id' => $transfer->id, 'previous_category_id' => $airtime]);
                                    }
                                }
                            }
                        }
                        if (! $product->locked && isset($renamed[$seller->buyer_sku_code]) && ! isset($offer['terms']['held'])) {
                            // Nama yang sudah ditulis ulang admin tidak lagi sama dengan nama lamanya, jadi dibiarkan.
                            foreach (['name' => ['product_name', $product->perThousand() ? 190 : 120], 'brand' => ['brand', 100]] as $field => [$key, $limit]) {
                                if (Str::limit($renamed[$seller->buyer_sku_code][$field], $limit, '') === $product->$field) {
                                    $product->$field = Str::limit($offer[$key], $limit, '');
                                }
                            }
                        }
                        $seller->is_active = ($offer['available'] ?? false) && SocialInput::compatible($product, $offer['terms']);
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
                    if ($product->isDirty()) {
                        $product->save();
                    }
                    $available = $product->sellers->filter(fn ($s) => $s->supplier !== 'sandbox' && ! in_array($s->supplier, $closed, true) && $s->is_active && ! $s->is_blocked && $s->cost > 0);
                    $best = CatalogRepricer::seller($product, $closed);
                    if (! $product->locked && $best && $product->price) {
                        $quote = H2hPricing::reprice($product->price, (string) $product->brand, $best->cost, $rules);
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
