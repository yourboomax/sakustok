<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CatalogSyncService;
use App\Services\FraudMonitor;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Sinkronisasi katalog, FraudMonitor, dan halaman operasional admin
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

    public function test_admin_pages_keep_query_counts_constant_at_one_hundred_thousand_transactions(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(now('UTC')->setDate(2026, 12, 15)->setTime(5, 0));
        $admin = User::factory()->create(['role' => 'admin']);
        $members = User::factory()->count(23)->create();
        $product = DB::table('products')->value('id');
        $this->get('/admin')->assertNotFound();
        $this->get('/admin/transaksi')->assertNotFound();
        $this->actingAs($admin);

        // Kompilasi Blade sebelum pengukuran sekaligus periksa hasil SUM tanpa transaksi.
        $empty = $this->get('/admin')->assertOk();
        foreach ([$empty, $this->get('/admin?period=month')->assertOk()] as $page) {
            $this->assertSame(0, $page->viewData('finance')['revenue']);
            $this->assertSame(0, $page->viewData('finance')['exposure']);
            $this->assertSame(0, $page->viewData('finance')['verifiedCost']);
        }
        $this->assertSame(0, $this->get('/admin/transaksi')->assertOk()->viewData('orders')->total());

        $counts = [];
        $inserted = 0;

        foreach ([1_000, 100_000] as $total) {
            $seedStart = hrtime(true);
            $this->insertOrders($inserted, $total, $members->modelKeys(), $product);
            $seedMs = intdiv(hrtime(true) - $seedStart, 1_000_000);
            fwrite(STDERR, sprintf("\nPembuatan %d transaksi tambahan | %d ms\n", $total - $inserted, $seedMs));
            $inserted = $total;
            $this->assertDatabaseCount('transactions', $total);
            $groups = intdiv($total, 10);

            [$dashboard, $counts[$total]['/admin']] = $this->measureAdminPage('/admin', $total);
            [$month, $counts[$total]['month']] = $this->measureAdminPage('/admin?period=month', $total);
            foreach ([3 => $dashboard, 4 => $month] as $factor => $period) {
                // Tanpa bukti, seluruh modal lama tetap terhitung dalam eksposur.
                $finance = $period->viewData('finance');
                $this->assertSame($factor * $groups * 12000, $finance['revenue']);
                $this->assertSame($factor * $groups * 10000, $finance['exposure']);
                $this->assertSame($factor * $groups, $finance['counts']['unknown']);
                $this->assertSame(0, $finance['verifiedCost']);
                $this->assertSame(0, $finance['verifiedProfit']);
            }
            $this->assertSame($groups, $dashboard->viewData('stale'));
            $this->assertSame(3 * $groups, (int) $dashboard->viewData('counts')['success']);
            $this->assertSame(2 * $groups, (int) $dashboard->viewData('counts')['pending']);
            $this->assertSame($groups, (int) $dashboard->viewData('counts')['failed']);
            $review = $dashboard->viewData('orders');
            $this->assertCount(10, $review);
            $this->assertSame('PERF-7', $review->first()->ref_id);

            [$page, $counts[$total]['/admin/transaksi']] = $this->measureAdminPage('/admin/transaksi', $total);
            $orders = $page->viewData('orders');
            $this->assertSame($total, $orders->total());
            $this->assertCount(20, $orders);
            $this->assertSame('PERF-'.$total, $orders->first()->ref_id);
        }

        $this->assertSame($counts[1_000], $counts[100_000], 'Jumlah kueri harus tetap saat volume naik 100 kali.');
        // Satu kueri tambahan menghitung sukses tanpa waktu selesai.
        $this->assertLessThanOrEqual(11, $counts[100_000]['/admin']);
        $this->assertLessThanOrEqual(11, $counts[100_000]['month']);
        $this->assertLessThanOrEqual(3, $counts[100_000]['/admin/transaksi']);

        $this->actingAs($members->first())->get('/admin')->assertForbidden();
        $this->get('/admin/transaksi')->assertForbidden();
        $history = $this->get('/riwayat')->assertOk()->viewData('orders');
        $this->assertCount(20, $history);
        $owned = DB::table('transactions')->where('user_id', $members->first()->id)->where('mode', 'production');
        $this->assertSame($owned->count(), $history->total());
        $this->assertSame([$members->first()->id], $history->pluck('user_id')->unique()->all());
        $this->assertSame(['production'], $history->pluck('mode')->unique()->all());
        $other = $this->get('/riwayat?q=PERF-100000')->assertOk()->assertDontSee('TEST-100000');
        $this->assertSame(0, $other->viewData('orders')->total());
        Http::assertNothingSent();
    }

    /** @return array{TestResponse, int} */
    private function measureAdminPage(string $url, int $total): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $start = hrtime(true);
            $response = $this->get($url);
            $ms = intdiv(hrtime(true) - $start, 1_000_000);
            $queries = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        fwrite(STDERR, sprintf("\n%s %s | %d transaksi | %d kueri | %d ms\n", DB::getDriverName(), $url, $total, $queries, $ms));
        $response->assertOk();
        $this->assertGreaterThan(0, $queries, "Kueri $url tidak terekam.");

        return [$response, $queries];
    }

    private function insertOrders(int $inserted, int $total, array $members, int $product): void
    {
        $now = now()->utc();
        $today = $now->toDateTimeString();
        $midnight = now('Asia/Jakarta')->startOfDay()->utc();
        $yesterday = $midnight->copy()->subSecond()->toDateTimeString();
        $startOfDay = $midnight->toDateTimeString();
        $lastMonth = now('Asia/Jakarta')->startOfMonth()->utc()->subSecond()->toDateTimeString();
        $cutoff = $now->copy()->subMinutes(15);
        $atCutoff = $cutoff->toDateTimeString();
        $stale = $cutoff->copy()->subSecond()->toDateTimeString();
        // Tiap sepuluh transaksi mencakup tiga sukses hari ini dan satu sukses kemarin yang masuk KPI bulan ini.
        while ($inserted < $total) {
            $rows = [];
            $end = min($inserted + 500, $total);
            while ($inserted < $end) {
                $id = ++$inserted;
                $case = $id % 10;
                $rows[] = [
                    'trx_id' => 'T-'.$id, 'ref_id' => 'PERF-'.$id,
                    'user_id' => $members[$id % count($members)], 'product_id' => $product,
                    'sku' => 'PERF', 'destination' => 'TEST-'.$id,
                    'price' => 12000, 'cost' => 10000, 'max_cost' => 11000,
                    'mode' => $case === 5 ? 'sandbox' : 'production',
                    'environment' => $case === 6 ? 'testing' : 'mock',
                    'status' => match ($case) {
                        7, 9 => 'pending', 8 => 'failed', default => 'success'
                    },
                    'finalized_at' => match ($case) {
                        1 => $startOfDay, 3 => $yesterday, 4 => $lastMonth,
                        7, 9 => null, default => $today,
                    },
                    'created_at' => match ($case) {
                        1 => $startOfDay, 3 => $yesterday, 4 => $lastMonth,
                        7 => $stale, 9 => $atCutoff, default => $today,
                    },
                    'updated_at' => $today,
                ];
            }
            DB::table('transactions')->insert($rows);
        }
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
