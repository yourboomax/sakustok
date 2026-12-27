<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\AdminReconciliationService;
use App\Services\Deposits\DepositActivationService;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDriver;
use App\Services\FraudMonitor;
use App\Services\H2hException;
use App\Services\ServiceReadiness;
use App\Services\TradingMode;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ServiceReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(now()->setTime(8, 0));
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false,
            'h2h.username' => 'hidden-test', 'h2h.key' => 'hidden-test', 'h2h.callback_secret' => 'hidden-test',
            'h2h.tripay.live' => true, 'h2h.tripay.merchant' => 'hidden-test',
            'h2h.tripay.key' => 'hidden-test', 'h2h.tripay.private_key' => 'hidden-test',
        ]);
        $this->activateDeposits();
    }

    private function invoice(User $member): Deposit
    {
        return Deposit::create([
            'user_id' => $member->id, 'merchant_ref' => 'hidden-invoice', 'gateway_ref' => 'hidden-test',
            'method' => 'QRIS', 'amount' => 50000, 'fee' => 0, 'status' => 'unpaid',
            'environment' => 'live', 'expired_at' => now()->addHour(),
        ]);
    }

    public function test_deposit_opening_is_independent_of_order_credentials_and_history(): void
    {
        config(['h2h.username' => null, 'h2h.key' => null, 'h2h.callback_secret' => null]);
        $member = User::factory()->create();
        $this->assertFalse(TradingMode::ordersEnabled());
        $this->assertTrue(app(DepositActivationService::class)->status()['enabled']);
        $this->assertSame('Belum terverifikasi', app(ServiceReadiness::class)->report()['Deposit']['state']);
        $this->get('/status')->assertOk()->assertViewHas('services', [
            'Pembelian' => 'Belum tersedia', 'Deposit' => 'Belum terverifikasi',
        ]);
        $this->get('/faq')->assertOk()->assertSee('Kesiapan deposit belum terverifikasi')->assertDontSee('Deposit siap.');
        $this->actingAs($member)->get('/deposit')->assertOk()->assertViewHas('depositsEnabled', true);
        Http::assertNothingSent();
        $this->assertDatabaseMissing('settings', ['key' => 'trading_mode']);
        Http::fake([
            'https://tripay.co.id/api/merchant/fee-calculator*' => Http::response(['success' => true, 'data' => [
                ['code' => 'QRIS', 'total_fee' => ['merchant' => 350, 'customer' => 0]],
            ]]),
            'https://tripay.co.id/api/transaction/create' => Http::response([], 503),
        ]);
        $this->confirmDeposit(['method' => 'QRIS', 'amount' => 50000])->assertSessionHasErrors('h2h');
        Http::assertSentCount(2);
        $this->assertTrue(Deposit::sole()->needs_review);
    }

    public function test_unusable_payment_configuration_closes_every_entry_point_even_with_a_warm_cache(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $activation = app(DepositActivationService::class);
        $this->get('/status')->assertOk()->assertViewHas('services', fn ($s) => $s['Deposit'] === 'Belum terverifikasi');
        foreach ([
            ['h2h.testing', true], ['h2h.tripay.live', false],
            ['h2h.tripay.key', ''], ['h2h.tripay.merchant', ' merchant'],
            ['h2h.tripay.key', "fake\tkey"], ['h2h.tripay.private_key', 'fake key'],
            ['h2h.tripay.private_key', null],
        ] as [$key, $value]) {
            $member = User::factory()->create();
            $original = config($key);
            config([$key => $value]);
            $this->assertFalse($activation->status()['gateway_ready'], $key);
            $this->assertFalse($activation->status()['enabled']);
            $this->assertSame('Terhambat', app(ServiceReadiness::class)->report()['Deposit']['state']);
            $this->get('/status')->assertOk()->assertViewHas('services', fn ($s) => $s['Deposit'] === 'Belum tersedia');
            $this->get('/faq')->assertOk()->assertSee('Deposit belum tersedia.');
            $this->actingAs($member)->get('/deposit')->assertOk()->assertViewHas('depositsEnabled', false);
            $this->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->assertRedirect()->assertSessionHasErrors('h2h');
            try {
                $activation->set($admin, true, 'Uji konfigurasi');
                $this->fail('Aktivasi seharusnya ditolak.');
            } catch (H2hException $exception) {
                $this->assertSame('99', $exception->reason);
            }
            config([$key => $original]);
        }
        $methods = config('h2h.tripay.methods');
        config(['h2h.tripay.methods' => [' QRIS' => 'QRIS', 'BRIVA' => ' ']]);
        $this->assertTrue($activation->status()['gateway_ready']);
        $this->assertFalse($activation->status()['enabled']);
        $this->get('/status')->assertViewHas('services', fn ($s) => $s['Deposit'] === 'Belum tersedia');
        config(['h2h.tripay.methods' => $methods]);
        DB::table('settings')->insert(['key' => 'trading_mode', 'value' => 'testing']);
        $this->assertFalse(TradingMode::depositsEnabled());
        $this->get('/status')->assertViewHas('services', fn ($s) => $s['Deposit'] === 'Belum tersedia');
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'deposit.activated']);
        Http::assertNothingSent();
    }

    public function test_public_status_with_no_evidence_never_scans_or_contacts_providers(): void
    {
        $this->mock(FraudMonitor::class)->shouldNotReceive('scan');
        $page = $this->get('/status')->assertOk()->assertSee('Status layanan')
            ->assertSee('Pembelian')->assertSee('Terhambat')->assertSee('Deposit')->assertSee('Belum terverifikasi');
        $this->assertSame(['Pembelian' => 'Terhambat', 'Deposit' => 'Belum terverifikasi'], $page->viewData('services'));
        $this->assertDatabaseMissing('settings', ['key' => 'monitor_last_scan']);
        $this->assertDatabaseMissing('settings', ['key' => 'trading_mode']);
        $this->assertDatabaseCount('fraud_alerts', 0);
        $this->assertDatabaseCount('reconciliations', 0);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_faq_home_and_status_use_one_public_snapshot_and_fail_closed_with_invalid_mode(): void
    {
        $this->partialMock(ServiceReadiness::class)->shouldReceive('report')->twice()->andReturn([
            'Pembelian' => ['state' => 'Terhambat'], 'Deposit' => ['state' => 'Belum terverifikasi'],
        ], [
            'Pembelian' => ['state' => 'Siap'], 'Deposit' => ['state' => 'Siap'],
        ]);
        $this->get('/status')->assertOk()->assertSee('Terhambat');
        foreach (['/faq', '/'] as $url) {
            $this->get($url)->assertOk()->assertSee('Pembelian sedang terhambat.')
                ->assertSee('Kesiapan deposit belum terverifikasi')->assertDontSee('Deposit siap.');
        }
        $this->travel(31)->seconds();
        $this->get('/faq')->assertOk()->assertSee('Deposit siap.');
        $this->get('/status')->assertViewHas('services', ['Pembelian' => 'Siap', 'Deposit' => 'Siap']);
        config(['h2h.driver' => 'invalid']);
        foreach (['/faq', '/'] as $url) {
            $this->get($url)->assertOk()->assertSee('Pembelian belum tersedia.')->assertSee('Deposit belum tersedia.')
                ->assertDontSee('hidden-test')->assertDontSee('Deposit siap.');
        }
        Http::assertNothingSent();
    }

    public function test_public_cache_is_short_lived_and_never_contains_admin_or_personal_data(): void
    {
        $private = 'internal-only-123';
        $member = User::factory()->create();
        $this->invoice($member);
        $this->partialMock(ServiceReadiness::class)->shouldReceive('report')->twice()->andReturn([
            'Pembelian' => ['state' => 'Siap', 'checks' => [['reason' => $member->email, 'action' => $private]]],
            'Deposit' => ['state' => 'Siap'],
            'Internal' => ['state' => $private],
        ], [
            'Pembelian' => ['state' => 'Terhambat', 'checks' => [['reason' => $private]]],
            'Deposit' => ['state' => $private],
        ]);
        $ready = ['Pembelian' => 'Siap', 'Deposit' => 'Siap'];
        $page = $this->get('/status')->assertOk()->assertViewHas('services', $ready);
        $asOf = $page->viewData('asOf');
        $this->assertSame(['services' => $ready, 'asOf' => $asOf], cache('status.public.v2.1.1.unset.0'));
        $this->travel(29)->seconds();
        $again = $this->actingAs($member)->get('/status?detail=1')->assertOk()
            ->assertViewHas('asOf', $asOf)->assertViewHas('services', $ready);
        $this->travel(2)->seconds();
        $changed = $this->get('/status')->assertOk()->assertDontSee($asOf)->assertViewHas('services', [
            'Pembelian' => 'Terhambat', 'Deposit' => 'Belum terverifikasi',
        ]);
        foreach ([$page, $again, $changed] as $response) {
            foreach ([$private, $member->email, 'hidden-test', 'hidden-invoice', 'Digiflazz', 'TriPay',
                '/admin', '/api/v1', 'callback', 'monitor_last_scan', 'supplier_balance', 'checks'] as $term) {
                $response->assertDontSee($term);
            }
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_public_cache_does_not_reuse_live_results_when_mode_or_activation_changes(): void
    {
        $this->partialMock(ServiceReadiness::class)->shouldReceive('report')->twice()->andReturn([
            'Pembelian' => ['state' => 'Siap'], 'Deposit' => ['state' => 'Siap'],
        ]);
        $this->get('/status')->assertOk()->assertViewHas('services', ['Pembelian' => 'Siap', 'Deposit' => 'Siap']);
        DB::table('settings')->where('key', 'deposits_activation')->update(['value' => 'off']);
        $this->get('/status')->assertOk()->assertViewHas('services', ['Pembelian' => 'Siap', 'Deposit' => 'Belum tersedia']);
        foreach (['mock', 'digiflazz', 'invalid'] as $driver) {
            config(['h2h.driver' => $driver, 'h2h.testing' => true]);
            $this->get('/status')->assertOk()->assertViewHas('services', [
                'Pembelian' => 'Belum tersedia', 'Deposit' => 'Belum tersedia',
            ])->assertDontSee('Siap')->assertDontSee('mock')->assertDontSee('testing');
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_warm_public_cache_follows_disabling_all_and_restoring_one_deposit_method(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $methods = app(DepositMethods::class);
        $disabled = array_fill_keys(array_keys(DepositMethods::configured()), 'off');
        $available = ['Pembelian' => 'Terhambat', 'Deposit' => 'Belum terverifikasi'];
        $closed = ['Pembelian' => 'Terhambat', 'Deposit' => 'Belum tersedia'];

        $asOf = $this->get('/status')->assertOk()->assertViewHas('services', $available)->viewData('asOf');
        $this->assertSame($available, cache('status.public.v2.1.1.unset.0')['services']);
        $this->travel(5)->seconds();
        $methods->update($admin, $disabled);
        $this->get('/status')->assertOk()->assertViewHas('services', $closed)->assertDontSee($asOf);
        $this->assertSame($closed, cache('status.public.v2.1.0.unset.0')['services']);
        $this->travel(5)->seconds();
        $methods->update($admin, ['BRIVA' => 'on'] + $disabled);
        $this->get('/status')->assertOk()->assertViewHas('services', $available)->assertViewHas('asOf', $asOf);
        $this->travel(21)->seconds();
        $this->get('/status')->assertOk()->assertViewHas('services', $available)->assertDontSee($asOf);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_inspection_shows_cases_without_financial_writes_or_secrets(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        $invoice = $this->invoice($user);
        DB::table('balances')->updateOrInsert(['user_id' => $user->id], ['amount' => 1]);
        $this->actingAs($admin)->get('/admin/monitoring')->assertOk()
            ->assertSee('Deposit #'.$invoice->id)->assertSee('Belum dibayar')->assertSee('Akun #'.$user->id)
            ->assertSee('Selisih saldo dan mutasi')->assertSee('Belum terverifikasi')
            ->assertDontSee('hidden-test')->assertDontSee('hidden-invoice')->assertDontSee($user->email);
        $this->assertDatabaseMissing('settings', ['key' => 'trading_mode']);
        $this->assertDatabaseCount('reconciliations', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertDatabaseHas('balances', ['user_id' => $user->id, 'amount' => 1]);
        $this->assertSame('unpaid', $invoice->refresh()->status);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_purchase_needs_recent_catalog_workers_and_eligible_mapping_but_not_tripay(): void
    {
        config(['h2h.driver' => 'mock', 'h2h.tripay.live' => false, 'queue.default' => 'database']);
        $this->seed();
        $user = User::factory()->create();
        app(WalletService::class)->creditDeposit($user->id, 1, 20000);
        $order = app(TransactionService::class)->create($user, ['ref_id' => 'SYNTHETIC', 'sku' => 'FF70', 'destination' => '123456']);
        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame('success', $order->refresh()->status);

        // Replikasi bukti produksi dalam SQLite tanpa menghubungi penyedia.
        config(['h2h.driver' => 'digiflazz']);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $order->update(['environment' => 'live']);
        DB::table('products')->where('id', $order->product_id)->update(['environment' => 'live']);
        $mapping = DB::table('supplier_products')->where('product_id', $order->product_id);
        $mapping->update(['supplier' => 'digiflazz']);
        app(AdminReconciliationService::class)->record(now('Asia/Jakarta')->subDay()->toDateString(), User::factory()->create(['role' => 'admin']), 0);
        app(FraudMonitor::class)->scan();
        $service = app(ServiceReadiness::class);
        $this->assertSame('Belum terverifikasi', $service->report()['Pembelian']['state']);
        DB::table('catalog_syncs')->insert(['environment' => 'live', 'source' => 'digiflazz', 'status' => 'success', 'received' => 1, 'updated_at' => now()]);
        foreach (['poll', 'handler.transactions', 'handler.poller'] as $key) {
            cache()->put('operations.'.$key, now()->timestamp);
        }
        $snapshot = ['environment' => 'live', 'as_of' => now('Asia/Jakarta')->format('d/m/Y H:i')];
        DB::table('settings')->insert(['key' => 'supplier_balance', 'value' => json_encode($snapshot + ['amount' => 0])]);
        $this->assertSame('Terhambat', $service->report()['Pembelian']['state']);
        DB::table('settings')->where('key', 'supplier_balance')->update(['value' => json_encode($snapshot + ['amount' => 100000])]);
        $this->assertSame('Siap', $service->report()['Pembelian']['state']);
        $this->get('/status')->assertOk()->assertViewHas('services', ['Pembelian' => 'Siap', 'Deposit' => 'Belum tersedia'])
            ->assertDontSee('Digiflazz')->assertDontSee('100000');
        $this->assertSame('Terhambat', $service->report()['Deposit']['state']);
        config(['queue.default' => 'sync']);
        $this->assertSame('Terhambat', $service->report()['Pembelian']['state']);
        config(['queue.default' => 'database']);
        DB::table('catalog_syncs')->update(['updated_at' => now()->subHours(2)]);
        $this->assertSame('Belum terverifikasi', $service->report()['Pembelian']['state']);
        $mapping->update(['is_blocked' => true]);
        $this->assertSame('Terhambat', $service->report()['Pembelian']['state']);
        $this->get('/status')->assertOk()->assertViewHas('services', fn ($states) => $states['Pembelian'] === 'Terhambat');
        $this->get('/faq')->assertOk()->assertSee('Pembelian sedang terhambat.')->assertDontSee('Pembelian siap.');
        Http::assertNothingSent();
    }

    public function test_deposit_evidence_expires_independently_of_purchase_and_reconciliation_blocks_both(): void
    {
        $service = app(ServiceReadiness::class);
        $user = User::factory()->create();
        $day = now('Asia/Jakarta')->subDay()->toDateString();
        $reconciliation = app(AdminReconciliationService::class);
        $reconciliation->record($day, User::factory()->create(['role' => 'admin']), 0);
        $reconciliation->record($day);
        $this->assertDatabaseHas('reconciliations', ['day' => $day, 'reported' => 0, 'expected' => 0]);
        $this->assertSame('Belum terverifikasi', $service->report()['Deposit']['state']);
        $deposit = $this->invoice($user);
        $deposit->update(['invoice_mac' => app(TripayDriver::class)->invoiceMac($deposit)]);
        app(DepositService::class)->callback([
            'fee_merchant' => 0, 'total_fee' => 0, 'is_closed_payment' => 1,
            'merchant_ref' => $deposit->merchant_ref, 'reference' => $deposit->gateway_ref,
            'payment_method_code' => 'QRIS', 'total_amount' => 50000, 'fee_customer' => 0,
            'amount_received' => 50000, 'status' => 'PAID', 'paid_at' => now()->timestamp,
        ]);
        app(FraudMonitor::class)->scan();
        cache()->put('operations.expire', now()->timestamp);
        $report = $service->report();
        $this->assertSame('Siap', $report['Deposit']['state']);
        $this->assertSame('Terhambat', $report['Pembelian']['state']);
        $this->get('/status')->assertOk()->assertViewHas('services', ['Pembelian' => 'Terhambat', 'Deposit' => 'Siap'])
            ->assertDontSee('hidden-invoice')->assertDontSee('hidden-test')->assertDontSee($user->email);
        $this->get('/faq')->assertOk()->assertSee('Deposit siap.')->assertSee('Pembelian sedang terhambat.')->assertDontSee('hidden-test');
        $this->actingAs($user)->get('/deposit')->assertOk()->assertSee('Deposit siap.');
        $this->get('/beli')->assertOk()->assertSee('Pembelian sedang terhambat.');
        $this->travel(11)->minutes();
        $this->assertSame('Belum terverifikasi', $service->report()['Deposit']['state']);
        DB::table('balances')->where('user_id', $user->id)->update(['amount' => 49999]);
        $reconciliation->record($day);
        $this->assertDatabaseHas('reconciliations', ['wallet_mismatches' => 1, 'reported' => 0]);
        $this->assertSame('Terhambat', $service->report()['Deposit']['state']);
        $this->assertDatabaseCount('balance_mutations', 1);
    }
}
