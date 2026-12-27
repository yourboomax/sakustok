<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\Deposit;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Deposits\DepositService;
use App\Services\H2hException;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\TradingMode;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MemberFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
    }

    public function test_public_catalog_shows_only_sellable_products_without_cost_or_price(): void
    {
        $this->get('/produk')->assertOk()->assertSee('Mobile Legends')->assertSee('Telkomsel')
            ->assertSee('brand=Mobile%20Legends', false)->assertDontSee('86 Diamonds')
            ->assertDontSee('DEMO-ML86')->assertDontSee('19.500')->assertDontSee('DEV-SUCCESS');
        $this->assertSame(2, $this->publicCatalogTotal('Mobile Legends'));
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->update(['is_blocked' => true]);
        $this->assertSame(1, $this->publicCatalogTotal('Mobile Legends'));
        Product::where('sku', 'ML172')->firstOrFail()->sellers()->update(['is_blocked' => true]);
        $this->assertSame(0, $this->publicCatalogTotal('Mobile Legends'));
        $this->get('/produk')->assertDontSee('Mobile Legends');
    }

    public function test_home_panel_deposit_purchase_and_api_settings(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $user = User::factory()->create();
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('Beli produk')->assertSee('Mutasi saldo')->assertSee('Laporan transaksi')->assertSee('Transaksi terakhir');
        $this->get('/beli?layanan=pulsa')->assertOk()->assertViewHas('initialCategory', 'pulsa');
        $this->get('/beli?sku=ML86')->assertOk()->assertViewHas('initialBrand', 'Mobile Legends')->assertViewHas('initialCategory', 'game')
            ->assertSee('86 Diamonds')->assertSee('172 Diamonds')->assertDontSee('70 Diamonds')->assertDontSee('Pulsa 10.000');
        $this->get('/beli?layanan=game')->assertOk()->assertSee('Free Fire')->assertDontSee('86 Diamonds')->assertDontSee('name="destination"', false);
        $this->get('/beli?layanan=game&brand=Free%20Fire')->assertOk()->assertViewHas('initialBrand', 'Free Fire')->assertSee('70 Diamonds')->assertDontSee('86 Diamonds');
        $this->get('/beli?layanan=pulsa&brand=Free%20Fire')->assertOk()->assertViewHas('initialBrand', '')->assertDontSee('70 Diamonds');
        $this->get('/deposit')->assertOk()->assertSee('Top-up saldo')
            ->assertDontSee('Langkah-langkah deposit')->assertDontSee('name="method"', false);
        $this->post('/deposit', ['method' => 'QRIS', 'amount' => 100000])->assertSessionHasErrors('h2h');
        $this->activateDeposits();
        $this->get('/deposit')->assertOk()->assertSee('Virtual Account')->assertSee('name="method"', false);
        $this->post('/deposit', ['method' => 'QRIS', 'amount' => 500])->assertSessionHasErrors('amount');
        $this->confirmDeposit(['method' => 'QRIS', 'amount' => 100000])->assertRedirect(route('deposits.show', Deposit::sole()));
        $this->get('/deposit/riwayat')->assertOk()->assertSee('Rp100.000')->assertSee('Dibayar');
        $this->post('/order', ['sku' => 'ML86', 'destination' => '001234', 'zone' => '1200', 'max_price' => 19500, 'ref_id' => 'WEB-001'])->assertRedirect('/riwayat');
        $this->assertSame('success', Transaction::firstOrFail()->status);
        $this->get('/dashboard')->assertOk()->assertSee('Rp80.500')->assertSee('86 Diamonds');
        $this->get('/riwayat')->assertOk()->assertSee('WEB-001')->assertSee('Berhasil');
        $this->get('/riwayat?status=failed')->assertOk()->assertDontSee('WEB-001');
        $this->get('/riwayat?q=WEB-001&from=2000-01-01')->assertOk()->assertSee('WEB-001');
        $csv = $this->get('/riwayat/unduh')->assertOk()->streamedContent();
        $this->assertStringContainsString('WEB-001', $csv);
        $this->assertStringNotContainsString('cost', $csv);
        $this->get('/mutasi')->assertOk()->assertSee('Pembelian')->assertSee('Rp80.500');
        $this->get('/mutasi?type=deposit')->assertOk()->assertDontSee('Pembelian</span>', false);
        $this->get('/daftar-harga?kategori=pulsa')->assertOk()->assertSee('Pulsa 10.000')->assertDontSee('86 Diamonds');
        $this->get('/daftar-harga?q=172')->assertOk()->assertSee('172 Diamonds')->assertDontSee('86 Diamonds')->assertSee('1 produk ditemukan');
        $this->get('/daftar-harga?q=%25')->assertOk()->assertSee('0 produk ditemukan');
        $this->get('/laporan?periode=7d')->assertOk()->assertSee('Mobile Legends')->assertSee('Rp19.500');
        $this->get('/riwayat?status=bukan')->assertSessionHasErrors('status');
        $this->get('/integrasi')->assertOk()->assertSee('Development');
        $this->post('/integrasi', ['password' => 'password', 'mode' => 'production'])->assertSessionHasErrors('ip_whitelist');
        $issued = $this->post('/integrasi', ['password' => 'password', 'mode' => 'sandbox'])
            ->assertOk()->assertSee('Simpan secret sekarang')->assertSee('data-sensitive', false)
            ->assertSee(ApiCredential::firstOrFail()->secret)->viewData('issued');
        $this->get('/integrasi')->assertOk()->assertSee('Buat ulang API key Development')
            ->assertSee('Buat API key Production')->assertDontSee('data-sensitive', false)
            ->assertDontSee($issued['key'])->assertDontSee($issued['secret']);
        Http::assertNothingSent();
    }

    public function test_unpaid_deposit_can_be_reopened_only_by_its_owner_before_expiry(): void
    {
        $user = User::factory()->create();
        $base = ['user_id' => $user->id, 'environment' => TradingMode::guard(), 'method' => 'QRIS', 'amount' => 50000,
            'fee' => 1000, 'expired_at' => now()->addHour(), 'checkout_url' => 'https://tripay.co.id/checkout/ABC'];
        $mine = Deposit::create([...$base, 'merchant_ref' => 'INV-OPEN', 'gateway_ref' => 'REF-OPEN']);
        $paid = Deposit::create([...$base, 'merchant_ref' => 'INV-PAID', 'gateway_ref' => 'REF-PAID', 'status' => 'paid']);
        $late = Deposit::create([...$base, 'merchant_ref' => 'INV-LATE', 'gateway_ref' => 'REF-LATE', 'expired_at' => now()->subMinute()]);
        $review = Deposit::create([...$base, 'merchant_ref' => 'INV-REVIEW', 'gateway_ref' => 'REF-REVIEW', 'needs_review' => true]);
        $otherMode = Deposit::create([...$base, 'merchant_ref' => 'INV-MODE', 'gateway_ref' => 'REF-MODE', 'environment' => 'live']);
        $foreign = Deposit::create(['user_id' => User::factory()->create()->id, 'environment' => TradingMode::guard(),
            'method' => 'QRIS', 'amount' => 50000, 'fee' => 0, 'expired_at' => now()->addHour(),
            'merchant_ref' => 'INV-FOREIGN', 'gateway_ref' => 'REF-FOREIGN', 'checkout_url' => 'https://tripay.co.id/checkout/XYZ']);
        $unsafe = Deposit::create([...$base, 'merchant_ref' => 'INV-UNSAFE', 'gateway_ref' => 'REF-UNSAFE', 'checkout_url' => 'https://evil.example/checkout']);

        $this->get(route('deposits.continue', $mine))->assertRedirect('/login');
        $this->actingAs($user)->get('/deposit/riwayat')->assertOk()
            ->assertSee(route('deposits.continue', $mine), false)
            ->assertDontSee(route('deposits.continue', $paid), false)
            ->assertDontSee(route('deposits.continue', $late), false)
            ->assertDontSee(route('deposits.continue', $review), false)
            ->assertDontSee(route('deposits.continue', $otherMode), false)
            ->assertDontSee(route('deposits.continue', $unsafe), false);
        $this->get(route('deposits.continue', $mine))->assertRedirect(route('deposits.show', $mine));
        foreach ([$paid, $late, $review, $otherMode, $foreign, $unsafe] as $deposit) {
            $response = $this->get(route('deposits.continue', $deposit))->assertRedirect()->assertSessionHasErrors('h2h');
            $this->assertStringNotContainsString('tripay.co.id', (string) $response->headers->get('Location'));
        }
        $this->get(route('deposits.continue', 999999))->assertNotFound();
        $frozen = User::factory()->create(['status' => 'frozen']);
        $this->actingAs($frozen)->get(route('deposits.continue', $mine))->assertRedirect()->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas('deposits', ['id' => $mine->id, 'status' => 'unpaid']);
    }

    public function test_mock_mode_disables_member_orders_and_deposits_outside_unit_tests(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => true, 'h2h.username' => null, 'h2h.key' => null, 'h2h.callback_secret' => null]);
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => 'testing']);
        $user = User::factory()->create();
        $this->actingAs($user)->get('/beli')->assertOk()->assertSee('Pembelian belum tersedia')
            ->assertDontSee('Mode demo')->assertDontSee('DEMO-ML86');
        $this->get('/deposit')->assertOk()->assertSee('Deposit belum tersedia')->assertDontSee('name="method"', false);
        $this->get('/dashboard')->assertOk()->assertSee('Belum ada produk')->assertSee('Deposit belum tersedia.')->assertSee('Pembelian belum tersedia.');
        try {
            app(TransactionService::class)->create($user, [
                'ref_id' => 'LOCAL-FAIL-1', 'sku' => 'ML86', 'destination' => '123456', 'max_price' => 19500,
            ], 'production', 'panel');
            $this->fail('Pembelian harus ditolak saat driver mock tidak sedang diuji.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        $this->actingAs($user)->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])
            ->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    public function test_verified_live_mode_rejects_demo_deposit_before_creating_it(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.tripay.live' => false]);
        $this->actingAs(User::factory()->create())->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->assertSessionHasErrors('h2h');
        Http::assertNothingSent();
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_unverified_or_frozen_member_cannot_fund(): void
    {
        $input = ['method' => 'QRIS', 'amount' => 100000];
        $this->actingAs(User::factory()->unverified()->create())->post('/deposit', $input)->assertRedirect(route('verification.notice'));
        $this->actingAs(User::factory()->create(['status' => 'frozen']))->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_tripay_callback_signature_idempotency_and_late_payment(): void
    {
        config(['h2h.tripay.private_key' => 'unit-test-secret']);
        $user = User::factory()->create();
        $payload = ['merchant_ref' => 'INV-A', 'reference' => 'REF-A', 'payment_method_code' => 'QRIS', 'total_amount' => 51000, 'fee_merchant' => 0, 'total_fee' => 1000, 'fee_customer' => 1000, 'amount_received' => 50000, 'is_closed_payment' => 1, 'paid_at' => now()->timestamp, 'status' => 'PAID'];
        $deposit = ['user_id' => $user->id, 'merchant_ref' => 'INV-A', 'gateway_ref' => 'REF-A', 'method' => 'QRIS', 'environment' => TradingMode::guard(), 'amount' => 50000, 'fee' => 1000, 'expired_at' => now()->addMinute()];
        Deposit::create($deposit);
        $send = function (array $data, bool $valid = true) {
            $body = json_encode($data);

            return $this->call('POST', '/api/callbacks/tripay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_EVENT' => 'payment_status', 'HTTP_X_CALLBACK_SIGNATURE' => $valid ? hash_hmac('sha256', $body, 'unit-test-secret') : 'invalid'], $body);
        };
        app(DepositService::class)->expire();
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'INV-A', 'status' => 'unpaid']);
        $send($payload, false)->assertForbidden();
        $send([...$payload, 'reference' => 'wrong'])->assertStatus(409);
        $this->assertDatabaseCount('balance_mutations', 0);
        $send($payload)->assertOk();
        $send($payload)->assertOk();
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseHas('balances', ['amount' => 50000]);
        foreach (['B', 'C', 'D'] as $suffix) {
            Deposit::create([...$deposit, 'merchant_ref' => 'INV-'.$suffix, 'gateway_ref' => 'REF-'.$suffix]);
        }
        $send([...$payload, 'merchant_ref' => 'INV-D', 'reference' => 'REF-D', 'total_amount' => 1000])->assertOk();
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'INV-D', 'needs_review' => true]);
        $this->travel(2)->minutes();
        $send([...$payload, 'merchant_ref' => 'INV-D', 'reference' => 'REF-D', 'status' => 'EXPIRED'])->assertOk();
        $send([...$payload, 'merchant_ref' => 'INV-B', 'reference' => 'REF-B'])->assertOk();
        app(DepositService::class)->expire();
        $send([...$payload, 'merchant_ref' => 'INV-C', 'reference' => 'REF-C'])->assertOk();
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'INV-A', 'status' => 'paid']);
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'INV-D', 'status' => 'expired', 'needs_review' => true]);
        $this->assertDatabaseHas('balance_mutations', ['type' => 'deposit', 'amount' => 50000, 'balance_after' => 50000]);
        $this->assertDatabaseHas('balances', ['user_id' => $user->id, 'amount' => 50000]);
        foreach (['INV-B', 'INV-C'] as $ref) {
            $this->assertDatabaseHas('deposits', ['merchant_ref' => $ref, 'status' => 'expired', 'needs_review' => true]);
        }
        $this->assertDatabaseCount('balance_mutations', 1);
    }

    public function test_buyer_driver_uses_signed_reference_testing_and_integer_ceiling(): void
    {
        config(['h2h.username' => 'buyer', 'h2h.key' => 'test-only', 'h2h.testing' => true]);
        Http::fake(['https://api.digiflazz.com/v1/transaction' => Http::response(['data' => ['status' => 'Pending']])]);
        $request = ['ref_id' => 'REF-A', 'customer_no' => '081234', 'buyer_sku_code' => 'TEST', 'max_price' => 10000];
        try {
            app(DigiflazzDriver::class)->transact($request);
            $this->fail('Transaksi tidak boleh dikirim saat DIGIFLAZZ_TESTING aktif.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        Http::assertNothingSent();
        config(['h2h.testing' => false]);
        $this->assertSame(['status' => 'Pending'], app(DigiflazzDriver::class)->transact($request));
        Http::assertSent(fn (Request $sent) => $sent['sign'] === md5('buyertest-onlyREF-A') && $sent['testing'] === false && $sent['max_price'] === 10000);
    }
}
