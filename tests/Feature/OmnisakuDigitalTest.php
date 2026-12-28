<?php

namespace Tests\Feature;

use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CatalogSyncService;
use App\Services\CredentialService;
use App\Services\FinancialReport;
use App\Services\H2hException;
use App\Services\ImportAllCatalogOffers;
use App\Services\ImportCatalogOffer;
use App\Services\ServiceReadiness;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Closure;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOmnisaku;
use Tests\TestCase;

/** Produk digital lewat kontrak H2H v1, saat Digiflazz masih menjadi sumber utama. */
class OmnisakuDigitalTest extends TestCase
{
    use FakesOmnisaku, RefreshDatabase;

    private const PASSWORD = 'Rahasia-Pembeli-9';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.catalog_driver' => 'digiflazz', 'h2h.shared_account' => false,
            'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key', 'h2h.callback_secret' => 'test-only',
        ]);
        $this->prepareKeys();
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => 'live']);
        $this->member = User::factory()->create();
        app(WalletService::class)->creditDeposit($this->member->id, 1, 20000);
    }

    private function item(array $change = []): array
    {
        return ['variant_id' => 1, 'sku' => 'UJIDIGITAL-1', 'product' => 'Produk uji', 'name' => 'Paket 1 bulan', 'type' => 'digital',
            'category' => 'digital', 'region' => null, 'input_version' => null, 'nickname_check' => false, 'fields' => [$this->field('target', 'Email pembeli', null)],
            'origin' => 'omnisaku', 'unit_cost_idr' => 10000, 'price_unit' => 'per_order', 'available' => true, 'stock' => 5, ...$change];
    }

    private function state(string $reference, string $status, array $change = []): array
    {
        return ['data' => ['reference' => $reference, 'ref_id' => 'OS-1', 'variant_id' => 1, 'sku' => 'UJIDIGITAL-1', 'target' => 'uji@example.test',
            'type' => 'digital', 'region' => null, 'target_zone' => null, 'quantity' => 1, 'delivered_quantity' => null, 'sn' => null,
            'total_cost_idr' => 10000, 'status' => $status, 'refunded' => false, 'refunded_amount_idr' => 0, ...$change]];
    }

    /** Produk yang sudah diperiksa admin: modal 10.000, harga jual 15.000. */
    private function product(): Product
    {
        DB::table('catalog_syncs')->insert(['source' => 'omnisaku', 'environment' => 'live', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::create(['sku' => 'UJIDIGITAL-1', 'name' => 'Paket 1 bulan', 'brand' => 'Produk uji', 'environment' => 'live',
            'status' => 'active', 'needs_zone' => false, 'input_profile' => 'buyer']);
        $product->price()->create(['tier' => 'public', 'price' => 15000, 'min_margin' => 500]);
        $product->sellers()->create(['supplier' => 'omnisaku', 'buyer_sku_code' => '1:UJIDIGITAL-1', 'cost' => 10000, 'priority' => 1,
            'terms' => ['type' => 'digital', 'region' => null, 'input_version' => null, 'nickname' => false, 'input' => null]]);

        return $product;
    }

    private function order(): Transaction
    {
        $this->product();

        return app(TransactionService::class)->create($this->member, ['ref_id' => 'INV-1', 'sku' => 'UJIDIGITAL-1', 'destination' => 'uji@example.test']);
    }

    private function process(Transaction $order, int $times = 1): Transaction
    {
        for ($i = 0; $i < $times; $i++) {
            app(TransactionProcessor::class)->process($order->id);
        }

        return $order->refresh();
    }

    private function assertMoney(string $status, int $refunds): void
    {
        $this->assertSame([$status, 1, $refunds, $refunds ? 20000 : 5000], [
            Transaction::sole()->status, BalanceMutation::where('type', 'purchase')->count(),
            BalanceMutation::where('type', 'refund')->count(), app(WalletService::class)->amount($this->member->id),
        ]);
    }

    public function test_catalog_uses_the_exact_omnisaku_cost_and_waits_for_an_admin_price(): void
    {
        $this->partner(fn () => $this->catalog([$this->item(), $this->item(['variant_id' => 2, 'sku' => 'CANVA-PRO-2', 'available' => false, 'stock' => 0])]));
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertSuccessful();
        $this->assertSame([10000, 10000], DB::table('catalog_offers')->where('source', 'omnisaku')->pluck('cost')->map(fn ($cost) => (int) $cost)->all());
        $stats = app(ImportAllCatalogOffers::class)->import(null, 2500, 'omnisaku');
        $this->assertSame(['created' => 1, 'curated' => 0, 'pending_curation' => 1, 'skipped' => 0], $stats);
        $product = Product::with(['price', 'category', 'sellers'])->sole();
        $this->assertSame(['UJIDIGITAL-1', 'inactive', true, 'digital', 'buyer', false],
            [$product->sku, $product->status, $product->locked, $product->category->type, $product->input_profile, $product->needs_zone]);
        $this->assertSame([10000, 12500], [$product->sellers->sole()->cost, $product->price->price]);
        $this->assertSame([['type' => 'digital', 'page' => 1, 'per_page' => 500]], array_column($this->calls, 'body'));
    }

    public static function foreignItems(): array
    {
        return [
            'bukan milik Omnisaku' => [['origin' => 'sakustok']], 'bukan digital' => [['type' => 'game']],
            'modal nol' => [['unit_cost_idr' => 0]], 'modal pecahan' => [['unit_cost_idr' => 10000.5]],
            'harga per seribu' => [['price_unit' => 'per_1000']], 'kode asing' => [['sku' => 'uji digital']],
        ];
    }

    #[DataProvider('foreignItems')]
    public function test_one_invalid_item_rejects_the_whole_catalog(array $change): void
    {
        $product = $this->product();
        $this->partner(fn () => $this->catalog([$this->item(['unit_cost_idr' => 9000]), $this->item(['variant_id' => 2, ...$change])]));
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertFailed();
        $this->assertSame(10000, $product->sellers()->sole()->cost);
        $this->assertSame(0, DB::table('catalog_offers')->count());
    }

    public function test_an_order_is_sent_once_at_cost_and_account_data_never_reaches_storage_or_public_output(): void
    {
        $status = 'processing';
        $this->partner(function (string $endpoint, array $body) use (&$status) {
            return $endpoint === 'orders' ? [201, $this->state($body['reference'], 'pending')]
                : [200, $this->state($body['reference'], $status, $status !== 'success' ? [] : [
                    'accounts' => [['username' => 'uji@example.test', 'password' => self::PASSWORD, 'code' => null, 'notes' => 'Jangan ganti sandi']]])];
        });
        app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], 'https://1.1.1.1/hook');
        $order = $this->order();
        $this->process($order, 3);
        $reference = $order->attempts()->sole()->supplier_ref_id;
        $this->assertSame(['reference' => $reference, 'max_price' => 10000, 'variant_id' => 1, 'sku' => 'UJIDIGITAL-1', 'region' => null,
            'input_version' => null, 'target' => 'uji@example.test'],
            $this->calls[0]['body']);
        $this->assertMoney('pending', 0);
        // Status yang sama tidak menambah jurnal bukti.
        $this->assertSame(2, DB::table('supplier_evidence')->count());
        $status = 'success';
        $this->process($order, 2);
        $this->assertMoney('success', 0);
        $this->assertSame(1, $this->endpoints()['orders']);
        $this->assertSame([10000, false, null], [$order->refresh()->cost, $order->needs_review, $order->memberSn()]);
        $report = (new FinancialReport(['period' => 'week']))->summary();
        $this->assertSame([1, 10000, 5000], [$report['counts']['verified'], $report['verifiedCost'], $report['verifiedProfit']]);

        $this->actingAs($this->member)->get('/riwayat/'.$order->id)->assertOk()->assertSee('Buka data produk')->assertDontSee(self::PASSWORD);
        $this->get('/riwayat/unduh')->assertOk();
        $page = $this->post('/riwayat/'.$order->id.'/data-produk')->assertOk()->assertSee(self::PASSWORD)->assertSee('Jangan ganti sandi');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.delivery_opened', 'actor_id' => $this->member->id, 'subject_id' => $order->id]);

        // Isi seluruh tabel diperiksa, termasuk webhook dan bukti yang terenkripsi.
        $stored = '';
        foreach (DB::getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            $stored .= json_encode(DB::table($table)->get());
        }
        foreach (['webhook_deliveries', 'supplier_evidence'] as $table) {
            foreach (DB::table($table)->pluck('payload') as $payload) {
                $stored .= decrypt($payload, false);
            }
        }
        $this->assertStringContainsString($reference, $stored);
        $this->assertStringNotContainsString(self::PASSWORD, $stored);
    }

    public function test_only_the_owner_can_open_the_data(): void
    {
        $this->partner(fn ($endpoint, $body) => [200, $this->state($body['reference'], 'success', ['accounts' => []])]);
        $order = $this->process($this->order());
        $this->assertSame('success', $order->status);
        $before = count($this->calls);
        $this->actingAs(User::factory()->create())->post('/riwayat/'.$order->id.'/data-produk')->assertNotFound();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/riwayat/'.$order->id.'/data-produk')->assertNotFound();
        $this->actingAs(User::factory()->create(['status' => 'frozen']))->post('/riwayat/'.$order->id.'/data-produk')->assertForbidden();
        $this->assertCount($before, $this->calls);
        // Tanpa accounts berarti produk dikirim ke tujuan, misalnya undangan email.
        $this->actingAs($this->member)->post('/riwayat/'.$order->id.'/data-produk')->assertOk()->assertSee('undangan email');
    }

    public static function rejections(): array
    {
        $rows = ['400 invalid_request' => [400, 'invalid_request'], '401 invalid_signature' => [401, 'invalid_signature'], '403 ip_not_allowed' => [403, 'ip_not_allowed']];
        foreach (['out_of_stock', 'price_changed', 'invalid_request', 'sku_mismatch', 'not_available', 'region_mismatch', 'input_changed',
            'invalid_target', 'invalid_quantity'] as $code) {
            $rows['422 '.$code] = [422, $code];
        }
        foreach (['h2h_disabled', 'disabled', 'unavailable'] as $code) {
            $rows['503 '.$code] = [503, $code];
        }

        return $rows;
    }

    #[DataProvider('rejections')]
    public function test_a_rejection_before_the_order_exists_refunds_once(int $http, string $code): void
    {
        $this->partner(fn () => [$http, ['code' => $code, 'message' => 'Rincian internal Omnisaku.']]);
        $order = $this->order();
        $this->process($order, 3);
        $this->assertSame(['orders' => 1], $this->endpoints());
        $this->assertMoney('failed', 1);
        $this->assertStringNotContainsString('Omnisaku', json_encode($order->refresh()->memberData()));
    }

    public static function uncertain(): array
    {
        return [
            'koneksi putus' => [null], 'referensi bentrok' => [[409, ['code' => 'reference_conflict']]], 'galat server' => [[500, ['code' => 'server_error']]],
            'kode tidak dikenal' => [[422, ['code' => 'something_new']]], 'nonce bentrok' => [[401, ['code' => 'nonce_used']]],
            'penolakan tanpa kode' => [[503, []]], 'batas permintaan' => [[429, ['code' => 'rate_limited']]],
        ];
    }

    #[DataProvider('uncertain')]
    public function test_uncertain_replies_keep_the_order_pending_and_are_resolved_by_reference(?array $reply): void
    {
        $known = false;
        $this->partner(function (string $endpoint, array $body) use ($reply, &$known) {
            return $endpoint === 'orders' ? $reply : ($known ? [200, $this->state($body['reference'], 'success')] : [503, ['code' => 'disabled']]);
        });
        $order = $this->order();
        $this->process($order, 3);
        $this->travel(16)->minutes();
        app(TransactionProcessor::class)->poll();
        $this->process($order);
        $this->assertMoney('pending', 0);
        $this->assertTrue($order->refresh()->needs_review);
        $known = true;
        $this->process($order);
        $this->assertMoney('success', 0);
        $this->assertFalse($order->refresh()->needs_review);
        $this->assertSame(1, $this->endpoints()['orders']);
    }

    public function test_an_unrecorded_reference_is_resent_identically_and_bought_once(): void
    {
        $stored = [];
        $lost = true;
        $this->partner(function (string $endpoint, array $body) use (&$stored, &$lost) {
            if ($endpoint === 'orders') {
                if ($lost) {
                    return null;
                }
                $stored[$body['reference']] = true;

                return [201, $this->state($body['reference'], 'pending')];
            }

            return isset($stored[$body['reference']]) ? [200, $this->state($body['reference'], 'success')] : [404, ['code' => 'not_found']];
        });
        $order = $this->order();
        $this->process($order, 2);
        $this->assertMoney('pending', 0);
        $lost = false;
        $this->process($order, 2);
        $this->assertMoney('success', 0);
        $orders = array_values(array_filter($this->calls, fn ($call) => $call['endpoint'] === 'orders'));
        $this->assertCount(3, $orders);
        $this->assertCount(1, array_unique(array_map(fn ($call) => json_encode($call['body']), $orders)));
        $this->assertCount(1, $stored);
        $this->assertSame(1, $order->attempts()->count());
    }

    public function test_a_rejection_of_a_resend_is_not_proof_that_the_first_request_failed(): void
    {
        $first = true;
        $this->partner(function (string $endpoint) use (&$first) {
            if ($endpoint !== 'orders') {
                return [404, ['code' => 'not_found']];
            }
            if ($first) {
                $first = false;

                return null;
            }

            return [422, ['code' => 'out_of_stock']];
        });
        $order = $this->order();
        $this->process($order, 3);
        $this->travel(16)->minutes();
        app(TransactionProcessor::class)->poll();
        $sent = $this->endpoints()['orders'];
        $this->process($order, 2);
        $this->assertSame($sent, $this->endpoints()['orders']);
        $this->assertMoney('pending', 0);
        $this->assertTrue($order->refresh()->needs_review);
    }

    public function test_a_resend_holds_the_same_exclusive_permit_as_the_first_request(): void
    {
        $order = null;
        $lost = true;
        $this->partner(function (string $endpoint, array $body) use (&$order, &$lost) {
            if ($endpoint === 'status') {
                return [404, ['code' => 'not_found']];
            }
            if ($lost) {
                return null;
            }
            // Selama kiriman ulang berjalan, worker lain dan pemulihan tidak boleh mengirim atau menyelesaikan pesanan.
            $this->assertNotNull($order->refresh()->send_token);
            $before = count($this->calls);
            $this->process($order);
            $this->assertCount($before, $this->calls);

            return [201, $this->state($body['reference'], 'processing')];
        });
        $order = $this->order();
        $this->process($order);
        $lost = false;
        $this->process($order);
        $this->assertNull($order->refresh()->send_token);
        $this->assertSame(['orders' => 2, 'status' => 1], $this->endpoints());

        // Referensi yang pernah diakui tidak dibeli lagi walaupun Omnisaku kemudian menyatakan tidak menemukannya.
        $this->process($order, 3);
        $this->assertSame(['orders' => 2, 'status' => 4], $this->endpoints());
        $this->assertMoney('pending', 0);
    }

    public static function unsafeResends(): array
    {
        return [
            'potongan saldo tidak cocok' => [fn (Transaction $order) => $order->update(['price' => 14000])],
            'isi permintaan berubah' => [fn (Transaction $order) => $order->update(['destination' => 'lain@example.test'])],
            'konflik tercatat' => [fn (Transaction $order) => $order->update(['conflict_at' => now()])],
            'akun Digiflazz berganti' => [fn () => config(['h2h.username' => 'buyer-b'])],
            'jendela kirim lewat' => [fn (Transaction $order) => $order->forceFill(['created_at' => now()->subMinutes(16)])->save()],
        ];
    }

    #[DataProvider('unsafeResends')]
    public function test_a_resend_is_refused_when_local_evidence_no_longer_allows_it(Closure $change): void
    {
        $this->partner(fn (string $endpoint) => $endpoint === 'orders' ? null : [404, ['code' => 'not_found']]);
        $order = $this->process($this->order());
        $change($order);
        $this->process($order, 3);
        $this->assertSame(1, $this->endpoints()['orders']);
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
    }

    public function test_a_resend_stops_when_its_permit_is_withdrawn_before_the_request_leaves(): void
    {
        $this->partner(fn (string $endpoint) => $endpoint === 'orders' ? null : [404, ['code' => 'not_found']]);
        $order = $this->process($this->order());
        // Izin berpindah sesudah klaim tersimpan, misalnya karena operator menghentikan worker ini.
        $moved = false;
        Event::listen(TransactionCommitted::class, function () use ($order, &$moved) {
            $row = DB::table('transactions')->where('id', $order->id);
            if (! $moved && (clone $row)->value('send_token') !== null) {
                $moved = true;
                $row->update(['send_token' => 'izin-lain']);
            }
        });
        $this->process($order);
        $this->assertTrue($moved);
        $this->assertSame(1, $this->endpoints()['orders']);
        $this->assertSame('izin-lain', $order->refresh()->send_token);
        $this->assertMoney('pending', 0);
    }

    public function test_real_orders_can_only_be_sent_by_the_transaction_engine(): void
    {
        $this->expectException(H2hException::class);
        try {
            app(OmnisakuDriver::class)->transact(['ref_id' => 'X', 'buyer_sku_code' => '1:UJIDIGITAL-1', 'destination' => 'uji@example.test',
                'max_price' => 10000, 'terms' => ['type' => 'digital', 'region' => null, 'input_version' => null], 'account' => SupplierRegistry::account('omnisaku')]);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_failed_order_is_refunded_only_after_omnisaku_returned_the_full_cost(): void
    {
        $change = ['refunded' => false, 'refunded_amount_idr' => 10000];
        $this->partner(function (string $endpoint, array $body) use (&$change) {
            return $endpoint === 'orders' ? [201, $this->state($body['reference'], 'pending')] : [200, $this->state($body['reference'], 'failed', $change)];
        });
        $order = $this->order();
        $this->process($order, 2);
        $this->assertMoney('pending', 0);
        // Pesanan nyata selalu dipotong, jadi "gagal tanpa pengembalian" berarti modalnya masih di Omnisaku.
        foreach ([[false, 0], [true, 4000], [true, 10001], [true, '10000'], [null, null]] as [$refunded, $amount]) {
            $change = ['refunded' => $refunded, 'refunded_amount_idr' => $amount];
            $this->process($order, 2);
            $this->assertMoney('pending', 0);
        }
        $change = ['refunded' => true, 'refunded_amount_idr' => 10000];
        $this->process($order, 3);
        $this->assertMoney('failed', 1);
        $this->assertSame(1, $this->endpoints()['orders']);
    }

    public function test_a_reply_for_another_item_or_environment_is_ignored(): void
    {
        $change = [];
        $this->partner(function (string $endpoint, array $body) use (&$change) {
            return $endpoint === 'orders' ? [201, $this->state($body['reference'], 'pending')] : [200, $this->state($body['reference'], 'success', $change)];
        });
        $order = $this->process($this->order());
        foreach ([['reference' => 'OTHER'], ['variant_id' => 2], ['sku' => 'LAIN-1'], ['target' => 'lain@example.test'], ['total_cost_idr' => '10000'],
            ['type' => 'game'], ['region' => 'my'], ['target_zone' => '1'], ['quantity' => 2], ['sn' => 5]] as $change) {
            $this->process($order);
            $this->assertMoney('pending', 0);
        }
        [$change, $this->environment] = [[], 'sandbox'];
        $this->process($order);
        $this->assertMoney('pending', 0);
        $this->environment = 'live';
        $this->process($order);
        $this->assertMoney('success', 0);
    }

    public function test_a_slow_manual_delivery_is_flagged_after_fifteen_minutes_without_looking_like_an_outage(): void
    {
        $status = 'processing';
        $this->partner(function (string $endpoint, array $body) use (&$status) {
            return [$endpoint === 'orders' ? 201 : 200, $this->state($body['reference'], $status)];
        });
        $order = $this->process($this->order());
        $counts = fn () => [SupplierRegistry::overdue(Transaction::query())->count(), SupplierRegistry::awaiting(Transaction::query())->count()];
        $checks = function () {
            $states = array_column(app(ServiceReadiness::class)->report()['Pembelian']['checks'], 'state', 'name');

            return [$states['Tinjauan pesanan'], $states['Status pesanan']];
        };
        $this->assertSame([0, 0], $counts());
        $this->travel(16)->minutes();
        app(TransactionProcessor::class)->poll();
        $this->assertTrue($order->refresh()->needs_review);
        $this->assertSame([1, 1], $counts());
        $this->assertSame(['Siap', 'Siap'], $checks());
        $this->actingAs($this->member)->get('/riwayat/'.$order->id)->assertOk()->assertSee('Produk ini disiapkan manual')->assertDontSee('sedang diperiksa admin');
        $admin = User::factory()->create(['role' => 'admin', 'two_factor_confirmed_at' => now()]);
        $this->actingAs($admin)->get('/admin/monitoring')->assertOk()->assertSee('1 di antaranya menunggu dikirim Omnisaku');

        // Konflik tetap terbaca sebagai gangguan, bukan sebagai kiriman yang lambat.
        $order->update(['conflict_at' => now()]);
        $this->assertSame([1, 0], $counts());
        $this->assertSame(['Terhambat', 'Terhambat'], $checks());
        $order->update(['conflict_at' => null]);

        // Kiriman yang akhirnya selesai membersihkan tandanya sendiri tanpa pembelian kedua.
        $this->travel(5)->hours();
        $status = 'success';
        $this->process($order, 2);
        $this->assertMoney('success', 0);
        $this->assertFalse($order->refresh()->needs_review);
        $this->assertSame(1, $this->endpoints()['orders']);
    }

    public function test_the_path_stays_closed_unless_the_mode_and_private_key_file_match(): void
    {
        $this->assertTrue(OmnisakuDriver::enabled());
        $this->key(environment: 'sandbox');
        foreach ([['mode' => 'off'], ['mode' => 'sandbox'], ['mode' => null], ['directory' => null], ['directory' => 'relatif'], ['directory' => '/tidak/ada']] as $change) {
            config(['partners.omnisaku' => ['mode' => 'live', 'directory' => $this->directory, ...$change]]);
            $this->assertFalse(OmnisakuDriver::enabled(), json_encode($change));
            $this->assertNotContains('omnisaku', CatalogSyncService::sources());
        }
        config(['partners.omnisaku' => ['mode' => 'live', 'directory' => $this->directory]]);
        foreach ([['partner' => 'lain'], ['environment' => 'sandbox'], ['secret' => 'pendek'], ['secret' => str_repeat('a', 128)], ['secret' => null]] as $change) {
            $this->key($change);
            $this->assertFalse(OmnisakuDriver::enabled(), json_encode($change));
        }
        foreach ([0644, 0640, 0400] as $mode) {
            $this->key();
            chmod($this->directory.'/sakustok-live.json', $mode);
            $this->assertFalse(OmnisakuDriver::enabled(), decoct($mode));
            chmod($this->directory.'/sakustok-live.json', 0600);
        }
        $this->key();
        chmod($this->directory, 0755);
        $this->assertFalse(OmnisakuDriver::enabled());
        chmod($this->directory, 0700);
        $this->assertTrue(OmnisakuDriver::enabled());
        rename($this->directory.'/sakustok-live.json', $this->directory.'/asli.json');
        symlink($this->directory.'/asli.json', $this->directory.'/sakustok-live.json');
        $this->assertFalse(OmnisakuDriver::enabled());
        Http::assertNothingSent();
    }

    public function test_a_replaced_key_is_used_on_the_next_request_and_a_closed_partner_stops_new_orders(): void
    {
        $product = $this->product();
        $code = null;
        $this->partner(function () use (&$code) {
            return $code ? [503, ['code' => $code]] : $this->catalog([$this->item()]);
        });
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertSuccessful();
        $this->secret = strrev($this->secret);
        $this->key();
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertSuccessful();
        $this->assertNotContains('omnisaku', SupplierRegistry::closed());
        $code = 'disabled';
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->expectsOutputToContain('belum mengaktifkan')->assertFailed();
        $this->assertContains('omnisaku', SupplierRegistry::closed());
        $this->assertTrue($product->sellers()->sole()->is_active);
        try {
            app(TransactionService::class)->create($this->member, ['ref_id' => 'INV-2', 'sku' => 'UJIDIGITAL-1', 'destination' => 'uji@example.test']);
            $this->fail('Saldo member tidak boleh dipotong saat jalur ditutup.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $this->assertSame(20000, app(WalletService::class)->amount($this->member->id));
    }

    public function test_a_catalog_that_changes_between_pages_is_not_stored(): void
    {
        $product = $this->product();
        $this->partner(fn ($endpoint, $body) => [200, ['data' => [$this->item(['variant_id' => $body['page'] + 1, 'sku' => 'PAKET-'.$body['page']])],
            'meta' => ['page' => $body['page'], 'last_page' => 2, 'total' => 3]]]);
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertFailed();
        // Dua halaman yang tidak lengkap diulang tiga kali, lalu harga terakhir dipertahankan.
        $this->assertSame(6, $this->endpoints()['catalog']);
        $this->assertTrue($product->sellers()->sole()->is_active);
        $this->assertSame(0, DB::table('catalog_offers')->count());
    }

    public function test_one_digital_sku_holds_exactly_one_omnisaku_package(): void
    {
        $this->product();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->partner(fn () => $this->catalog([$this->item(), $this->item(['variant_id' => 3, 'sku' => 'UJIDIGITAL-3', 'name' => 'Paket 3 bulan'])]));
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertSuccessful();
        $offer = DB::table('catalog_offers')->where('buyer_sku_code', '3:UJIDIGITAL-3')->first();
        try {
            app(ImportCatalogOffer::class)->import($admin, $offer->id, ['target' => 'existing', 'version' => $offer->catalog_sync_id,
                'existing_sku' => 'UJIDIGITAL-1', 'equivalent' => true]);
            $this->fail('Paket berbeda tidak boleh berbagi SKU.');
        } catch (H2hException $error) {
            $this->assertSame('21', $error->reason);
        }
        $this->assertSame(1, Product::sole()->sellers()->count());
    }

    /** Paket Development sesuai kontrak rilis: referensi disimpan dan isi berbeda bentrok. */
    private function sandbox(): void
    {
        $this->environment = 'sandbox';
        $this->key(environment: 'sandbox');
        $packages = [
            1 => ['UJIGAME-1', 'game', 'topup-game', 'id', 20000, [$this->field('target', 'User ID', '^[0-9]{6,20}$'), $this->field('target_zone', 'Zone ID', '^[0-9]{1,8}$')]],
            4 => ['UJIPPOB-4', 'ppob', 'pulsa-reguler', 'id', 10500, [$this->field('target', 'Nomor HP', '^08[1-9][0-9]{7,10}$')]],
            7 => ['UJISOSMED-7', 'sosmed', 'instagram', null, 5000, [$this->field('target', 'Tujuan', null), $this->field('quantity', 'Jumlah', '^[0-9]+$')]],
            8 => ['UJIDIGITAL-8', 'digital', 'digital', null, 25000, [$this->field('target', 'Email atau nama pembeli', null)]],
        ];
        $stored = [];
        $this->partner(function (string $endpoint, array $body) use (&$stored, $packages) {
            if ($endpoint === 'catalog') {
                $items = [];
                foreach ($packages as $id => [$sku, $type, $category, $region, $cost, $fields]) {
                    $items[] = $this->item(['variant_id' => $id, 'input_version' => $type === 'digital' ? null : hash('sha256', 'uji-'.$id), 'unit_cost_idr' => $cost,
                        ...($type === 'sosmed' ? ['name' => 'Instagram Followers', 'input_kind' => 'text', 'min_qty' => 100, 'max_qty' => 10000, 'price_unit' => 'per_1000'] : []),
                        'stock' => null, ...compact('sku', 'type', 'category', 'region', 'fields')]);
                }

                return $this->catalog(array_values(array_filter($items, fn ($item) => $item['type'] === $body['type'])));
            }
            if ($endpoint === 'nickname') {
                return $body['target'] === '123456789' && $body['target_zone'] === '1234' ? [200, ['data' => ['nickname' => 'Pemain Uji']]] : [422, ['code' => 'account_not_found']];
            }
            $known = $stored[$body['reference']] ?? null;
            if ($endpoint === 'status') {
                return $known === null ? [404, ['code' => 'not_found']] : [200, ['data' => $known + ($known['type'] === 'digital'
                    ? ['accounts' => [['username' => $known['target'], 'password' => 'dummy-only', 'code' => null, 'notes' => null]]] : [])]];
            }
            if ($known !== null) {
                return $known['target'] === $body['target'] ? [200, ['data' => $known]] : [409, ['code' => 'reference_conflict']];
            }
            [$sku, $type, , $region, $cost] = $packages[$body['variant_id']];
            $this->assertSame([$sku, $region, $type === 'digital' ? null : hash('sha256', 'uji-'.$body['variant_id'])], [$body['sku'], $body['region'], $body['input_version']]);
            $status = ['0001' => 'failed', '0002' => 'processing', '0004' => 'partial'][substr($body['target'], -4)] ?? 'success';
            $stored[$body['reference']] = $this->state($body['reference'], $status, ['ref_id' => 'UJI-'.count($stored), 'variant_id' => $body['variant_id'],
                'target' => $body['target'], 'target_zone' => $body['target_zone'] ?? null, 'total_cost_idr' => $cost, 'refunded' => $status === 'failed',
                'quantity' => $body['quantity'] ?? 1, 'delivered_quantity' => $status === 'partial' ? 500 : null,
                'refunded_amount_idr' => match ($status) { 'failed' => $cost, 'partial' => intdiv($cost, 2), default => 0 }, 'sn' => $status === 'success' && $type !== 'digital' ? '1234-5678-9012-3456-7890' : null,
                ...compact('sku', 'type', 'region')])['data'];

            return [201, ['data' => $stored[$body['reference']]]];
        });
    }

    public function test_the_contract_can_be_checked_from_a_live_server_without_touching_money(): void
    {
        $this->artisan('h2h:omnisaku-check')->expectsOutputToContain('Kunci Development Omnisaku belum tersedia')->assertFailed();
        $this->sandbox();
        $this->artisan('h2h:omnisaku-check')->doesntExpectOutputToContain('dummy-only')->doesntExpectOutputToContain('Tidak sesuai')->assertSuccessful();
        // Kunci nyata tetap dipakai sesudah pemeriksaan selesai.
        $this->assertSame(['live', 'live'], [config('partners.omnisaku.mode'), TradingMode::current()]);
        $this->assertSame([0, 0, 1, 0], [Transaction::count(), DB::table('catalog_offers')->count(), BalanceMutation::count(), DB::table('supplier_evidence')->count()]);
        // Balasan dari lingkungan lain tidak pernah diterima.
        $this->environment = 'live';
        $this->artisan('h2h:omnisaku-check')->expectsOutputToContain('Tidak sesuai')->assertFailed();
    }

    private function api(array $keys, string $path, ?array $body = null): TestResponse
    {
        $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
        $time = (string) now()->timestamp;

        return $this->call($body === null ? 'GET' : 'POST', '/api/v1/'.$path, [], [], [], [
            'HTTP_X_API_KEY' => $keys['key'], 'HTTP_X_TIMESTAMP' => $time, 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $keys['secret']),
        ], $raw);
    }

    public function test_resellers_read_their_own_product_data_through_the_signed_api(): void
    {
        $this->partner(fn ($endpoint, $body) => [200, $this->state($body['reference'], 'success', $endpoint === 'orders' ? [] : [
            'accounts' => [['username' => 'uji@example.test', 'password' => self::PASSWORD, 'code' => null, 'notes' => null]]])]);
        $keys = app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], null);
        $other = app(CredentialService::class)->issue(User::factory()->create(), 'production', ['127.0.0.1'], null);
        $order = $this->process($this->order());
        $this->api($keys, 'products/UJIDIGITAL-1')->assertOk()->assertJsonPath('data.price', 15000)
            ->assertJsonPath('data.destination.format', 'buyer')->assertJsonPath('data.zone', null);
        $this->api($keys, 'transactions/INV-1')->assertOk()->assertJsonMissing(['password' => self::PASSWORD]);
        $this->api($other, 'transactions/delivery', ['ref_id' => 'INV-1'])->assertNotFound()->assertJsonPath('code', '25');
        $this->api($keys, 'transactions/delivery', ['ref_id' => 'INV-1'])->assertOk()
            ->assertExactJson(['success' => true, 'code' => '00', 'data' => ['trx_id' => $order->trx_id, 'ref_id' => 'INV-1',
                'accounts' => [['username' => 'uji@example.test', 'password' => self::PASSWORD, 'code' => null, 'notes' => null]]]]);
        // Satu reseller tidak dapat menghabiskan jatah permintaan yang juga dipakai pesanan orang lain.
        foreach (range(2, 20) as $i) {
            $this->api($keys, 'transactions/delivery', ['ref_id' => 'INV-1'])->assertOk();
        }
        $before = count($this->calls);
        $this->api($keys, 'transactions/delivery', ['ref_id' => 'INV-1'])->assertStatus(429)->assertJsonPath('code', '29');
        $this->assertCount($before, $this->calls);
        $this->travel(61)->seconds();

        // Badan pesanan yang sudah ditandatangani tidak dapat dipakai ulang untuk membaca data akun.
        $this->api($keys, 'transactions/delivery', ['ref_id' => 'INV-1', 'sku' => 'UJIDIGITAL-1', 'destination' => 'uji@example.test'])
            ->assertStatus(422)->assertJsonPath('code', '23');
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DB::table('api_logs')->get()));

        // Referensi upaya yang diubah di basis data tidak membuka pesanan lain.
        $attempt = $order->attempts()->sole();
        $attempt->update(['request' => [...$attempt->request, 'ref_id' => 'SKS-MILIK-ORANG-LAIN']]);
        $before = count($this->calls);
        $this->api($keys, 'transactions/delivery', ['ref_id' => 'INV-1'])->assertStatus(422)->assertJsonPath('code', '22');
        $this->assertCount($before, $this->calls);
    }
}
