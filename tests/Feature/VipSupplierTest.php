<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\BalanceMutation;
use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminCatalog;
use App\Services\CatalogService;
use App\Services\CatalogSyncService;
use App\Services\FinancialReport;
use App\Services\H2hException;
use App\Services\ImportAllCatalogOffers;
use App\Services\ImportCatalogOffer;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Suppliers\VipDriver;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Digiflazz utama, VIP Payment pelengkap. Semua identitas dan respons di sini buatan. */
class VipSupplierTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    /** @var list<array> */
    private array $digiflazz = [];

    /** @var list<array> */
    private array $vip = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.catalog_driver' => 'digiflazz', 'h2h.shared_account' => false,
            'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key', 'h2h.callback_secret' => 'test-only',
            'partners.vip.enabled' => true, 'partners.vip.id' => 'vip-id', 'partners.vip.key' => 'vip-key', 'partners.vip.tier' => 'special',
        ]);
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => 'live']);
        $this->member = User::factory()->create();
        app(WalletService::class)->creditDeposit($this->member->id, 1, 20000);
        $this->synced();
    }

    private function synced(): void
    {
        DB::table('catalog_syncs')->insert(['source' => 'vip', 'environment' => 'live', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param  array<string, array>  $sellers  pemasok => perubahan kolom */
    private function product(array $sellers): Product
    {
        $product = Product::create([
            'sku' => 'ROBUX80', 'name' => '80 Robux', 'brand' => 'Roblox Via Username', 'environment' => 'live', 'status' => 'active',
            'needs_zone' => true, 'input_profile' => 'username', 'zone_profile' => 'full_name', 'zone_label' => 'Nama lengkap',
        ]);
        $product->price()->create(['tier' => 'public', 'price' => 15000, 'min_margin' => 500]);
        $codes = ['digiflazz' => 'DGF80', 'vip' => 'game:RBX80-S1'];
        foreach ($sellers as $supplier => $change) {
            $product->sellers()->create(['supplier' => $supplier, 'buyer_sku_code' => $codes[$supplier], 'cost' => 14000, 'priority' => 10, ...$change]);
        }

        return $product;
    }

    private function order(): Transaction
    {
        return app(TransactionService::class)->create($this->member, [
            'ref_id' => 'INV-1', 'sku' => 'ROBUX80', 'destination' => '@pemain_roblox', 'zone' => 'Budi Santoso',
        ]);
    }

    /** null berarti koneksi putus sesudah permintaan terkirim. */
    private function suppliers(?Closure $digiflazz = null, ?Closure $vip = null): void
    {
        Http::fake([
            'https://api.digiflazz.com/v1/transaction' => function (Request $request) use ($digiflazz) {
                $this->digiflazz[] = $request->data();
                $body = $digiflazz($request);

                return $body === null ? Http::failedConnection()($request) : Http::response(['data' => $body]);
            },
            'https://vip-reseller.co.id/api/*' => function (Request $request) use ($vip) {
                $this->vip[] = ['endpoint' => basename($request->url()), ...$request->data()];
                $body = $vip($request);

                return match (true) {
                    $body === null => Http::failedConnection()($request),
                    is_array($body) => Http::response($body),
                    default => $body,
                };
            },
        ]);
    }

    private function echoed(Request $request, string $status, string $rc): array
    {
        return ['ref_id' => $request['ref_id'], 'customer_no' => $request['customer_no'], 'buyer_sku_code' => $request['buyer_sku_code'],
            'status' => $status, 'rc' => $rc, 'price' => 14000, 'sn' => 'SN-1'];
    }

    private function process(Transaction $order, int $times = 1): Transaction
    {
        for ($i = 0; $i < $times; $i++) {
            app(TransactionProcessor::class)->process($order->id);
        }

        return $order->refresh();
    }

    private function sent(string $type): array
    {
        return array_values(array_filter($this->vip, fn ($request) => $request['type'] === $type));
    }

    private function assertMoney(string $status, int $refunds): void
    {
        $this->assertSame([$status, 1, $refunds, $refunds ? 20000 : 5000], [
            Transaction::sole()->status, BalanceMutation::where('type', 'purchase')->count(),
            BalanceMutation::where('type', 'refund')->count(), app(WalletService::class)->amount($this->member->id),
        ]);
    }

    public function test_digiflazz_is_used_first_even_when_vip_is_cheaper_and_has_a_better_priority(): void
    {
        $this->product(['digiflazz' => ['cost' => 14400, 'priority' => 50], 'vip' => ['cost' => 9000, 'priority' => 1]]);
        $this->suppliers(fn ($request) => $this->echoed($request, 'Sukses', '00'));
        $order = $this->order();
        $this->assertSame(14400, $order->cost);
        $this->assertSame('success', $this->process($order)->status);
        $this->assertCount(1, $this->digiflazz);
        // Kolom khusus pemasok lain tidak pernah ikut terkirim ke Digiflazz.
        $this->assertSame([], array_intersect(['supplier', 'destination', 'zone', 'account'], array_keys($this->digiflazz[0])));
        $this->assertSame([], $this->vip);
    }

    public function test_a_definitive_digiflazz_failure_moves_the_order_to_vip_once_and_only_reads_its_status_afterwards(): void
    {
        $this->product(['digiflazz' => [], 'vip' => ['cost' => 14200]]);
        $states = ['waiting', 'processing', 'success'];
        $this->suppliers(fn ($request) => $this->echoed($request, 'Gagal', '02'), function (Request $request) use (&$states) {
            $row = ['trxid' => 'VP-77', 'status' => array_shift($states), 'note' => '', 'price' => 14100];

            return ['result' => true, 'data' => $request['type'] === 'order' ? $row : [$row], 'message' => 'OK'];
        });
        $order = $this->order();
        $this->process($order);
        $this->assertSame('pending', $this->process($order)->status);
        $this->assertSame(['game-feature', 'order', 'RBX80-S1', '@pemain_roblox', 'Budi Santoso', md5('vip-idvip-key')],
            array_values(array_intersect_key($this->vip[0], array_flip(['endpoint', 'type', 'service', 'data_no', 'data_zone', 'sign']))));
        $this->assertSame('pending', $this->process($order)->status);
        $this->process($order, 3);
        $this->assertCount(1, $this->digiflazz);
        $this->assertCount(1, $this->sent('order'));
        $this->assertSame(['VP-77'], array_values(array_unique(array_column($this->sent('status'), 'trxid'))));
        $this->assertMoney('success', 0);
        $this->assertSame(14100, $order->refresh()->cost);
        $this->assertFalse($order->needs_review);
        // Nomor transaksi VIP hanya ada di bukti admin. SN yang tidak diberikan pemasok tetap kosong.
        $this->assertNull($order->memberSn());
        $this->assertStringNotContainsString('VP-77', json_encode($order->memberData()));
        $this->assertArrayNotHasKey('sn', $order->attempts()->latest('id')->first()->raw_response);
        $this->assertTrue(app(TransactionProcessor::class)->reviewComplete($order));
        // Modal nyata dari VIP masuk laba terverifikasi, bukan perkiraan dari katalog.
        $report = (new FinancialReport(['period' => 'week']))->summary();
        $this->assertSame([1, 14100, 900], [$report['counts']['verified'], $report['verifiedCost'], $report['verifiedProfit']]);
    }

    public function test_a_note_that_names_a_supplier_is_held_instead_of_shown_as_a_serial_number(): void
    {
        $this->product(['vip' => []]);
        $this->suppliers(vip: fn () => ['result' => true, 'data' => ['trxid' => 'VP-1', 'status' => 'success', 'note' => 'Diproses V.I.P Payment', 'price' => 14000]]);
        $order = $this->process($this->order());
        $this->assertSame(['success', true, null], [$order->status, $order->needs_review, $order->memberSn()]);
        $this->assertFalse(app(TransactionProcessor::class)->reviewComplete($order));
        foreach (['vip-payment ok', 'VIP PAYMENT', '0mnisaku-77'] as $note) {
            $this->assertSame([null, 'contact'], $order->inspectSerial($note), $note);
        }
    }

    public function test_balance_only_accepts_whole_rupiah(): void
    {
        $balance = null;
        $this->suppliers(vip: function () use (&$balance) {
            return ['result' => true, 'data' => ['balance' => $balance]];
        });
        foreach ([[150000, 150000], ['150000', 150000], [100.5, null], ['1e5', null], [-1, null], [null, null]] as [$balance, $expected]) {
            $this->assertSame($expected, app(VipDriver::class)->balance(), json_encode($balance));
        }
    }

    public function test_an_uncertain_digiflazz_result_never_reaches_vip(): void
    {
        $this->product(['digiflazz' => [], 'vip' => []]);
        $this->suppliers(fn () => null);
        $order = $this->order();
        $this->process($order, 2);
        $this->travel(16)->minutes();
        $this->synced();
        app(TransactionProcessor::class)->poll();
        $this->process($order, 2);
        $this->assertCount(1, $this->digiflazz);
        $this->assertSame([], $this->vip);
        $this->assertMoney('pending', 0);
        $this->assertTrue($order->refresh()->needs_review);
    }

    public function test_vip_serves_products_digiflazz_does_not_offer(): void
    {
        $this->product(['digiflazz' => ['is_active' => false], 'vip' => []]);
        $this->suppliers(vip: fn () => ['result' => true, 'data' => ['trxid' => 9001, 'status' => 'success', 'note' => 'RBX-OK-1', 'price' => 14000]]);
        $this->assertSame('success', $this->process($this->order())->status);
        $this->assertSame([], $this->digiflazz);
        $this->assertCount(1, $this->vip);
        $this->assertSame('RBX-OK-1', Transaction::sole()->memberSn());
    }

    public static function uncertainReplies(): array
    {
        return [
            'koneksi putus' => [fn () => null],
            'galat server' => [fn () => Http::response('Bad gateway', 502)],
            'halaman HTML' => [fn () => Http::response('<html>Checking your browser</html>')],
            'sukses tanpa ID' => [fn () => ['result' => true, 'data' => ['status' => 'waiting', 'price' => 14000]]],
            'sukses dengan ID nol' => [fn () => ['result' => true, 'data' => ['trxid' => '0', 'status' => 'success', 'price' => 14000]]],
            'ditolak tanpa alasan' => [fn () => ['result' => false, 'data' => null, 'message' => '']],
            'ditolak sebagai duplikat' => [fn () => ['result' => false, 'data' => null, 'message' => 'Transaksi duplikat, tunggu 5 menit.']],
            'ditolak dengan ID' => [fn () => ['result' => false, 'data' => ['trxid' => 'VP-1'], 'message' => 'Gagal.']],
        ];
    }

    #[DataProvider('uncertainReplies')]
    public function test_an_uncertain_vip_reply_is_never_resent_or_refunded(Closure $reply): void
    {
        $this->product(['vip' => []]);
        $this->suppliers(vip: $reply);
        $order = $this->order();
        $this->process($order, 3);
        $this->travel(16)->minutes();
        $this->synced();
        app(TransactionProcessor::class)->poll();
        $this->process($order, 2);
        $this->assertCount(1, $this->vip);
        $this->assertMoney('pending', 0);
        $this->assertTrue($order->refresh()->needs_review);
    }

    public function test_a_definitive_vip_rejection_refunds_exactly_once_without_exposing_the_reason(): void
    {
        $this->product(['vip' => []]);
        $this->suppliers(vip: fn () => ['result' => false, 'data' => null, 'message' => 'Saldo VIP Payment tidak mencukupi.']);
        $order = $this->order();
        $this->process($order, 4);
        $this->assertCount(1, $this->vip);
        $this->assertMoney('failed', 1);
        $this->assertStringNotContainsString('VIP', json_encode($order->refresh()->memberData()));
        $this->assertSame('Saldo VIP Payment tidak mencukupi.', $order->attempts()->sole()->raw_response['provider_note']);
    }

    public function test_status_replies_only_count_for_the_same_transaction_and_account(): void
    {
        $this->product(['vip' => []]);
        $status = ['result' => false, 'data' => null, 'message' => 'Transaksi tidak ditemukan.'];
        $this->suppliers(vip: function (Request $request) use (&$status) {
            return $request['type'] === 'order'
                ? ['result' => true, 'data' => ['trxid' => 'VP-1', 'status' => 'waiting', 'price' => 14000]] : $status;
        });
        $order = $this->order();
        $this->process($order, 2);
        $status = ['result' => true, 'data' => [['trxid' => 'VP-2', 'status' => 'error', 'price' => 14000]]];
        $this->process($order);
        $this->assertMoney('pending', 0);
        $this->assertSame(1, DB::table('supplier_evidence')->count());

        // Akun lain dapat memakai ID transaksi yang sama untuk pesanan berbeda.
        config(['partners.vip.id' => 'other-account']);
        $status = ['result' => true, 'data' => [['trxid' => 'VP-1', 'status' => 'error', 'price' => 14000]]];
        $before = count($this->vip);
        $this->process($order);
        $this->assertCount($before, $this->vip);
        $this->assertMoney('pending', 0);

        config(['partners.vip.id' => 'vip-id', 'partners.vip.enabled' => false]);
        // Saklar mati menutup pesanan baru, bukan penyelesaian pesanan yang sudah dikirim.
        $this->process($order, 3);
        $this->assertCount(1, $this->sent('order'));
        $this->assertMoney('failed', 1);
    }

    public function test_the_poller_keeps_reading_old_vip_orders_and_flags_them_after_fifteen_minutes(): void
    {
        $this->product(['vip' => []]);
        $state = 'waiting';
        $this->suppliers(vip: function (Request $request) use (&$state) {
            $row = ['trxid' => 'VP-1', 'status' => $state, 'price' => 14000];

            return ['result' => true, 'data' => $request['type'] === 'order' ? $row : [$row]];
        });
        $order = $this->process($this->order());
        $this->travel(16)->minutes();
        app(TransactionProcessor::class)->poll();
        Queue::assertPushedOn('poller', ProcessTransaction::class);
        $this->assertTrue($order->refresh()->needs_review);
        $this->assertSame(1, SupplierRegistry::overdue(Transaction::query())->count());
        $state = 'success';
        $this->process($order);
        $this->assertMoney('success', 0);
        $this->assertFalse($order->refresh()->needs_review);
        $this->assertCount(1, $this->sent('order'));
    }

    public function test_a_digiflazz_callback_cannot_settle_an_order_held_by_vip(): void
    {
        $this->product(['vip' => []]);
        $this->suppliers(vip: fn () => ['result' => true, 'data' => ['trxid' => 'VP-1', 'status' => 'waiting', 'price' => 14000]]);
        $order = $this->process($this->order());
        $request = $order->attempts()->sole()->request;
        $body = json_encode(['data' => [...array_intersect_key($request, array_flip(['ref_id', 'customer_no', 'buyer_sku_code'])),
            'status' => 'Gagal', 'rc' => '02']]);
        $this->call('POST', '/api/callbacks/digiflazz', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, 'test-only')], $body)->assertOk();
        $this->assertMoney('pending', 0);
        $this->assertFalse($order->refresh()->needs_review);
    }

    public function test_vip_closes_for_new_orders_when_disabled_or_when_its_catalog_is_stale(): void
    {
        $this->product(['vip' => []]);
        $status = fn () => app(CatalogService::class)->products('production', ['sku' => 'ROBUX80'])[0]['status'];
        $this->assertSame('active', $status());
        foreach ([['partners.vip.enabled' => false], ['partners.vip.key' => null]] as $change) {
            $before = config(array_key_first($change));
            config($change);
            $this->assertSame('inactive', $status());
            config([array_key_first($change) => $before]);
        }
        $this->travel(SupplierRegistry::FRESH_MINUTES + 1)->minutes();
        $this->assertSame('inactive', $status());
        try {
            $this->order();
            $this->fail('Modal lama tidak boleh dipakai untuk pesanan baru.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $this->assertSame(0, BalanceMutation::where('type', 'purchase')->count());
        Http::assertNothingSent();
    }

    private function catalog(array $games, array $prepaid = []): void
    {
        $row = fn ($item) => ['price' => ['basic' => 16000, 'premium' => 15500, 'special' => 15000], 'status' => 'available', ...$item];
        Http::fake([
            'https://vip-reseller.co.id/api/game-feature' => Http::response(['result' => true, 'data' => array_map($row, $games)]),
            'https://vip-reseller.co.id/api/prepaid' => Http::response(['result' => true, 'data' => array_map($row, $prepaid)]),
        ]);
    }

    public function test_vip_sync_keeps_digiflazz_untouched_and_skips_services_that_need_customer_passwords(): void
    {
        $product = $this->product(['digiflazz' => ['cost' => 14000], 'vip' => ['cost' => 1]]);
        DB::table('catalog_offers')->insert(['catalog_sync_id' => DB::table('catalog_syncs')->value('id'), 'source' => 'digiflazz', 'environment' => 'live',
            'buyer_sku_code' => 'DGF80', 'product_name' => 'x', 'brand' => 'x', 'category' => 'Games', 'seller_name' => 'x', 'cost' => 14000, 'available' => true]);
        $this->travel(6)->minutes();
        $this->catalog([
            ['code' => 'RBX80-S1', 'game' => 'Roblox Via Username', 'name' => '80 Robux'],
            ['code' => 'RBXLOGIN', 'game' => 'Roblox Via Login', 'name' => '80 Robux'],
            ['code' => 'DOUBLE', 'game' => 'Game A', 'name' => '10 Koin'], ['code' => 'double', 'game' => 'Game A', 'name' => '99 Koin'],
            ['code' => 'EMPTY', 'game' => 'Game A', 'name' => '20 Koin', 'status' => 'empty'],
        ], [['code' => 'PLN20', 'brand' => 'PLN', 'type' => 'token-pln', 'name' => 'Token 20.000']]);
        $stats = app(CatalogSyncService::class)->run(source: 'vip');
        $this->assertSame(['received' => 3, 'mapped' => 1], array_intersect_key($stats, array_flip(['received', 'mapped'])));
        $this->assertSame(['game:EMPTY', 'game:RBX80-S1', 'prepaid:PLN20'],
            DB::table('catalog_offers')->where('source', 'vip')->orderBy('buyer_sku_code')->pluck('buyer_sku_code')->all());
        $this->assertSame(1, DB::table('catalog_offers')->where('source', 'digiflazz')->where('available', true)->count());
        $this->assertSame([14000, 15000], $product->sellers()->orderBy('id')->pluck('cost')->all());
        // Harga jual tetap mengikuti Digiflazz selama Digiflazz tersedia.
        $this->assertSame(14500, $product->price()->value('price'));
        $product->sellers()->where('supplier', 'digiflazz')->update(['is_active' => false]);
        $this->travel(6)->minutes();
        app(CatalogSyncService::class)->run(source: 'vip');
        $this->assertSame(15500, $product->price()->value('price'));
    }

    public function test_a_failed_list_keeps_the_previous_vip_catalog(): void
    {
        $product = $this->product(['vip' => ['cost' => 14000]]);
        $this->travel(6)->minutes();
        Http::fake([
            'https://vip-reseller.co.id/api/game-feature' => Http::response(['result' => true, 'data' => []]),
            'https://vip-reseller.co.id/api/prepaid' => Http::response('gangguan', 500),
        ]);
        $this->artisan('h2h:sync', ['--source' => 'vip'])->assertFailed();
        $this->assertTrue($product->sellers()->sole()->is_active);
        $this->artisan('h2h:sync', ['--source' => 'omnisaku'])->assertFailed();
    }

    public function test_a_reused_vip_code_is_held_until_an_admin_confirms_the_package(): void
    {
        $product = $this->product(['vip' => []]);
        $name = '80 Robux';
        Http::fake(['https://vip-reseller.co.id/api/*' => function (Request $request) use (&$name) {
            $game = str_contains($request->url(), 'game-feature');

            return Http::response(['result' => true, 'data' => [$game
                ? ['code' => 'RBX80-S1', 'game' => 'Roblox Via Username', 'name' => $name, 'price' => ['special' => 14000], 'status' => 'available']
                : ['code' => 'PLN20', 'brand' => 'PLN', 'type' => 'token-pln', 'name' => 'Token 20.000', 'price' => ['special' => 20100], 'status' => 'available']]]);
        }]);
        $sync = function () {
            $this->travel(6)->minutes();
            $this->artisan('h2h:sync', ['--source' => 'vip'])->assertSuccessful();
        };
        $seller = fn () => $product->sellers()->sole();
        $sync();
        // Spasi dan huruf besar bukan perubahan paket.
        $name = ' 80  ROBUX';
        $sync();
        $this->assertFalse($seller()->is_blocked);

        $name = '40 Robux';
        $sync();
        $this->assertTrue($seller()->is_blocked);
        $this->assertSame('inactive', app(CatalogService::class)->products('production', ['sku' => 'ROBUX80'])[0]['status']);
        $audit = DB::table('audit_logs')->where('action', 'seller.package_changed')->sole();
        $this->assertSame(['Roblox Via Username · 80 ROBUX', 'Roblox Via Username · 40 Robux'],
            [json_decode($audit->before)->package, json_decode($audit->after)->package]);
        $this->assertStringContainsString('1 kode berganti paket', DB::table('catalog_syncs')->latest('id')->value('message'));
        $sync();
        $this->assertTrue($seller()->is_blocked);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'seller.package_changed')->count());

        // Hanya admin yang membuka kembali, dan modal tetap berasal dari katalog pemasok.
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/produk/'.$product->id.'/seller')->assertOk()->assertSee('cocokkan nama paket');
        $this->post('/admin/produk/'.$product->id.'/seller/'.$seller()->id, ['priority' => 5, 'is_blocked' => 0, 'cost' => 1, 'is_active' => 0, 'password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertSame([false, true, 14000, 5], array_values($seller()->only(['is_blocked', 'is_active', 'cost', 'priority'])));
        app(AdminCatalog::class)->seller($admin, $product, ['priority' => 6, 'is_blocked' => false, 'cost' => 1, 'is_active' => false, 'seller_name' => 'Lain'], $seller());
        $this->assertSame([true, 14000, 6, 'VIP Payment'], array_values($seller()->only(['is_active', 'cost', 'priority', 'seller_name'])));
        $sync();
        $this->assertFalse($seller()->is_blocked);
    }

    public function test_packages_with_another_category_or_input_format_never_share_a_sku(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $types = [];
        foreach (['game', 'voucher'] as $type) {
            $types[$type] = Category::create(['slug' => $type, 'name' => $type, 'type' => $type])->id;
        }
        $product = $this->product(['digiflazz' => []]);
        $this->travel(6)->minutes();
        $this->catalog([['code' => 'RBX80-S1', 'game' => 'Roblox Via Username', 'name' => '80 Robux'], ['code' => 'RBX80-V', 'game' => 'Roblox', 'name' => '80 Robux']]);
        app(CatalogSyncService::class)->run(source: 'vip');
        $map = function (string $code) use ($admin) {
            $offer = DB::table('catalog_offers')->where('buyer_sku_code', $code)->first();
            try {
                app(ImportCatalogOffer::class)->import($admin, $offer->id, ['target' => 'existing', 'version' => $offer->catalog_sync_id, 'existing_sku' => 'ROBUX80', 'equivalent' => true]);
            } catch (H2hException $error) {
                return $error->reason;
            }

            return 'ok';
        };
        $this->assertSame('23', $map('game:RBX80-V'));
        $product->update(['input_profile' => 'numeric']);
        $this->assertSame('23', $map('game:RBX80-S1'));
        $product->update(['input_profile' => 'username', 'category_id' => $types['voucher']]);
        $this->assertSame('23', $map('game:RBX80-S1'));
        $this->assertSame(1, $product->sellers()->count());
        $product->update(['category_id' => $types['game']]);
        $this->assertSame('ok', $map('game:RBX80-S1'));
        $this->assertStringContainsString('80 Robux', DB::table('audit_logs')->where('action', 'catalog.imported')->value('after'));
    }

    public function test_vip_offers_are_mapped_one_by_one_and_replacements_need_a_recorded_equivalence(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $category = Category::create(['slug' => 'game', 'name' => 'Game', 'type' => 'game']);
        $product = $this->product(['digiflazz' => ['cost' => 14000]]);
        $this->travel(6)->minutes();
        $this->catalog([['code' => 'RBX80-S1', 'game' => 'Roblox Via Username', 'name' => '80 Robux'],
            ['code' => 'RBX400', 'game' => 'Roblox Via Username', 'name' => '400 Robux']]);
        app(CatalogSyncService::class)->run(source: 'vip');
        try {
            app(ImportAllCatalogOffers::class)->import($admin, 500, 'vip');
            $this->fail('VIP tidak boleh diimpor massal.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $offer = DB::table('catalog_offers')->where('buyer_sku_code', 'game:RBX80-S1')->first();
        $input = ['target' => 'existing', 'version' => $offer->catalog_sync_id, 'existing_sku' => 'ROBUX80', 'password' => 'password'];
        $this->actingAs($admin)->get('/admin/katalog?source=vip')->assertOk()->assertSee('80 Robux')->assertDontSee('Impor semua produk');
        $this->get('/admin/katalog/'.$offer->id)->assertOk()->assertSee('VIP Payment')->assertSee('Dipilih otomatis: Username akun, lalu nama lengkap.');
        $this->post('/admin/katalog/'.$offer->id, $input)->assertSessionHasErrors('h2h');
        $this->assertSame(1, $product->sellers()->count());
        $this->post('/admin/katalog/'.$offer->id, [...$input, 'equivalent' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['digiflazz', 'vip'], $product->sellers()->available()->pluck('supplier')->all());
        // MySQL menata ulang spasi pada kolom JSON, jadi bandingkan isinya, bukan teks mentahnya.
        $this->assertTrue(json_decode(DB::table('audit_logs')->where('action', 'catalog.imported')->value('after'), true)['equivalent']);

        $offer = DB::table('catalog_offers')->where('buyer_sku_code', 'game:RBX400')->first();
        $new = app(ImportCatalogOffer::class)->import($admin, $offer->id, ['target' => 'new', 'version' => $offer->catalog_sync_id, 'sku' => 'RBX400',
            'name' => '400 Robux', 'brand' => 'Roblox', 'category_id' => $category->id, 'needs_zone' => false, 'margin' => 500]);
        $this->assertSame(['inactive', true, 'username', 'full_name'], [$new->status, $new->needs_zone, $new->input_profile, $new->zone_profile]);
        $this->assertSame(15500, $new->price()->value('price'));
    }

    public function test_the_panel_accepts_a_username_and_a_full_name_only_for_products_that_ask_for_them(): void
    {
        $this->product(['vip' => []]);
        $this->actingAs($this->member);
        Product::sole()->update(['category_id' => Category::create(['slug' => 'game', 'name' => 'Game', 'type' => 'game'])->id]);
        $this->get('/beli?'.http_build_query(['layanan' => 'game', 'brand' => 'Roblox Via Username']))->assertOk()
            ->assertSee('Username akun')->assertDontSee('>ID tujuan atau nomor HP', false);
        $input = ['ref_id' => 'WEB-1', 'sku' => 'ROBUX80', 'max_price' => 15000];
        foreach ([['@pemain_roblox', 'Budi <b>'], ['nama pakai spasi', 'Budi Santoso'], ['@pemain_roblox', null]] as [$destination, $zone]) {
            $this->post('/order', [...$input, 'destination' => $destination, 'zone' => $zone])->assertSessionHasErrors();
        }
        $this->assertSame(0, Transaction::count());
        $this->post('/order', [...$input, 'destination' => '@pemain_roblox', 'zone' => 'Budi Santoso'])->assertSessionHasNoErrors();
        $this->assertSame(['@pemain_roblox', 'Budi Santoso'], array_values(Transaction::sole()->only(['destination', 'zone'])));
    }
}
