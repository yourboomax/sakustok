<?php

namespace Tests\Feature;

use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CatalogService;
use App\Services\CatalogSyncService;
use App\Services\CredentialService;
use App\Services\FinancialReport;
use App\Services\H2hException;
use App\Services\ServiceReadiness;
use App\Services\Suppliers\PartnerNotifications;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOmnisaku;
use Tests\TestCase;

/** Semua produk berasal dari Omnisaku: modal diteruskan apa adanya, gim dipisah per wilayah, dan pemasok lama berhenti menerima pesanan. */
class OmnisakuCatalogTest extends TestCase
{
    use FakesOmnisaku, RefreshDatabase;

    private const PLAYER = '^[A-Za-z0-9#._\\-]{2,64}$';

    private const ZONE = '^[A-Za-z0-9._\\-]{1,32}$';

    private const CUSTOMER = '^[0-9]{6,20}$';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['h2h.driver' => 'omnisaku', 'h2h.testing' => false, 'h2h.catalog_driver' => 'digiflazz', 'h2h.shared_account' => false,
            'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key', 'h2h.callback_secret' => null]);
        $this->prepareKeys(['orders' => true]);
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => 'live']);
        $this->member = User::factory()->create();
        app(WalletService::class)->creditDeposit($this->member->id, 1, 100000);
    }

    private function item(int $id, string $type, string $category, string $product, string $name, ?string $region, int $cost, array $fields, array $change = []): array
    {
        return ['variant_id' => $id, 'sku' => strtoupper($type).'-'.$id, 'product_id' => $id, 'product' => $product, 'name' => $name, 'type' => $type,
            'category' => $category, 'region' => $region, 'origin' => 'omnisaku', 'image_url' => null, 'unit_cost_idr' => $cost, 'price_unit' => 'per_order',
            'min_qty' => null, 'max_qty' => null, 'available' => true, 'stock' => null, 'nickname_check' => false, 'input_kind' => 'game_id',
            'input_version' => $type === 'digital' ? null : hash('sha256', 'isian-'.$id), 'fields' => $fields, ...$change];
    }

    private function items(): array
    {
        $player = $this->field('target', 'User ID', self::PLAYER);
        $game = [$player, $this->field('target_zone', 'Zone ID', self::ZONE)];
        $phone = [$this->field('target', 'Nomor HP', '^08[1-9][0-9]{7,10}$')];

        return [
            $this->item(1, 'game', 'topup-game', 'Mobile Legends (Indonesia)', '86 Diamonds', 'id', 20000, $game, ['nickname_check' => true]),
            $this->item(2, 'game', 'topup-game', 'Mobile Legends (Malaysia)', '86 Diamonds', 'my', 21000, $game),
            $this->item(3, 'game', 'topup-game', 'Free Fire', '70 Diamond', null, 9000, [$player]),
            $this->item(4, 'game', 'topup-game', 'Free Fire (Malaysia)', '70 Diamond', 'my', 9500, [$player]),
            $this->item(5, 'game', 'topup-game', 'Magic Chess: Go Go', '5 Diamonds', null, 1500, $game),
            $this->item(6, 'game', 'voucher-game', 'Voucher PSN', 'PSN 100.000', null, 95000, [$this->field('target', 'Nomor WhatsApp', self::PLAYER)]),
            $this->item(7, 'game', 'topup-game', 'Roblox Via Username', '80 Robux', null, 14000,
                [$this->field('target', 'Username', '^@?[A-Za-z0-9._\\-]{2,64}$'), $this->field('target_zone', 'Nama Lengkap', '^[A-Za-z0-9 ._\\-]{1,50}$')]),
            $this->item(9, 'game', 'topup-game', 'Free Fire', 'Latin America 100 Diamond', null, 13000, [$player]),
            $this->item(10, 'game', 'topup-game', 'Free Fire (Latam)', 'Latin America Weekly Lite', 'latam', 7000, [$player]),
            $this->item(11, 'game', 'topup-game', 'Free Fire', 'Global Pass', null, 30000, [$player]),
            $this->item(8, 'game', 'topup-game', 'Gim Isian Baru', '10 Koin', null, 5000, [$this->field('target', 'Kode', '^X[0-9]+$')]),
            $this->item(20, 'ppob', 'pulsa-reguler', 'Pulsa Telkomsel', 'Pulsa 10.000', 'id', 10500, $phone),
            $this->item(21, 'ppob', 'paket-internet', 'Paket Data Telkomsel', 'Telkomsel Data 1 GB', 'id', 12000, $phone),
            $this->item(22, 'ppob', 'token-pln', 'Token PLN', 'PLN 20.000', 'id', 20100, [$this->field('target', 'ID pelanggan', self::CUSTOMER)]),
            $this->item(23, 'ppob', 'paket-lainnya', 'Paket Lainnya Tri', 'Aktivasai Voucher Tri 5 GB', 'id', 15000, [$this->field('target', 'ID pelanggan', self::CUSTOMER)]),
            $this->item(24, 'ppob', 'saldo-emoney', 'Saldo E-Money', 'Saldo 50.000', 'id', 50500, $phone),
            $this->item(30, 'digital', 'digital', 'Canva Premium', 'Canva Pro 1 Bulan', null, 8000, [$this->field('target', 'Email pembeli', null)], ['stock' => 3]),
        ];
    }

    /** @param  ?callable  $orders  jawaban untuk nickname, orders dan status */
    private function serve(?array &$items, ?callable $orders = null): void
    {
        $this->partner(function (string $endpoint, array $body) use (&$items, $orders) {
            return $endpoint === 'catalog'
                ? $this->catalog(array_values(array_filter($items, fn ($item) => $item['type'] === $body['type'])))
                : $orders($endpoint, $body);
        });
    }

    private function sync(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
    }

    private function answer(array $body, string $status, int $cost, array $change = []): array
    {
        return ['data' => ['reference' => $body['reference'], 'ref_id' => 'OS-1', 'type' => strtolower(strtok($body['sku'] ?? $change['sku'], '-')), 'quantity' => 1,
            'target_zone' => $body['target_zone'] ?? null, 'delivered_quantity' => null, 'sn' => null, 'total_cost_idr' => $cost, 'status' => $status,
            'refunded' => false, 'refunded_amount_idr' => 0, ...array_intersect_key($body, array_flip(['variant_id', 'sku', 'region', 'target'])), ...$change]];
    }

    private function order(string $sku, string $destination, ?string $zone = null, string $ref = 'INV-1'): Transaction
    {
        return app(TransactionService::class)->create($this->member, ['ref_id' => $ref, 'sku' => $sku, 'destination' => $destination, ...($zone === null ? [] : ['zone' => $zone])]);
    }

    private function process(Transaction $order, int $times = 1): Transaction
    {
        for ($i = 0; $i < $times; $i++) {
            app(TransactionProcessor::class)->process($order->id);
        }

        return $order->refresh();
    }

    private function notify(string $event, array $data, array $overrides = [], ?string $signature = null): TestResponse
    {
        $body = json_encode(['id' => (string) Str::uuid(), 'event' => $event, 'environment' => 'live',
            'channel' => 'h2h', 'sent_at' => now()->timestamp, 'data' => $data, ...$overrides], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

        return $this->call('POST', '/api/webhooks/omnisaku', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_OMNISAKU_SIGNATURE' => $signature ?? 'sha256='.hash_hmac('sha256', $body, $this->secret),
        ], $body);
    }

    public function test_notifications_require_the_signed_live_envelope_and_persist_only_once_before_acknowledging(): void
    {
        config(['partners.omnisaku.orders' => false]);
        Http::fake();
        $id = (string) Str::uuid();
        $this->notify('webhook.test', ['test' => true], ['id' => $id], 'sha256='.hash_hmac('sha256', '{}', $this->secret))->assertUnauthorized();
        $this->notify('webhook.test', ['test' => true], ['sent_at' => now()->timestamp - 301])->assertUnauthorized();
        $this->notify('webhook.test', ['test' => true], ['sent_at' => now()->timestamp + 301])->assertUnauthorized();
        foreach ([['id' => 'x'], ['environment' => 'sandbox'], ['event' => 'payment.received'], ['data' => ['test' => 'true']], ['data' => ['test' => false]]] as $change) {
            $this->notify('webhook.test', ['test' => true], $change)->assertUnprocessable();
        }
        $this->notify('order.updated', ['reference' => 'SKS-1'])->assertUnprocessable();
        $this->notify('catalog.updated', ['version' => 'first', 'total' => '12'])->assertUnprocessable();
        $this->notify('catalog.updated', ['version' => 'first', 'total' => 12], ['channel' => 'digital'])->assertOk();
        $this->assertDatabaseCount('partner_notifications', 0);
        $this->notify('webhook.test', ['test' => true], ['id' => $id])->assertOk()->assertExactJson(['success' => true]);
        $this->travel(10)->minutes();
        $this->notify('webhook.test', ['test' => true], ['id' => $id])->assertOk();
        $this->assertDatabaseCount('partner_notifications', 1);
        $this->assertNotNull(DB::table('partner_notifications')->value('processed_at'));
        config(['partners.omnisaku.mode' => 'sandbox']);
        $this->notify('webhook.test', ['test' => true])->assertStatus(503);
        Http::assertNothingSent();
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_catalog_notifications_share_one_sync_and_a_failed_sync_leaves_work_pending(): void
    {
        $items = [];
        $this->serve($items);
        $inbox = app(PartnerNotifications::class);
        foreach (['one', 'two'] as $version) {
            $this->notify('catalog.updated', ['version' => $version, 'total' => 123])->assertOk();
        }
        $this->assertTrue($inbox->catalogDue());
        $this->assertSame(2, (int) $inbox->summary()->pending);
        $this->assertSame([], $this->calls);
        $this->artisan('h2h:sync --source=omnisaku')->assertFailed();
        $this->assertSame(2, (int) $inbox->summary()->pending);
        $this->travel(2)->minutes();
        $items = $this->items();
        $this->sync();
        $this->assertFalse($inbox->catalogDue());
        $this->assertSame(0, (int) $inbox->summary()->pending);
        $this->assertDatabaseCount('catalog_syncs', 2);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_order_notification_only_reads_status_and_never_resends_or_credits_a_claimed_refund(): void
    {
        $items = $this->items();
        $known = false;
        $this->serve($items, function ($endpoint, $body) use (&$known) {
            if ($endpoint === 'status' && ! $known) {
                return [404, ['code' => 'not_found']];
            }

            return [200, $this->answer($body, $endpoint === 'orders' ? 'processing' : 'success', 20100,
                ['variant_id' => 22, 'sku' => 'PPOB-22', 'region' => 'id', 'target' => '12345678901', 'sn' => $known ? '240087518834' : null])];
        });
        $this->sync();
        $order = $this->process($this->order('PPOB-22', '12345678901'));
        $this->assertSame('pending', $order->status);
        $inbox = app(PartnerNotifications::class);
        $message = ['reference' => $order->attempts()->sole()->supplier_ref_id, 'ref_id' => 'OS-1', 'status' => 'failed', 'refunded' => true, 'refunded_amount_idr' => 20100];
        $this->notify('order.updated', $message)->assertOk();
        $this->notify('order.updated', $message)->assertOk();
        $this->notify('order.updated', ['reference' => 'unknown'] + $message)->assertOk();
        $this->assertSame(0, $this->endpoints()['status'] ?? 0);
        $inbox->process(app(TransactionProcessor::class));
        $this->assertSame(1, $this->endpoints()['status']);
        $this->assertSame(2, (int) $inbox->summary()->pending);
        $this->assertSame('pending', $order->refresh()->status);
        $known = true;
        $this->travel(2)->minutes();
        $inbox->process(app(TransactionProcessor::class));
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame('240087518834', $order->memberSn());
        $this->assertSame(0, (int) $inbox->summary()->pending);
        $this->assertSame(1, $this->endpoints()['orders']);
        $this->assertSame(2, $this->endpoints()['status']);
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
    }

    public function test_sync_separates_transfers_even_if_a_legacy_product_still_points_to_regular_airtime(): void
    {
        $phone = [$this->field('target', 'Nomor HP', '^08[1-9][0-9]{7,10}$')];
        $items = $this->items();
        $items[] = $this->item(41, 'ppob', 'pulsa-transfer', 'Pulsa Transfer Telkomsel', 'Telkomsel 10.000', 'id', 8500, $phone);
        $this->serve($items);
        $this->sync();
        $transfer = Product::where('sku', 'PPOB-41')->sole();
        $regular = Product::where('sku', 'PPOB-20')->sole();
        $this->assertSame('pulsa-transfer', $transfer->category->slug);
        $transfer->update(['category_id' => $regular->category_id]);
        $items[array_key_last($items)]['unit_cost_idr'] = 8600;
        $this->sync();
        $this->assertSame('pulsa-transfer', $transfer->refresh()->category->slug);
        $this->assertSame('pulsa', $regular->refresh()->category->slug);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.transfer_classified', 'subject_id' => $transfer->id]);
        $this->actingAs($this->member);
        foreach (['pulsa' => 'PPOB-20', 'transfer' => 'PPOB-41'] as $section => $sku) {
            $page = $this->get('/beli?layanan=pulsa&brand=Telkomsel&jenis='.$section)->assertOk();
            $this->assertSame([$sku], array_column($page->viewData('products'), 'sku'));
        }
        $transfer->update(['category_id' => $regular->category_id, 'locked' => true]);
        $items[array_key_last($items)]['unit_cost_idr'] = 8700;
        $this->sync();
        $this->assertSame($regular->category_id, $transfer->refresh()->category_id);
    }

    public function test_every_package_gets_one_sku_at_the_exact_omnisaku_cost(): void
    {
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        $products = Product::with(['price', 'category', 'sellers'])->get()->keyBy('sku');
        // Wilayah yang belum pasti, isian yang belum dikenal, dan e-money tidak pernah dijual.
        $this->assertSame(['DIGITAL-30', 'GAME-1', 'GAME-10', 'GAME-11', 'GAME-2', 'GAME-3', 'GAME-4', 'GAME-6', 'GAME-7', 'GAME-9', 'PPOB-20', 'PPOB-21', 'PPOB-22', 'PPOB-23'], $products->keys()->sort()->values()->all());
        $this->assertSame(['active'], $products->pluck('status')->unique()->values()->all());
        $view = fn (string $sku) => [$products[$sku]->brand, $products[$sku]->name, $products[$sku]->region, $products[$sku]->category->type,
            $products[$sku]->input_profile, $products[$sku]->zone_profile];
        $this->assertSame(['Mobile Legends', '86 Diamonds', 'id', 'game', 'numeric', 'numeric'], $view('GAME-1'));
        $this->assertSame(['Mobile Legends', '86 Diamonds', 'my', 'game', 'numeric', 'numeric'], $view('GAME-2'));
        $this->assertSame(['Free Fire', '70 Diamond', 'my', 'game', 'numeric', null], $view('GAME-4'));
        // Wilayah yang hanya ditulis di nama paket tetap dipisahkan. Yang dikirim kembali ke Omnisaku tidak berubah.
        $this->assertSame(['Free Fire', '100 Diamond', 'latam', 'game', 'numeric', null], $view('GAME-9'));
        $this->assertSame(['Free Fire', 'Weekly Lite', 'latam', 'game', 'numeric', null], $view('GAME-10'));
        $this->assertSame(['Free Fire', 'Global Pass', null, 'game', 'numeric', null], $view('GAME-11'));
        $this->assertSame([null, 'latam'], [$products['GAME-9']->sellers->sole()->terms['region'], $products['GAME-10']->sellers->sole()->terms['region']]);
        $this->assertSame(['PlayStation', 'PSN 100.000', null, 'voucher', 'whatsapp', null], $view('GAME-6'));
        $this->assertSame(['Roblox Via Username', '80 Robux', null, 'game', 'username', 'full_name'], $view('GAME-7'));
        $this->assertSame(['Telkomsel', 'Pulsa 10.000', null, 'pulsa', 'mobile', null], $view('PPOB-20'));
        $this->assertSame(['PLN', 'PLN 20.000', null, 'ppob', 'customer', null], $view('PPOB-22'));
        $this->assertSame(['Tri', 'Aktivasi Voucher Tri 5 GB', null, 'voucher', 'customer', null], $view('PPOB-23'));
        $this->assertSame(['Canva Premium', 'Canva Pro 1 Bulan', null, 'digital', 'buyer', null], $view('DIGITAL-30'));
        // Modal sama persis dengan Omnisaku. Selisih harga jual hanya berasal dari tarif SakuStok.
        foreach ($items as $item) {
            $this->assertSame($item['unit_cost_idr'], $products->get($item['sku'])?->sellers->sole()->cost ?? $item['unit_cost_idr']);
        }
        $this->assertSame([20600, 20400, 9500], [$products['GAME-1']->price->price, $products['GAME-1']->price->special_price, $products['GAME-3']->price->price]);
        $this->assertSame(['game', 'ppob', 'digital', 'sosmed'], array_column(array_column($this->calls, 'body'), 'type'));
    }

    public function test_version_tracks_the_pages_actually_downloaded_if_the_price_changes_after_the_probe(): void
    {
        $current = $this->items()[0];
        $this->partner(function ($endpoint, $body) use ($current) {
            $item = $body['per_page'] === 1 ? $current : ['unit_cost_idr' => 22000] + $current;

            return $this->catalog($body['type'] === 'game' ? [$item] : []);
        });
        $this->sync();
        $this->assertSame(22000, Product::firstWhere('sku', 'GAME-1')->sellers()->sole()->cost);
        // Sidik awal sama dengan pemeriksaan sebelumnya tetapi berbeda dengan halaman yang disimpan.
        $this->sync();
        $this->assertCount(8, $this->calls);
    }

    public function test_only_the_interrupted_page_is_retried_and_a_changed_version_restarts_its_type(): void
    {
        Sleep::fake();
        $second = 0;
        $this->partner(function ($endpoint, $body) use (&$second) {
            if ($body['type'] !== 'game') {
                return $this->catalog([]);
            }
            $page = $body['page'];
            if ($page === 2 && ++$second <= 2) {
                return $second === 1 ? null : [502, '<html>Bad Gateway</html>'];
            }
            $version = $second === 0 ? 'awal' : 'baru';
            $item = $this->items()[$page - 1];
            if ($version === 'baru') {
                $item['unit_cost_idr'] += 1000;
            }

            return [200, ['data' => [$item], 'meta' => compact('page', 'version') + ['last_page' => 2, 'total' => 2]]];
        });
        $this->sync();
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds()]);
        $pages = array_column(array_column($this->calls, 'body'), 'page');
        $this->assertSame([1, 2, 2, 2, 1, 2, 1, 1, 1], $pages);
        $this->assertSame([21000, 22000], DB::table('catalog_offers')->orderBy('buyer_sku_code')->pluck('cost')->all());
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_an_exhausted_social_page_keeps_every_previous_price_and_the_pending_notification(): void
    {
        Sleep::fake();
        $cost = 20000;
        $this->partner(function ($endpoint, $body) use (&$cost) {
            if ($body['type'] === 'sosmed' && $body['per_page'] === 500 && $cost === 30000) {
                return null;
            }

            return $this->catalog($body['type'] === 'game' ? [['unit_cost_idr' => $cost] + $this->items()[0]] : []);
        });
        $this->sync();
        $before = Product::sole()->price->price;
        $this->notify('catalog.updated', ['version' => 'baru', 'total' => 1])->assertOk();
        $cost = 30000;
        $this->artisan('h2h:sync')->expectsOutputToContain('Katalog sosmed halaman 1 gagal dibaca (koneksi terputus)')->assertFailed();
        Sleep::assertSleptTimes(2);
        $this->assertSame(['game', 'ppob', 'digital', 'sosmed', 'sosmed', 'sosmed'], array_column(array_column(array_slice($this->calls, 4), 'body'), 'type'));
        $this->assertSame(20000, DB::table('catalog_offers')->sole()->cost);
        $this->assertSame(20000, Product::sole()->sellers()->sole()->cost);
        $this->assertSame($before, Product::sole()->price->price);
        $this->assertSame(1, (int) app(PartnerNotifications::class)->summary()->pending);
        $this->assertSame(['success', 'failed'], DB::table('catalog_syncs')->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseCount('transactions', 0);
    }

    public static function terminalCatalogReplies(): array
    {
        return [
            'saklar tutup' => [[503, ['code' => 'h2h_disabled']], true],
            'otorisasi' => [[403, ['code' => 'ip_not_allowed']], true],
            'batas laju' => [[429, ['code' => 'rate_limited']], false],
            'permintaan salah' => [[422, ['code' => 'invalid_request']], false],
            'balasan HTML' => [[200, '<html>Terputus</html>'], false],
            'metadata salah' => [[200, ['data' => [], 'meta' => ['page' => 7]]], false],
            'paket salah' => [[200, ['data' => [['type' => 'game']], 'meta' => ['page' => 1, 'last_page' => 1, 'total' => 1, 'version' => 'v1']]], false],
        ];
    }

    #[DataProvider('terminalCatalogReplies')]
    public function test_a_terminal_catalog_reply_is_not_retried_or_published(array $reply, bool $closed): void
    {
        Sleep::fake();
        $this->partner(fn ($endpoint, $body) => $body['per_page'] === 1 ? $this->catalog([]) : $reply);
        $this->artisan('h2h:sync')->assertFailed();
        Sleep::assertNeverSlept();
        $this->assertSame(['catalog' => 1], $this->endpoints());
        $this->assertSame(! $closed, (bool) DB::table('catalog_syncs')->sole()->accepting);
        $this->assertDatabaseCount('catalog_offers', 0);
    }

    public function test_rate_limit_on_version_check_does_not_trigger_a_full_download(): void
    {
        Sleep::fake();
        $this->partner(fn () => [429, ['code' => 'rate_limited', 'message' => 'rahasia']]);
        $this->artisan('h2h:sync')->expectsOutputToContain('HTTP 429')->assertFailed();
        Sleep::assertNeverSlept();
        Http::assertSentCount(2); // Pemeriksaan saklar dan satu versi.
        $this->assertSame([], $this->calls);
        $this->assertStringNotContainsString('rahasia', DB::table('catalog_syncs')->sole()->message);
    }

    public function test_a_slow_catalog_cannot_overwrite_prices_after_another_process_takes_the_lock(): void
    {
        $next = Cache::lock('catalog:sync', 600);
        $cost = 20000;
        $this->partner(function ($endpoint, $body) use ($next, &$cost) {
            if ($body['type'] === 'sosmed' && $body['per_page'] === 500) {
                if ($cost === 20000) {
                    $this->travel(6)->minutes();
                } else {
                    $this->travel(11)->minutes();
                    $this->assertTrue($next->get());
                }
            }

            return $this->catalog($body['type'] === 'game' ? [['unit_cost_idr' => $cost] + $this->items()[0]] : []);
        });
        $this->sync();
        $cost = 32000;
        $this->artisan('h2h:sync')->expectsOutputToContain('Kunci sinkronisasi berakhir')->assertFailed();
        $this->assertTrue($next->isOwnedByCurrentProcess());
        $next->release();
        $this->assertSame(20000, DB::table('catalog_offers')->sole()->cost);
        $this->assertSame(20000, Product::sole()->sellers()->sole()->cost);
    }

    public function test_an_unchanged_catalog_is_not_processed_again_and_changes_are_applied(): void
    {
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        $this->sync();
        $this->assertCount(4, $this->calls);
        $this->assertSame('Katalog tidak berubah.', DB::table('catalog_syncs')->latest('id')->value('message'));
        $this->assertTrue(TradingMode::ordersEnabled());

        // Tarif yang diubah admin berlaku pada sinkronisasi berikutnya walaupun katalognya sama.
        DB::table('h2h_brand_markups')->update(['basic_bps' => 500]);
        $this->sync();
        $this->assertSame(21000, Product::firstWhere('sku', 'GAME-1')->price->price);

        // Modal, isian dan paket yang hilang mengikuti katalog terbaru. SKU yang sudah ada tidak dibuat ulang.
        $items[0]['unit_cost_idr'] = 22000;
        $items[2]['input_version'] = hash('sha256', 'isian baru');
        $items[2]['fields'][] = $this->field('target_zone', 'Server', self::ZONE);
        unset($items[3]);
        $this->sync();
        $free = Product::with('sellers')->firstWhere('sku', 'GAME-3');
        $this->assertSame([true, 'game_zone', 'Server', $items[2]['input_version']], [$free->needs_zone, $free->zone_profile, $free->zone_label, $free->sellers->sole()->terms['input_version']]);
        $this->assertSame([22000, 23100], [Product::firstWhere('sku', 'GAME-1')->sellers()->sole()->cost, Product::firstWhere('sku', 'GAME-1')->price->price]);
        $this->assertSame('inactive', Product::firstWhere('sku', 'GAME-4')->status);
        $this->assertSame(14, Product::count());
    }

    public function test_tidied_names_reach_existing_skus_unless_an_admin_wrote_their_own(): void
    {
        $items = $this->items();
        $items[0]['name'] = '56 Diamondss (51+5 Bonus)';
        $items[12]['name'] = 'Telkomsel Data 1GB / 3Hari';
        $this->serve($items);
        $this->sync();
        $name = fn (string $sku) => Product::firstWhere('sku', $sku)->only('name', 'brand');
        $this->assertSame(['56 Diamonds (51 + 5 Bonus)', 'Telkomsel Data 1 GB / 3 Hari'], [$name('GAME-1')['name'], $name('PPOB-21')['name']]);
        Product::firstWhere('sku', 'GAME-3')->update(['name' => 'Free Fire Hemat 70']);
        Product::firstWhere('sku', 'GAME-4')->update(['locked' => true]);

        $items[0]['name'] = '56 Diamond';
        $items[2]['name'] = '70 Diamonds';
        $items[3]['name'] = '70 Diamonds';
        $items[5]['product'] = 'Voucher Steam Wallet Code';
        $this->sync();
        $this->assertSame(['name' => '56 Diamond', 'brand' => 'Mobile Legends'], $name('GAME-1'));
        $this->assertSame(['name' => 'Free Fire Hemat 70', 'brand' => 'Free Fire'], $name('GAME-3'));
        $this->assertSame(['name' => '70 Diamond', 'brand' => 'Free Fire'], $name('GAME-4'));
        $this->assertSame(['name' => 'PSN 100.000', 'brand' => 'Steam Wallet'], $name('GAME-6'));
        // Wilayah tetap mengikuti katalog, bukan ditebak ulang dari nama baru.
        $this->assertSame('id', Product::firstWhere('sku', 'GAME-1')->region);
    }

    public function test_bonus_details_follow_the_catalog_without_changing_price_or_identity(): void
    {
        $player = [$this->field('target', 'User ID', self::PLAYER)];
        $zone = [...$player, $this->field('target_zone', 'Zone ID', self::ZONE)];
        $nominal = fn (int $base, int $bonus, string $unit, string $source = 'equivalent') => ['nominal' => ['total' => $base + $bonus, 'base' => $base, 'bonus' => $bonus, 'unit' => $unit, 'source' => $source]];
        $items = [
            $this->item(1, 'game', 'topup-game', 'PUBG Mobile (Global)', '8.100 UC', 'global', 1500000, $player, $nominal(6000, 2100, 'UC')),
            $this->item(2, 'game', 'topup-game', 'Genshin Impact', '300 + 30 Genesis Crystals', null, 70000, $player, ['nominal' => null]),
            $this->item(3, 'game', 'topup-game', 'Zenless Zone Zero (ZZZ)', '300 Monochrome', null, 65000, $player, ['nominal' => null]),
            $this->item(4, 'game', 'topup-game', 'Mobile Legends (Indonesia)', '14 Diamonds', 'id', 3800, $zone, $nominal(14, 0, 'Diamonds')),
            $this->item(5, 'game', 'topup-game', 'Mobile Legends (Malaysia)', '14 Diamonds (13 + 1)', 'my', 3900, $zone, $nominal(14, 0, 'Diamonds')),
        ];
        // Rincian hanya untuk tampilan. Bentuk yang keliru tidak boleh menahan harga paket itu atau katalognya.
        $wrong = [['total' => 70, 'base' => 60, 'bonus' => 20, 'unit' => 'Diamonds', 'source' => 'name'], ['total' => '70', 'base' => '60', 'bonus' => '10', 'unit' => 'Diamonds', 'source' => 'name'],
            ['total' => 70, 'base' => 60, 'bonus' => 10, 'unit' => 'Crystals', 'source' => 'equivalent'], ['total' => 70, 'base' => 60, 'bonus' => 10, 'unit' => 'Diamonds'],
            ['total' => 70, 'base' => 80, 'bonus' => -10, 'unit' => 'Diamonds', 'source' => 'name'], 'salah', []];
        foreach ($wrong as $index => $shape) {
            $items[] = $this->item(10 + $index, 'game', 'topup-game', 'Free Fire', '70 Diamonds', null, 9000 + $index, $player, ['nominal' => $shape]);
        }
        $this->serve($items);
        $this->sync();
        $product = fn (int $id) => Product::with(['price', 'sellers'])->firstWhere('sku', 'GAME-'.$id);
        $this->assertEquals(['total' => 8100, 'base' => 6000, 'bonus' => 2100, 'unit' => 'UC', 'source' => 'equivalent'], $product(1)->nominal);
        $this->assertEquals(['total' => 330, 'base' => 300, 'bonus' => 30, 'unit' => 'Genesis Crystals', 'source' => 'name'], $product(2)->nominal);
        $this->assertNull($product(3)->nominal);
        $this->assertSame([0, 1], [$product(4)->nominal['bonus'], $product(5)->nominal['bonus']]);
        foreach (array_keys($wrong) as $index) {
            $this->assertSame([null, 9000 + $index, 'active'], [$product(10 + $index)->nominal, $product(10 + $index)->sellers->sole()->cost, $product(10 + $index)->status]);
        }

        $this->get('/harga?kategori=game&brand=PUBG%20Mobile')->assertOk()->assertSee(['6.000 + 2.100 bonus', 'Paket setara pada game dan wilayah yang sama.'])->assertDontSee('Omnisaku');
        $this->get('/harga?kategori=game&brand=Zenless%20Zone%20Zero')->assertOk()->assertSee('300 Monochrome')->assertDontSee('330');
        $this->get('/harga?kategori=game&brand=Mobile%20Legends&region=id')->assertOk()->assertSee('Tanpa bonus');
        $this->assertSame(['GAME-1'], $this->get('/harga?q=pubg%208100')->viewData('products')->pluck('sku')->all());
        $rows = array_column(app(CatalogService::class)->products('production'), null, 'sku');
        $this->assertSame(['total' => 8100, 'base' => 6000, 'bonus' => 2100, 'unit' => 'UC', 'source' => 'equivalent'], $rows['GAME-1']['nominal']);
        $this->assertNull($rows['GAME-3']['nominal']);

        // Nama yang dilengkapi pemasok tetap paket yang sama: SKU, harga, dan status jualnya tidak berubah.
        $before = $product(1);
        $items[0]['name'] = '8.100 UC (6.000 + 2.100 Bonus)';
        $this->sync();
        $after = $product(1);
        $this->assertSame([$before->id, $before->price->price, 'active', false, 12], [$after->id, $after->price->price, $after->status, $after->sellers->sole()->is_blocked, Product::count()]);
        $this->assertSame(['8.100 UC (6.000 + 2.100 Bonus)', 'equivalent'], [$after->name, $after->nominal['source']]);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'seller.package_changed')->count());

        // Rincian yang dicabut pemasok ikut hilang, bukan dipertahankan sebagai tebakan.
        [$items[0]['name'], $items[0]['nominal']] = ['8.100 UC', null];
        $this->sync();
        $this->assertNull($product(1)->nominal);
        $changed = $product(2)->updated_at;
        $this->travel(7)->hours();
        $this->sync();
        $this->assertTrue($changed->equalTo($product(2)->updated_at));
    }

    public function test_development_orders_still_finish_without_reaching_omnisaku(): void
    {
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        $product = Product::create(['sku' => 'DEV-SUCCESS', 'name' => 'Development', 'brand' => 'Development', 'environment' => 'sandbox', 'status' => 'active']);
        $product->price()->create(['tier' => 'public', 'price' => 1000, 'min_margin' => 0]);
        $product->sellers()->create(['supplier' => 'sandbox', 'buyer_sku_code' => 'DEV-SUCCESS', 'cost' => 1000, 'priority' => 1]);
        $calls = count($this->calls);
        $order = app(TransactionService::class)->create($this->member, ['ref_id' => 'DEV-1', 'sku' => 'DEV-SUCCESS', 'destination' => '081234567890'], 'sandbox');
        $this->process($order);
        $this->assertSame(['success', 100000, $calls], [$order->status, app(WalletService::class)->amount($this->member->id), count($this->calls)]);
    }

    public function test_regions_never_mix_and_the_supplier_is_never_named(): void
    {
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        $this->get('/katalog/games/free-fire')->assertOk()->assertViewHas('region', 'lain')->assertSee('Reguler')->assertSee('Malaysia')->assertDontSee('Omnisaku');
        $this->get('/katalog/games/mobile-legends')->assertOk()->assertViewHas('region', 'id')->assertDontSee('Reguler');
        $this->actingAs($this->member);
        $page = $this->get('/beli?layanan=game&brand=Free%20Fire')->assertOk()->assertViewHas('regions', ['lain' => 2, 'my' => 1, 'latam' => 2])->assertSee('Paket reguler Free Fire');
        $this->assertEqualsCanonicalizing(['GAME-3', 'GAME-11'], array_column($page->viewData('products'), 'sku'));
        $page = $this->get('/beli?layanan=game&brand=Free%20Fire&region=my')->assertOk()->assertDontSee('Omnisaku');
        $this->assertSame(['GAME-4'], array_column($page->viewData('products'), 'sku'));
        // Kategori tanpa produk tidak ditawarkan, tetapi tautannya tetap dapat dibuka.
        foreach (['/beli', '/dashboard', '/daftar-harga'] as $path) {
            $this->get($path)->assertOk()->assertSee('digital')->assertDontSee('layanan=social')->assertDontSee('value="social"', false);
        }
        $this->get('/beli?layanan=social')->assertOk()->assertSee('Belum ada produk di kategori ini.');
        $this->get('/beli?layanan=pulsa&brand=Telkomsel')->assertOk()->assertViewHas('regions', [])->assertSee('Nomor HP');
        $this->get('/daftar-harga?kategori=game&brand=Free%20Fire')->assertOk()->assertSee('Reguler (2)')->assertDontSee('Wilayah lain')->assertDontSee('Omnisaku');
    }

    public function test_an_order_repeats_the_catalog_terms_and_keeps_the_serial_number(): void
    {
        $items = $this->items();
        $this->serve($items, fn (string $endpoint, array $body) => [201, $this->answer($body, 'success', 20000, ['sn' => '240087518834'])]);
        $this->sync();
        $order = $this->process($this->order('GAME-1', '123456789', '1234'));
        $this->assertSame(['reference' => $order->attempts()->sole()->supplier_ref_id, 'max_price' => 20000, 'variant_id' => 1, 'sku' => 'GAME-1', 'region' => 'id',
            'input_version' => $items[0]['input_version'], 'target' => '123456789', 'target_zone' => '1234'], end($this->calls)['body']);
        $this->assertSame(['success', 20000, 20600, '240087518834', false], [$order->status, $order->cost, $order->price, $order->memberSn(), $order->needs_review]);
        $this->assertSame(100000 - 20600, app(WalletService::class)->amount($this->member->id));
        $this->assertStringNotContainsStringIgnoringCase('omnisaku', json_encode($order->memberData()));
    }

    public function test_a_closed_partner_refunds_the_first_order_and_stops_the_next_one(): void
    {
        $items = $this->items();
        $this->serve($items, fn () => [503, ['code' => 'h2h_disabled']]);
        $this->sync();
        $order = $this->process($this->order('PPOB-20', '081234567890'), 2);
        $this->assertSame(['failed', 100000], [$order->status, app(WalletService::class)->amount($this->member->id)]);
        $this->assertFalse(TradingMode::ordersEnabled());
        try {
            $this->order('PPOB-20', '081234567890', ref: 'INV-2');
            $this->fail('Saldo tidak boleh dipotong selama Omnisaku menutup pesanan.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
        // Sinkronisasi berikutnya membaca saklar Omnisaku lagi, tanpa membuat pesanan.
        $this->switch = 'h2h_disabled';
        $this->sync();
        $this->assertFalse(TradingMode::ordersEnabled());
        $this->switch = 'not_available';
        $this->sync();
        $this->assertTrue(TradingMode::ordersEnabled());
        $this->assertSame(1, $this->endpoints()['orders']);
    }

    public function test_real_orders_stay_closed_until_the_owner_opens_them(): void
    {
        $items = $this->items();
        $this->serve($items);
        config(['partners.omnisaku.orders' => false]);
        $this->sync();
        $this->assertFalse(TradingMode::ordersEnabled());
        foreach (['1', 'true', null] as $value) {
            config(['partners.omnisaku.orders' => $value]);
            $this->assertFalse(TradingMode::ordersEnabled());
        }
        config(['partners.omnisaku.orders' => false]);
        $this->assertSame('Belum tersedia', app(ServiceReadiness::class)->publicStatus()['services']['Pembelian']);
        $this->get('/katalog')->assertOk()->assertSee('14 produk aktif');
        $this->expectException(H2hException::class);
        $this->order('PPOB-20', '081234567890');
    }

    public function test_a_late_catalog_closes_orders_without_emptying_the_public_pages(): void
    {
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        $this->travel(46)->minutes();
        $this->assertFalse(TradingMode::ordersEnabled());
        $this->assertContains('omnisaku', SupplierRegistry::closed());
        $this->get('/katalog/games/mobile-legends')->assertOk()->assertSee('86 Diamonds');
        $this->assertTrue(CatalogSyncService::due('omnisaku', 10));
        $this->sync();
        $this->assertTrue(TradingMode::ordersEnabled());
        $this->assertFalse(CatalogSyncService::due('omnisaku', 10));
    }

    public function test_a_token_that_arrives_after_success_reaches_the_buyer_once(): void
    {
        $items = $this->items();
        $sn = null;
        $this->serve($items, function (string $endpoint, array $body) use (&$sn) {
            return [200, $this->answer($body, 'success', 20100, ['sn' => $sn, 'variant_id' => 22, 'sku' => 'PPOB-22', 'region' => 'id', 'target' => '12345678901'])];
        });
        $this->sync();
        app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], 'https://1.1.1.1/hook');
        $order = $this->process($this->order('PPOB-22', '12345678901'), 3);
        $this->assertSame(['success', null, false], [$order->status, $order->sn, $order->needs_review]);
        $this->assertStringContainsString('Kode menyusul', $order->message);
        $this->assertSame(1, DB::table('webhook_deliveries')->count());

        // Pembeli yang belum menerima kodenya setelah satu jam perlu dilihat admin.
        $this->travel(61)->minutes();
        app(TransactionProcessor::class)->poll();
        $this->assertTrue($order->refresh()->needs_review);

        $sn = '1234-5678-9012-3456-7890';
        $this->process($order, 3);
        $this->assertSame([$sn, 'Transaksi berhasil.', false], [$order->refresh()->memberSn(), $order->message, $order->needs_review]);
        $this->assertSame(2, DB::table('webhook_deliveries')->distinct()->count('event_id'));
        $this->assertSame(1, $this->endpoints()['orders']);
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
        $this->assertSame(1, (new FinancialReport(['period' => 'week']))->summary()['counts']['verified']);
    }

    public function test_a_late_serial_with_contact_details_is_held_for_two_admins(): void
    {
        $items = $this->items();
        $sn = null;
        $this->serve($items, function (string $endpoint, array $body) use (&$sn) {
            return [200, $this->answer($body, 'success', 20100, ['sn' => $sn, 'variant_id' => 22, 'sku' => 'PPOB-22', 'region' => 'id', 'target' => '12345678901'])];
        });
        $this->sync();
        $order = $this->process($this->order('PPOB-22', '12345678901'));
        $sn = 'Hubungi WA 081234567890 untuk kode';
        $this->process($order, 3);
        $this->assertSame([null, true], [$order->refresh()->memberSn(), $order->needs_review]);
        $this->assertStringNotContainsString('081234567890', json_encode($order->memberData()));
    }

    public static function names(): array
    {
        return [
            'ditemukan' => [[200, ['data' => ['nickname' => 'Pemain Satu']]], 'Pemain Satu', null],
            'tidak ada' => [[422, ['code' => 'account_not_found']], null, '23'],
            'tutup' => [[503, ['code' => 'nickname_unavailable']], null, '22'],
        ];
    }

    #[DataProvider('names')]
    public function test_player_names_are_checked_for_the_chosen_region(array $reply, ?string $name, ?string $reason): void
    {
        $items = $this->items();
        $this->serve($items, fn () => $reply);
        $this->sync();
        $input = ['sku' => 'GAME-1', 'destination' => '123456789', 'zone' => '1234'];
        try {
            $this->assertSame($name, app(CatalogService::class)->checkId($input, 'production')['nickname']);
        } catch (H2hException $error) {
            $this->assertSame($reason, $error->reason);
        }
        $this->assertSame(['variant_id' => 1, 'sku' => 'GAME-1', 'region' => 'id', 'input_version' => $items[0]['input_version'], 'target' => '123456789', 'target_zone' => '1234'],
            end($this->calls)['body']);
        $this->expectExceptionMessage('tidak memiliki cek nama');
        app(CatalogService::class)->checkId(['sku' => 'GAME-3', 'destination' => '123456789'], 'production');
    }

    public function test_previous_suppliers_stop_selling_and_their_skus_can_be_archived_and_restored(): void
    {
        $old = Product::create(['sku' => 'ML86', 'name' => 'Mobile Legends 86 Diamonds', 'brand' => 'MOBILE LEGENDS', 'environment' => 'live', 'status' => 'active', 'needs_zone' => true]);
        $old->price()->create(['tier' => 'public', 'price' => 25000, 'min_margin' => 500]);
        $old->sellers()->create(['supplier' => 'digiflazz', 'buyer_sku_code' => 'ML86', 'cost' => 19000, 'priority' => 1]);
        $archived = Product::create(['sku' => 'LAMA', 'name' => 'Paket lama', 'brand' => 'Free Fire', 'environment' => 'live', 'status' => 'inactive']);
        $archived->sellers()->create(['supplier' => 'digiflazz', 'buyer_sku_code' => 'LAMA', 'cost' => 1000, 'priority' => 1]);
        $archived->delete();
        $this->travel(1)->minute();
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        try {
            $this->order('ML86', '123456789', '1234');
            $this->fail('SKU pemasok lama tidak boleh dijual lagi.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $this->artisan('h2h:archive-supplier omnisaku --force')->assertFailed();
        $this->artisan('h2h:archive-supplier digiflazz')->expectsOutputToContain('1 SKU')->assertSuccessful();
        $this->assertNotSoftDeleted($old);
        $this->artisan('h2h:archive-supplier digiflazz --force')->expectsOutputToContain('1 SKU diarsipkan.')->assertSuccessful();
        $this->assertSoftDeleted($old);
        $this->assertSame(14, Product::count());
        $this->artisan('h2h:archive-supplier digiflazz --restore --force')->expectsOutputToContain('1 SKU dikembalikan.')->assertSuccessful();
        $this->assertNotSoftDeleted($old);
        $this->assertSoftDeleted($archived);
        $this->assertSame(2, DB::table('audit_logs')->whereIn('action', ['catalog.supplier_archived', 'catalog.supplier_restored'])->count());
    }

    public function test_admin_pages_explain_the_single_source(): void
    {
        $items = $this->items();
        $this->serve($items);
        $this->sync();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'two_factor_confirmed_at' => now()]));
        $this->get('/admin')->assertOk()->assertSee('Sumber produk · Omnisaku')->assertSee('14 SKU aktif')->assertDontSee('Saldo Digiflazz');
        $this->get('/admin/katalog')->assertOk()->assertSee('Semua produk · Omnisaku')->assertDontSee('VIP Payment');
        $this->get('/admin/monitoring/produk')->assertOk()->assertSee('Menerima pesanan')->assertDontSee('Digiflazz');
        config(['partners.omnisaku.orders' => false]);
        $this->get('/admin')->assertOk()->assertSee('Pesanan baru masih ditutup di server SakuStok.');
        // Jalur yang ditutup bukan SKU tanpa pemasok. Admin tetap melihat SKU mana yang siap setelah dibuka.
        $page = $this->get('/admin/monitoring/produk')->assertOk()->assertSee('Pembelian sedang ditutup');
        $this->assertSame(['total' => 14, 'ready' => 14, 'blocked' => 0], $page->viewData('totals'));
        $this->get('/admin/monitoring/produk?category=game&brand=Free%20Fire')->assertOk()->assertSee('Pembelian sedang ditutup')->assertDontSee('Jalur pemasok ditutup');
        $names = array_column(app(ServiceReadiness::class)->report()['Pembelian']['checks'], 'reason', 'name');
        $this->assertSame('Pesanan baru masih ditutup di server SakuStok.', $names['Pengaman Omnisaku']);
        $this->assertArrayNotHasKey('Saldo Digiflazz', $names);
    }
}
