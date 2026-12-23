<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositActivationService;
use App\Services\Deposits\DepositService;
use App\Services\H2hException;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DepositQuotaAndActivationTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->activateDeposits();
        $this->member = User::factory()->create();
    }

    private function callbackFor(Deposit $deposit, string $status = 'PAID'): array
    {
        return [
            'reference' => $deposit->gateway_ref, 'merchant_ref' => $deposit->merchant_ref,
            'total_amount' => $deposit->amount + $deposit->fee, 'fee_customer' => $deposit->fee,
            'amount_received' => $deposit->amount, 'fee_merchant' => 0, 'total_fee' => $deposit->fee,
            'is_closed_payment' => 1, 'payment_method_code' => $deposit->method, 'status' => $status,
            'paid_at' => $status === 'PAID' ? now()->timestamp : null,
        ];
    }

    public function test_deposit_simulation_requires_boolean_false_for_tripay_live(): void
    {
        $this->assertSame('mock', TradingMode::current());
        $this->assertSame('false', getenv('TRIPAY_LIVE'));
        $this->assertFalse(config('h2h.tripay.live'));
        $this->assertTrue(TradingMode::depositsEnabled());

        config(['h2h.tripay.live' => '']);
        $this->assertFalse(TradingMode::depositGatewayReady());
        $this->assertFalse(TradingMode::depositsEnabled());
        $this->assertFalse(TradingMode::depositProcessingEnabled());
    }

    public function test_active_invoice_quota_blocks_new_invoice_and_is_configurable(): void
    {
        config(['h2h.tripay.max_active_invoices' => 3]);
        foreach (range(1, 3) as $i) {
            $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'INV-'.$i, 'gateway_ref' => 'REF-'.$i]);
        }
        try {
            app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
            $this->fail('Tagihan keempat harus ditolak saat kuota penuh.');
        } catch (H2hException $error) {
            $this->assertSame('29', $error->reason);
            $this->assertSame(429, $error->http);
            $this->assertStringContainsString('Kuota tagihan deposit aktif penuh (3)', $error->getMessage());
        }
        $this->assertSame(3, Deposit::where('user_id', $this->member->id)->count());

        // Tagihan yang sudah dibayar tidak memakai kuota.
        Deposit::where('merchant_ref', 'INV-1')->update(['status' => 'paid', 'paid_at' => now()]);
        app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
        $this->assertSame(4, Deposit::where('user_id', $this->member->id)->count());

        // Kuota 0 berarti tanpa batas; konfigurasi lewat env terbaca di config.
        config(['h2h.tripay.max_active_invoices' => 0]);
        app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
        $this->assertSame(5, Deposit::where('user_id', $this->member->id)->count());
        $this->assertSame(0, app(DepositService::class)->quota());
    }

    public function test_invalid_quota_never_silently_disables_the_limit_for_invoices_in_review(): void
    {
        Http::preventStrayRequests();
        config(['h2h.tripay.max_active_invoices' => -1]);
        foreach (range(1, 3) as $i) {
            $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'REVIEW-'.$i, 'needs_review' => true]);
        }
        $this->actingAs($this->member)->post('/deposit', ['amount' => 50000, 'method' => 'QRIS'])
            ->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('deposits', 3);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->get('/deposit')->assertOk()->assertSee('Tagihan aktif: 3 dari 3')
            ->assertSee('Kuota tagihan penuh')->assertDontSee('name="method"', false);
        Http::assertNothingSent();
    }

    public function test_only_explicit_zero_disables_the_quota_in_configuration_and_admin_status(): void
    {
        $key = 'DEPOSIT_MAX_ACTIVE_INVOICES';
        $previous = $_SERVER[$key] ?? null;
        try {
            foreach ([
                ['-1', 3], ['', 3], [' ', 3], ['n/a', 3], ['00', 3], ['+0', 3], ['0 ', 3],
                ['0.1', 3], ['5tagihan', 3], ['1e2', 3], ['false', 3], ['true', 3], ['null', 3],
                [(string) PHP_INT_MAX.'0', 3], [(string) PHP_INT_MAX, PHP_INT_MAX],
                ['0', 0], ['1', 1], ['01', 1], ['42', 42],
            ] as [$value, $expected]) {
                $_SERVER[$key] = $value;
                $h2h = require config_path('h2h.php');
                $this->assertSame($expected, $h2h['tripay']['max_active_invoices'], $value);
                $this->assertQuotaInBothPanels($value, $expected);
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previous;
            }
        }
        foreach ([[-1, 3], [null, 3], [true, 3], [false, 3], [0.0, 3], [[], 3], [1, 1], [0, 0]] as [$value, $expected]) {
            $this->assertQuotaInBothPanels($value, $expected);
        }
    }

    private function assertQuotaInBothPanels(mixed $value, int $expected): void
    {
        config(['h2h.tripay.max_active_invoices' => $value]);
        $this->assertSame($expected, app(DepositService::class)->quota());
        $this->assertSame($expected, app(DepositActivationService::class)->status()['quota']);
    }

    public function test_quota_is_per_member_and_counts_only_active_invoices(): void
    {
        config(['h2h.tripay.max_active_invoices' => 1]);
        $other = User::factory()->create();
        $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'MINE', 'gateway_ref' => 'R-MINE']);
        $this->makeDeposit(['user_id' => $other->id, 'merchant_ref' => 'THEIRS', 'gateway_ref' => 'R-THEIRS', 'status' => 'paid']);
        // Tagihan kedaluwarsa, gagal, dan lunas tidak dihitung sebagai aktif.
        $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'OLD', 'gateway_ref' => 'R-OLD', 'expired_at' => now()->subMinute()]);
        $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'FAIL', 'gateway_ref' => 'R-FAIL', 'status' => 'failed']);
        $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'PAID', 'gateway_ref' => 'R-PAID', 'status' => 'paid']);

        // Member lain punya kuota sendiri dan tetap bisa membuat tagihan.
        app(DepositService::class)->create($other, ['method' => 'QRIS', 'amount' => 50000]);
        $this->assertSame(2, Deposit::where('user_id', $other->id)->count());

        // Member ini masih punya satu tagihan aktif, jadi ditolak dengan kode kuota.
        try {
            app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
            $this->fail('Kuota member ini penuh.');
        } catch (H2hException $error) {
            $this->assertSame('29', $error->reason);
        }
        // Tagihan yang ditolak kuota tidak dibuat sama sekali; tagihan lewat tenggat ikut ditutup.
        $this->assertSame(4, Deposit::where('user_id', $this->member->id)->count());
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'OLD', 'status' => 'expired']);
        $this->assertSame(1, Deposit::where('user_id', $this->member->id)->where('status', 'unpaid')->count());
    }

    public function test_review_occupies_a_slot_only_while_unpaid_and_before_its_deadline(): void
    {
        $this->freezeTime();
        config(['h2h.tripay.max_active_invoices' => 1]);
        foreach (['paid', 'failed', 'expired', 'unpaid'] as $status) {
            $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'CASE-'.$status,
                'status' => $status, 'expired_at' => now()->addMinute(), 'needs_review' => true]);
        }
        $this->actingAs($this->member)->get('/deposit')->assertOk()->assertViewHas('activeInvoices', 1)
            ->assertSee('Tagihan aktif: 1 dari 1')->assertSee('Kuota tagihan penuh')
            ->assertSee('termasuk yang sedang ditinjau')->assertDontSee('name="method"', false);
        $this->post('/deposit', ['amount' => 50000, 'method' => 'QRIS'])->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('deposits', 4);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->travel(60)->seconds();
        $this->get('/deposit')->assertOk()->assertViewHas('activeInvoices', 0)
            ->assertDontSee('Kuota tagihan penuh')->assertSee('name="method"', false);
        $this->assertDatabaseHas('deposits', ['merchant_ref' => 'CASE-unpaid', 'needs_review' => true]);
    }

    public function test_expired_active_invoice_is_closed_before_quota_check(): void
    {
        config(['h2h.tripay.max_active_invoices' => 1]);
        $stale = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'STALE', 'gateway_ref' => 'R-STALE', 'expired_at' => now()->subMinute()]);
        app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
        // Tagihan kedaluwarsa ditutup lebih dulu; tagihan baru langsung lunas di mode mock.
        $this->assertSame('expired', $stale->refresh()->status);
        $this->assertSame(0, Deposit::where('user_id', $this->member->id)->where('status', 'unpaid')->count());
        $this->assertDatabaseCount('balance_mutations', 1);
    }

    public function test_closed_invoice_never_credits_balance_even_with_repeated_callback(): void
    {
        config(['h2h.tripay.max_active_invoices' => 1]);
        $stale = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'STALE', 'gateway_ref' => 'R-STALE', 'expired_at' => now()->subMinute()]);
        app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
        $this->assertSame('expired', $stale->refresh()->status);
        // Satu-satunya kredit adalah tagihan baru yang lunas di mode mock, bukan tagihan tertutup.
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseMissing('balance_mutations', ['reference_id' => $stale->id]);

        // Callback PAID untuk tagihan yang ditutup kuota hanya menandai tinjauan, tanpa kredit.
        app(DepositService::class)->callback($this->callbackFor($stale));
        $this->assertSame('expired', $stale->refresh()->status);
        $this->assertTrue($stale->needs_review);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseHas('balances', ['user_id' => $this->member->id, 'amount' => 50000]);
    }

    public function test_repeated_callback_credits_once(): void
    {
        $deposit = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'PAY-1', 'gateway_ref' => 'R-PAY']);
        $service = app(DepositService::class);
        $service->callback($this->callbackFor($deposit));
        $service->callback($this->callbackFor($deposit));
        $service->callback($this->callbackFor($deposit));
        $this->assertSame('paid', $deposit->refresh()->status);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseHas('balance_mutations', ['type' => 'deposit', 'amount' => 50000, 'reference_id' => $deposit->id]);
        $this->assertDatabaseHas('balances', ['user_id' => $this->member->id, 'amount' => 50000]);
    }

    public function test_failed_gateway_creation_keeps_invoice_for_review_without_extra_quota(): void
    {
        config(['h2h.tripay.max_active_invoices' => 1,
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'u', 'h2h.key' => 'k',
            'h2h.callback_secret' => 's', 'h2h.tripay.live' => true, 'h2h.tripay.merchant' => 'm',
            'h2h.tripay.key' => 'k', 'h2h.tripay.private_key' => 'p']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::failedConnection()]);
        try {
            app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
            $this->fail('Timeout harus melempar error.');
        } catch (H2hException) {
            $this->assertDatabaseHas('deposits', ['user_id' => $this->member->id, 'needs_review' => true, 'gateway_ref' => null]);
        }
        $this->assertSame(1, Deposit::where('user_id', $this->member->id)->count());

        // Kuota sudah terpakai oleh tagihan tertahan itu, jadi percobaan baru ditolak.
        $this->expectException(H2hException::class);
        app(DepositService::class)->create($this->member, ['method' => 'QRIS', 'amount' => 50000]);
    }

    public function test_deposit_activation_is_admin_only_audited_and_hidden_from_members(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $input = ['action' => 'deactivate', 'reason' => 'Uji jendela pemeliharaan', 'password' => 'password'];

        $this->actingAs($this->member)->get('/admin/deposit/aktivasi')->assertForbidden();
        $this->actingAs($this->member)->post('/admin/deposit/aktivasi', $input)->assertForbidden();
        $this->actingAs($this->member)->get('/deposit')->assertOk()->assertDontSee('Aktivasi deposit')->assertDontSee('Saklar aktivasi');

        $this->actingAs($admin)->get('/admin/deposit/aktivasi')->assertOk()->assertSee('Saklar aktivasi')->assertSee('Menyala');
        $this->actingAs($admin)->post('/admin/deposit/aktivasi', [...$input, 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->actingAs($admin)->post('/admin/deposit/aktivasi', [...$input, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertTrue(TradingMode::depositActivated());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'deposit.deactivated']);

        $this->actingAs($admin)->post('/admin/deposit/aktivasi', $input)->assertSessionHas('notice');
        $this->assertFalse(TradingMode::depositActivated());
        $this->assertFalse(TradingMode::depositsEnabled());
        $this->assertDatabaseHas('audit_logs', ['action' => 'deposit.deactivated', 'actor_id' => $admin->id]);
        $this->actingAs($this->member)->get('/deposit')->assertOk()->assertSee('Deposit belum tersedia');

        $this->actingAs($admin)->post('/admin/deposit/aktivasi', ['action' => 'activate', 'reason' => 'Jendela uji selesai', 'password' => 'password'])
            ->assertSessionHas('notice');
        $this->assertTrue(TradingMode::depositsEnabled());
        $this->assertDatabaseHas('audit_logs', ['action' => 'deposit.activated', 'actor_id' => $admin->id]);
        $this->get('/admin/audit')->assertSee('deposit.activated')->assertDontSee('password');
    }

    public function test_activation_needs_ready_gateway_and_denies_without_audit(): void
    {
        DB::table('settings')->where('key', 'deposits_activation')->delete();
        $this->assertFalse(TradingMode::depositActivated());
        $admin = User::factory()->create(['role' => 'admin']);
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.tripay.live' => false,
            'h2h.tripay.merchant' => 'm', 'h2h.tripay.key' => 'k', 'h2h.tripay.private_key' => 'p']);
        $this->assertFalse(TradingMode::depositGatewayReady());
        $this->actingAs($admin)->post('/admin/deposit/aktivasi', ['action' => 'activate', 'reason' => 'Coba nyalakan', 'password' => 'password'])
            ->assertSessionHasErrors('h2h');
        $this->assertFalse(TradingMode::depositActivated());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'deposit.activated']);

        // Kesiapan pembayaran tidak lagi bergantung pada kesiapan pembelian produk.
        config(['h2h.tripay.live' => true, 'h2h.username' => null, 'h2h.key' => null, 'h2h.callback_secret' => null]);
        $this->assertFalse(TradingMode::ordersEnabled());
        $this->assertTrue(TradingMode::depositGatewayReady());
        $this->actingAs($admin)->post('/admin/deposit/aktivasi', ['action' => 'activate', 'reason' => 'TriPay siap', 'password' => 'password'])
            ->assertSessionHas('notice');
        $this->assertTrue(TradingMode::depositsEnabled());
    }

    public function test_activation_service_rejects_non_admin_actor_directly(): void
    {
        $this->expectException(H2hException::class);
        app(DepositActivationService::class)->set($this->member, true, 'Percobaan member biasa');
    }
}
