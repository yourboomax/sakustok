<?php

namespace Tests\Feature;

use App\Services\CatalogSyncService;
use App\Services\FraudMonitor;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Penjaga regresi performa untuk backlog A8: sinkronisasi katalog dan FraudMonitor
 * harus tetap menghasilkan data yang sama tanpa jumlah query yang tumbuh per baris.
 */
class PerformanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    /** @return array<int, array<string, mixed>> */
    private function offers(int $count): array
    {
        return array_map(fn ($i) => [
            'buyer_sku_code' => 'OFFER-'.$i, 'product_name' => 'Produk Pemasok '.$i, 'brand' => 'Game',
            'category' => 'Games', 'seller_name' => 'Seller baru', 'price' => 9000 + ($i % 3000),
            'buyer_product_status' => true, 'seller_product_status' => true,
            'unlimited_stock' => $i % 7 !== 0, 'stock' => $i % 7 === 0 ? 0 : 5,
        ], range(1, $count));
    }

    private function fakeDriver(array $offers): void
    {
        $this->app->instance(SupplierDriver::class, new class($offers) implements SupplierDriver
        {
            public function __construct(private array $offers) {}

            public function transact(array $request): array
            {
                return [];
            }

            public function pricelist(): array
            {
                return $this->offers;
            }

            public function balance(): ?int
            {
                return 0;
            }
        });
    }

    private function seedProducts(int $count): void
    {
        $now = now()->toDateTimeString();
        DB::table('supplier_products')->delete();
        DB::table('product_prices')->delete();
        DB::table('products')->delete();
        $category = DB::table('categories')->where('slug', 'game')->value('id');
        foreach (array_chunk(range(1, $count), 250) as $chunk) {
            $products = $prices = $sellers = [];
            foreach ($chunk as $i) {
                $products[] = ['id' => $i, 'category_id' => $category, 'sku' => 'SKU-'.$i, 'environment' => 'mock',
                    'name' => 'Produk '.$i, 'brand' => 'Game', 'status' => 'active', 'locked' => false,
                    'needs_zone' => false, 'created_at' => $now, 'updated_at' => $now];
                $prices[] = ['product_id' => $i, 'tier' => 'public', 'price' => 11000 + $i, 'min_margin' => 500,
                    'created_at' => $now, 'updated_at' => $now];
                $sellers[] = ['id' => $i, 'product_id' => $i, 'supplier' => 'mock', 'buyer_sku_code' => 'OFFER-'.$i,
                    'seller_name' => 'Seller lama', 'cost' => 10000 + $i, 'priority' => 100, 'is_active' => true,
                    'is_blocked' => false, 'created_at' => $now, 'updated_at' => $now];
                // Seller sandbox lebih murah, tetapi prioritasnya lebih rendah sehingga bukan dasar harga.
                $sellers[] = ['id' => $count + $i, 'product_id' => $i, 'supplier' => 'sandbox', 'buyer_sku_code' => 'SBX-'.$i,
                    'seller_name' => 'Sandbox', 'cost' => 1, 'priority' => 200, 'is_active' => true,
                    'is_blocked' => false, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('products')->insert($products);
            DB::table('product_prices')->insert($prices);
            DB::table('supplier_products')->insert($sellers);
        }
    }

    public function test_large_catalog_sync_maps_every_offer_without_correlated_exists_or_per_row_selects(): void
    {
        $count = 400;
        $this->seedProducts($count);
        $this->fakeDriver($this->offers($count));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = microtime(true);
        $stats = app(CatalogSyncService::class)->run();
        $seconds = microtime(true) - $start;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($count, $stats['received']);
        $this->assertSame($count, $stats['mapped']);
        // Seller sandbox tidak pernah menjadi dasar harga (PR #41), jadi produk yang satu-satunya
        // seller non-sandbox-nya nonaktif (stok 0, i kelipatan 7) tidak dihargai ulang dan terhitung unavailable.
        $this->assertSame($count - intdiv($count, 7), $stats['repriced']);
        $this->assertSame(intdiv($count, 7), $stats['unavailable']);
        foreach ([1, 150, 151, $count] as $id) {
            $this->assertSame(9000 + ($id % 3000), (int) DB::table('supplier_products')->where('id', $id)->value('cost'));
            $this->assertSame(9000 + ($id % 3000) + 500, (int) DB::table('product_prices')->where('product_id', $id)->where('tier', 'public')->value('price'), "id $id");
        }
        // Seller sandbox lebih murah, tetapi prioritasnya lebih rendah sehingga bukan dasar harga.
        $this->assertSame(1, (int) DB::table('supplier_products')->where('supplier', 'sandbox')->min('cost'));
        $this->assertSame($count, DB::table('supplier_products')->where('supplier', 'sandbox')->count());
        // Penawaran dengan stok 0 (i kelipatan 7) dinonaktifkan; sisanya aktif.
        $this->assertSame(intdiv($count, 7), DB::table('supplier_products')->where('supplier', 'mock')->where('is_active', false)->count());
        $this->assertSame($count - intdiv($count, 7), DB::table('supplier_products')->where('supplier', 'mock')->where('is_active', true)->count());

        $productsSelects = collect($queries)->filter(fn ($q) => preg_match('/^\s*select .*from ["`]?products["`]?/i', $q['query']));
        $this->assertNotEmpty($productsSelects);
        foreach ($productsSelects as $query) {
            $this->assertStringNotContainsStringIgnoringCase('exists', $query['query'],
                'Chunk produk tidak boleh memakai EXISTS berkorelasi: di SQLite itu membuat pemindaian O(n^2).');
        }
        // Query SELECT per produk (N+1) tidak boleh muncul; hanya 1 SELECT per chunk.
        $this->assertLessThanOrEqual((int) ceil($count / 150), $productsSelects->count());
        $this->assertLessThan(60, $seconds, 'Sinkronisasi 400 produk harus selesai jauh di bawah batas waktu tes.');
    }

    public function test_fraud_scan_query_count_stays_constant_as_signals_grow(): void
    {
        $now = now();
        // 100 akun baru selain member bawaan seeder.
        DB::table('users')->insert(array_map(fn ($i) => ['name' => 'U'.$i, 'email' => "u$i@example.test",
            'password' => 'x', 'role' => 'member', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now], range(1, 100)));
        $users = DB::table('users')->orderBy('id')->limit(100)->pluck('id')->all();
        // 100 akun memesan SKU dan tujuan yang sama → 1 sinyal destination per (sku, tujuan, zona).
        foreach (array_chunk(range(1, 3000), 500) as $chunk) {
            DB::table('transactions')->insert(array_map(fn ($i) => [
                'id' => $i, 'trx_id' => 'T-'.$i, 'user_id' => $users[$i % 100], 'ref_id' => 'R-'.$i, 'sku' => 'SHARED',
                'environment' => 'mock', 'max_cost' => 1000,
                'product_id' => DB::table('products')->value('id'), 'destination' => '0812345678',
                'price' => 1000, 'cost' => 900, 'status' => 'success', 'mode' => 'production',
                'created_at' => $now->copy()->subSeconds($i % 600), 'updated_at' => $now,
            ], $chunk));
            DB::table('balance_mutations')->insert(array_map(fn ($i) => [
                'user_id' => $users[$i % 100], 'type' => 'purchase', 'amount' => -1000, 'balance_after' => 0,
                'reference_type' => 'transaction', 'reference_id' => $i, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        DB::table('deposits')->insert(array_map(fn ($i) => ['user_id' => $users[0], 'merchant_ref' => 'D-'.$i, 'method' => 'QRIS',
            'environment' => 'mock', 'amount' => 10000, 'fee' => 0, 'status' => 'paid', 'needs_review' => true,
            'expired_at' => $now, 'created_at' => $now, 'updated_at' => $now], range(1, 100)));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = microtime(true);
        $found = app(FraudMonitor::class)->scan();
        $seconds = microtime(true) - $start;
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(301, $found);
        $this->assertSame(1, DB::table('fraud_alerts')->where('rule', 'destination')->count());
        $this->assertSame(100, DB::table('fraud_alerts')->where('rule', 'deposit')->count());
        $this->assertLessThanOrEqual(150, count($queries), 'Jumlah query pemindaian tidak boleh tumbuh per sinyal.');
        $this->assertLessThan(30, $seconds, 'Pemindaian harus selesai jauh di bawah batas waktu tes.');

        // Pemindaian ulang tidak boleh menduplikasi alert maupun menambah query per sinyal.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(301, app(FraudMonitor::class)->scan());
        $second = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(301, DB::table('fraud_alerts')->count());
        $this->assertLessThanOrEqual(150, count($second));
    }

    public function test_mixed_new_changed_and_reopened_alerts_stay_correct_in_one_upsert_batch(): void
    {
        $now = now();
        $alert = fn (int $id, string $scope, int $subject, string $state, ?int $reviewer = null, ?string $note = null) => [
            'id' => $id, 'fingerprint' => hash('sha256', 'login:'.$scope), 'rule' => 'login', 'level' => 'warning',
            'state' => $state, 'user_id' => null, 'ip' => $scope, 'subject_type' => 'security', 'subject_id' => $subject,
            'summary' => 'lama', 'evidence' => json_encode(['jumlah' => 5, 'menit' => 5]), 'reviewer_id' => $reviewer, 'note' => $note,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ];
        // Satu aturan 'login' dengan tiga kondisi sekaligus: berubah (subject beda), dibuka ulang dari dismissed, dan baru.
        DB::table('fraud_alerts')->insert([
            $alert(1, '192.0.2.10', 5, 'open'),
            $alert(2, '192.0.2.20', 1, 'dismissed', DB::table('users')->value('id'), 'sudah diperiksa'),
        ]);
        foreach (array_chunk(['192.0.2.10' => 10, '192.0.2.20' => 20, '192.0.2.30' => 30], 5, true) as $ips) {
            $events = [];
            foreach ($ips as $ip => $subject) {
                for ($i = 0; $i < 5; $i++) {
                    $events[] = ['event' => 'login.failed', 'ip' => $ip, 'created_at' => $now];
                }
            }
            DB::table('security_events')->insert($events);
        }

        $this->assertSame(3, app(FraudMonitor::class)->scan());
        // Satu aturan 'login': satu alert diperbarui, satu dibuka ulang, satu dibuat, semuanya dalam satu batch upsert.
        $this->assertCount(3, DB::table('fraud_alerts')->where('rule', 'login')->get());
        $fresh = DB::table('fraud_alerts')->where('ip', '192.0.2.30')->where('rule', 'login')->first();
        $this->assertSame(['open', null, null, '192.0.2.30'], [$fresh->state, $fresh->reviewer_id, $fresh->note, $fresh->ip]);
        $reopened = DB::table('fraud_alerts')->where('id', 2)->first();
        $this->assertSame(['open', null, null], [$reopened->state, $reopened->reviewer_id, $reopened->note]);
        $this->assertSame($now->toDateTimeString(), $reopened->created_at);
        $this->assertSame('open', DB::table('fraud_alerts')->where('id', 1)->value('state'));
    }
}
