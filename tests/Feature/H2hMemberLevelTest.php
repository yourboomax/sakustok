<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CatalogService;
use App\Services\CatalogSyncService;
use App\Services\CredentialService;
use App\Services\H2hException;
use App\Services\H2hPricing;
use App\Services\MemberLevel;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class H2hMemberLevelTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->user = User::factory()->create()->refresh();
        $this->admin = User::factory()->create(['role' => 'admin']);
        Product::where('sku', 'ML86')->firstOrFail()->price()->update(['min_margin' => 0]);
        app(H2hPricing::class)->configure($this->admin, 'MLBB', '3', '2');
        app(CatalogSyncService::class)->run();
    }

    private function order(string $ref, string $channel = 'api', array $extra = []): Transaction
    {
        return app(TransactionService::class)->create($this->user, [
            'sku' => 'ML86', 'destination' => '1234567', 'zone' => '1000', 'ref_id' => $ref, ...$extra,
        ], 'production', $channel);
    }

    private function process(Transaction $order): void
    {
        app(TransactionProcessor::class)->process($order->id);
    }

    public function test_one_production_success_promotes_and_replay_cannot_debit_or_promote_twice(): void
    {
        app(WalletService::class)->creditDeposit($this->user->id, 1, 150000);
        $this->assertSame('basic', $this->user->h2h_level);
        $initial = $this->order('first');
        $this->assertSame(19570, $initial->price);
        $this->assertSame('basic', $this->user->refresh()->h2h_level);
        $this->process($initial);
        $this->assertSame('success', $initial->refresh()->status);
        $this->assertTrue($this->user->refresh()->isSpecial());
        $this->process($initial);
        $this->assertSame($initial->id, $this->order('first')->id);
        $discounted = $this->order('second');
        $this->assertSame('special', $discounted->pricing_level);
        $this->assertSame(19380, $discounted->price);
        $this->assertSame(19000, $discounted->max_cost);
        $this->assertSame(111050, app(WalletService::class)->amount($this->user->id));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'level.api_promoted')->count());
        $this->assertDatabaseCount('transactions', 2);

        $pair = app(CredentialService::class)->issue($this->user, 'production', ['127.0.0.1'], null);
        $stamp = (string) now()->timestamp;
        $response = $this->get('/api/v1/products', [
            'X-API-Key' => $pair['key'], 'X-Timestamp' => $stamp,
            'X-Signature' => hash_hmac('sha256', $stamp.'.', $pair['secret']),
        ])->assertOk();
        $this->assertSame(19380, collect($response->json('data'))->firstWhere('sku', 'ML86')['price']);
        $response->assertDontSee('special_price')->assertDontSee('min_margin')->assertDontSee('markup_bps');
        $this->actingAs($this->user)->get('/daftar-harga')->assertOk()->assertSee('Rp19.380')->assertSee('Rp19.570');
        $this->assertStringContainsString('19380', $this->get(route('client.csv'))->streamedContent());
        Http::assertNothingSent();
    }

    public function test_only_admin_can_restore_after_manual_purchase_even_after_a_delayed_or_new_api_success(): void
    {
        app(WalletService::class)->creditDeposit($this->user->id, 1, 200000);
        $this->process($this->order('activate'));
        $late = $this->order('late');
        $this->actingAs($this->user->refresh())->get('/beli?sku=ML86')->assertOk()->assertSee('confirm_level_loss');
        try {
            $this->order('manual', 'panel');
            $this->fail('Diperlukan persetujuan sebelum perubahan level.');
        } catch (H2hException $e) {
            $this->assertSame('23', $e->reason);
        }
        $this->assertTrue($this->user->refresh()->isSpecial());
        $panel = $this->order('manual', 'panel', ['confirm_level_loss' => '1']);
        $this->assertSame(19570, $panel->price);
        $this->assertSame('revoked', $this->user->refresh()->h2h_level);
        $this->process($late);
        $this->process($this->order('after'));
        $this->assertSame('revoked', $this->user->refresh()->h2h_level);
        $this->assertDatabaseHas('transactions', ['ref_id' => 'after', 'price' => 19570]);
        $path = route('admin.members.restore-special', $this->user);
        $data = ['reason' => 'Verifikasi pemilik selesai', 'password' => 'password'];
        $this->post($path, $data)->assertForbidden();
        $this->actingAs($this->admin)->post($path, ['password' => 'password'])->assertSessionHasErrors('reason');
        $this->post($path, $data)->assertSessionHas('notice');
        $this->assertTrue($this->user->refresh()->isSpecial());
        $this->assertSame($panel->id, $this->order('manual', 'panel')->id);
        $this->assertTrue($this->user->refresh()->isSpecial());
        $this->assertDatabaseHas('audit_logs', ['action' => 'level.admin_restored', 'actor_id' => $this->admin->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'level.manual_revoked')->count());
    }

    public function test_no_balance_rejects_manual_without_losing_level_and_sandbox_does_not_promote(): void
    {
        $test = app(TransactionService::class)->create($this->user, [
            'ref_id' => 'sandbox', 'sku' => 'TEST-SUCCESS', 'destination' => '123456',
        ], 'sandbox');
        $this->process($test);
        $this->assertSame('basic', $this->user->refresh()->h2h_level);
        $this->assertDatabaseCount('balance_mutations', 0);
        app(WalletService::class)->creditDeposit($this->user->id, 1, 19570);
        $this->process($this->order('activate'));
        try {
            $this->order('unfunded', 'panel', ['confirm_level_loss' => true]);
            $this->fail('Saldo kosong.');
        } catch (H2hException $e) {
            $this->assertSame('20', $e->reason);
        }
        $this->assertTrue($this->user->refresh()->isSpecial());
        $this->assertDatabaseMissing('transactions', ['ref_id' => 'unfunded']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'level.manual_revoked']);
    }

    private function failSupplier(): void
    {
        $this->app->instance(SupplierDriver::class, new class extends MockDriver
        {
            public function transact(array $request): array
            {
                return [...$request, 'status' => 'Gagal', 'rc' => '02'];
            }
        });
    }

    private function processUntilRefunded(Transaction $order): void
    {
        $this->process($order);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNotNull(app(TransactionProcessor::class)->failoverReady($order->id));
        // Kode 02 memicu job berikutnya untuk mencari seller cadangan sebelum refund.
        $this->process($order);
        $this->assertSame('failed', $order->fresh()->status);
    }

    public function test_an_unfinished_or_refunded_order_cannot_grant_special_even_with_a_stale_model(): void
    {
        $this->failSupplier();
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->user->id, 1, 100000);
        $pending = $this->order('no-grant');
        DB::transaction(fn () => MemberLevel::transition($pending, manual: false));
        $this->assertSame('basic', $this->user->refresh()->h2h_level);
        $this->processUntilRefunded($pending);
        $this->assertSame(100000, $wallet->amount($this->user->id));
        DB::transaction(fn () => MemberLevel::transition($pending, manual: false));
        $this->assertSame('basic', $this->user->refresh()->h2h_level);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'level.api_promoted']);
    }

    public function test_only_an_accepted_panel_purchase_revokes_even_when_the_supplier_later_refunds(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->user->id, 1, 100000);
        $this->process($this->order('promote'));
        $this->assertTrue($this->user->fresh()->isSpecial());
        // Layar yang dibuka sebelum transaksi API selesai tidak boleh mencabut tanpa persetujuan.
        try {
            $this->order('stale-panel', 'panel', ['max_price' => 19570]);
            $this->fail('Pesanan lama harus meminta konfirmasi baru.');
        } catch (H2hException $e) {
            $this->assertSame('23', $e->reason);
        }
        $this->assertDatabaseMissing('transactions', ['ref_id' => 'stale-panel']);
        $this->assertTrue($this->user->fresh()->isSpecial());
        $this->failSupplier();
        $panel = $this->order('panel-refund', 'panel', ['max_price' => 19570, 'confirm_level_loss' => '1']);
        $this->assertSame('revoked', $this->user->fresh()->h2h_level);
        $this->processUntilRefunded($panel);
        $this->assertSame(80430, $wallet->amount($this->user->id));
        $this->assertSame('revoked', $this->user->fresh()->h2h_level);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'level.manual_revoked')->count());
    }

    public function test_rates_use_exact_rupiah_minimum_and_safe_seller_ceiling(): void
    {
        $this->assertSame(10202, H2hPricing::price(10001, 0, 200));
        $this->assertSame(10500, H2hPricing::price(10000, 500, 200));
        $this->assertSame(10000, H2hPricing::ceiling(10200, 0, 200));
        $this->assertSame(225, H2hPricing::points('2,25'));
        $this->assertDatabaseHas('h2h_brand_markups', ['environment' => 'live', 'brand' => 'mobile legends', 'basic_bps' => 300, 'special_bps' => 200]);
        $this->assertDatabaseHas('catalog_changes', ['price' => 19570, 'special_price' => 19380]);
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->update(['cost' => 19001]);
        $this->assertSame('inactive', app(CatalogService::class)->products('production', ['sku' => 'ML86', 'special' => true])[0]['status']);
        $this->actingAs($this->admin)->post(route('admin.pricing.brand'), [
            'brand' => 'Mobile Legends', 'basic' => '4', 'special' => '2.25', 'password' => 'password',
        ])->assertSessionHas('notice');
        $this->assertDatabaseHas('h2h_brand_markups', ['environment' => 'mock', 'special_bps' => 225]);
        $this->expectException(H2hException::class);
        app(H2hPricing::class)->configure($this->admin, 'Mobile Legends', '1', '2');
    }
}
