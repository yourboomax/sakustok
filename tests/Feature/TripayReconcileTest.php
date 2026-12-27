<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositActivationService;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDetail;
use App\Services\Deposits\TripayDriver;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TripayReconcileTest extends TestCase
{
    use RefreshDatabase;

    private Deposit $row;

    private array $detail;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeTime();
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'test',
            'h2h.key' => 'test', 'h2h.callback_secret' => 'test', 'h2h.tripay.live' => true,
            'h2h.tripay.key' => 'fake', 'h2h.tripay.private_key' => 'fake-secret',
            'h2h.tripay.merchant' => 'test', 'h2h.tripay.reconcile' => true]);
        TradingMode::guard();
        $this->activateDeposits();
        $user = User::factory()->create();
        $this->row = Deposit::create(['user_id' => $user->id, 'merchant_ref' => 'DEP1', 'gateway_ref' => 'T1',
            'method' => 'QRIS', 'environment' => 'live', 'status' => 'unpaid', 'amount' => 50000,
            'fee' => 500, 'expired_at' => now()->addHour(), 'created_at' => now()->subMinutes(10)]);
        $this->row->update(['invoice_mac' => app(TripayDriver::class)->invoiceMac($this->row)]);
        $this->detail = ['reference' => 'T1', 'merchant_ref' => 'DEP1', 'payment_method' => 'QRIS',
            'amount' => 50500, 'fee_customer' => 500, 'fee_merchant' => 0, 'total_fee' => 500,
            'amount_received' => 50000, 'status' => 'PAID', 'paid_at' => (string) now()->timestamp,
            'expired_time' => now()->addHour()->timestamp, 'customer_email' => $user->email];
    }

    private function sendCallback(string $status = 'PAID', array $changes = [], string $key = 'fake-secret', int $expected = 200): void
    {
        $body = json_encode(['reference' => 'T1', 'merchant_ref' => 'DEP1', 'payment_method_code' => 'QRIS',
            'total_amount' => 50500, 'fee_customer' => 500, 'amount_received' => 50000,
            'fee_merchant' => 0, 'total_fee' => 500,
            'status' => $status, 'paid_at' => $status === 'PAID' ? now()->timestamp : null, 'is_closed_payment' => 1, ...$changes]);
        $this->call('POST', '/api/callbacks/tripay', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $body, $key)], $body)->assertStatus($expected);
    }

    /** Respons tagihan baru. Biaya kanal QRIS yang disetujui member selalu nol. */
    private function issued(Request $request, array $changes = []): array
    {
        return [...$this->detail, 'merchant_ref' => $request['merchant_ref'], 'reference' => 'T2',
            'amount' => 50000, 'fee_customer' => 0, 'total_fee' => 0, 'status' => 'UNPAID', 'paid_at' => null,
            'checkout_url' => 'https://tripay.co.id/checkout/T2', 'qr_string' => self::QRIS_50000, ...$changes];
    }

    private function outcome(string $status, bool $review = false): void
    {
        $this->assertSame($status, $this->row->refresh()->status);
        $this->assertSame($review, $this->row->needs_review);
        $this->assertDatabaseCount('balance_mutations', $status === 'paid' ? 1 : 0);
        $this->assertSame($status === 'paid' ? 50000 : 0, app(WalletService::class)->amount($this->row->user_id));
    }

    public function test_disabled_method_keeps_signed_callbacks_for_existing_invoices_idempotent(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        app(DepositMethods::class)->update($admin, ['QRIS' => 'off', 'BRIVA' => 'on', 'BNIVA' => 'on']);
        $this->sendCallback(key: 'wrong-secret', expected: 403);
        $this->outcome('unpaid');
        $this->sendCallback();
        $this->sendCallback();
        $this->outcome('paid');
        Http::assertNothingSent();
    }

    public function test_disabling_every_method_keeps_reconciliation_for_existing_invoices(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        app(DepositMethods::class)->update($admin, array_fill_keys(array_keys(DepositMethods::configured()), 'off'));
        $this->assertFalse(TradingMode::depositsEnabled());
        $this->get('/status')->assertOk()->assertViewHas('services', fn ($services) => $services['Deposit'] === 'Belum tersedia');
        Http::fake(['*' => Http::response(['success' => true, 'data' => $this->detail])]);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->sendCallback();
        $this->outcome('paid');
        Http::assertSentCount(1);
    }

    public function test_pausing_new_invoices_keeps_old_payments_and_refund_review(): void
    {
        app(DepositActivationService::class)->set(User::factory()->create(['role' => 'admin']), false, 'Jeda deposit');
        $this->assertFalse(TradingMode::depositsEnabled());
        Http::fake(['*' => Http::response(['success' => true, 'data' => $this->detail])]);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('paid');
        $this->sendCallback();
        $this->outcome('paid');
        $this->sendCallback(status: 'REFUND');
        $this->outcome('paid', true);
        $this->artisan('tripay:reconcile --review')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_preview_then_missing_callback_then_duplicates(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => $this->detail])]);
        $this->artisan('tripay:reconcile --dry-run')->assertSuccessful();
        $this->outcome('unpaid');
        $this->assertNull($this->row->checked_at);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('paid');
        $this->assertDatabaseHas('balance_mutations', ['reference_id' => $this->row->id, 'balance_after' => 50000]);
        $this->sendCallback();
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('paid');
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://tripay.co.id/api/transaction/detail?reference=T1'
            && $request->hasHeader('Authorization', 'Bearer fake'));
    }

    public static function contradictions(): array
    {
        return [[['fee_merchant' => 10]], [['total_fee' => 1]], [['paid_at' => 1]], [['payment_method_code' => ' QRIS ']]];
    }

    #[DataProvider('contradictions')]
    public function test_signed_contradiction_is_held(array $changes): void
    {
        $this->sendCallback('PAID', $changes);
        $this->outcome('unpaid', true);
    }

    public function test_future_payment_is_not_money(): void
    {
        $this->sendCallback('PAID', ['paid_at' => now()->addMinute()->timestamp]);
        $this->outcome('unpaid', true);
    }

    public function test_changed_merchant_cannot_settle_or_reopen(): void
    {
        config(['h2h.tripay.merchant' => 'another']);
        $this->assertFalse(app(DepositService::class)->canReopen($this->row->user, $this->row));
        $this->sendCallback();
        $this->outcome('unpaid', true);
    }

    public function test_missing_local_proof_stops_before_http_even_in_preview(): void
    {
        $this->row->update(['invoice_mac' => null]);
        $this->artisan('tripay:reconcile --dry-run')->expectsOutputToContain('review-invoice')->assertSuccessful();
        $this->outcome('unpaid');
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('unpaid', true);
        Http::assertNothingSent();
    }

    public function test_upgrade_quarantines_only_open_live_invoices_even_without_polling(): void
    {
        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Uji perubahan skema hanya pada SQLite dalam memori.');
        }
        config(['h2h.tripay.reconcile' => false]);
        $migration = require database_path('migrations/2026_12_21_000010_add_deposit_checks.php');
        $migration->down();
        $base = $this->row->refresh()->only(['user_id', 'amount', 'fee', 'expired_at', 'environment', 'method']);
        $paid = Deposit::create([...$base, 'merchant_ref' => 'OLD-PAID', 'gateway_ref' => 'T2',
            'status' => 'paid', 'paid_at' => now()]);
        app(WalletService::class)->creditDeposit($paid->user_id, $paid->id, $paid->amount);
        $pending = Deposit::create([...$base, 'merchant_ref' => 'OLD-OPEN', 'gateway_ref' => null, 'status' => 'unpaid']);
        $mock = Deposit::create([...$base, 'merchant_ref' => 'DEMO', 'environment' => 'mock', 'status' => 'unpaid']);
        $before = $paid->refresh()->getAttributes();
        $migration->up();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/deposit?review=1')->assertOk()
            ->assertSee('OLD-OPEN')->assertSee('DEP1')->assertDontSee('OLD-PAID')->assertDontSee('DEMO');
        $this->assertFalse($mock->refresh()->needs_review);
        $this->assertNull($pending->refresh()->invoice_mac);
        $this->artisan('tripay:reconcile --review')->expectsOutputToContain('review-invoice')->assertSuccessful();
        $this->sendCallback('PAID', ['merchant_ref' => 'OLD-PAID', 'reference' => 'T2']);
        $this->assertSame($before, array_intersect_key($paid->refresh()->getAttributes(), $before));
        $this->travel(61)->minutes();
        app(DepositService::class)->expire();
        $this->sendCallback();
        $this->sendCallback();
        $this->assertSame('expired', $this->row->refresh()->status);
        $this->get('/admin/deposit?review=1')->assertOk()->assertSee('DEP1')->assertDontSee('OLD-PAID');
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseHas('balance_mutations', ['reference_id' => $paid->id, 'balance_after' => 50000]);
        $this->assertSame(50000, app(WalletService::class)->amount($paid->user_id));
        Http::assertNothingSent();
    }

    public function test_rotated_key_rejects_old_signature_and_holds_invoice_for_admin(): void
    {
        config(['h2h.tripay.private_key' => 'rotated-test']);
        $this->sendCallback(expected: 403);
        $this->outcome('unpaid');
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->sendCallback(key: 'rotated-test');
        $this->sendCallback(key: 'rotated-test');
        $this->outcome('unpaid', true);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get('/admin/deposit?review=1')->assertOk()->assertSee('DEP1')->assertDontSee('rotated-test');
        Http::assertNothingSent();
    }

    public function test_conflicting_paid_time_preserves_final_credit(): void
    {
        $this->sendCallback();
        $this->sendCallback('PAID', ['paid_at' => now()->subMinute()->timestamp]);
        $this->outcome('paid', true);
        $this->assertSame(now()->timestamp, $this->row->paid_at->timestamp);
    }

    public function test_review_requires_admin_and_audits_without_credit(): void
    {
        $url = route('admin.deposits.update', $this->row);
        $flag = ['action' => 'flag', 'reason' => 'Periksa tagihan ini', 'password' => 'password', 'request_id' => (string) Str::uuid()];
        $this->actingAs($this->row->user)->post($url, $flag)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post($url, $flag)->assertRedirect()->assertSessionHasNoErrors();
        $this->outcome('unpaid', true);
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $this->row->id, 'actor_id' => $admin->id, 'action' => 'deposit.flag']);
        // Klik ganda ditolak.
        $this->post($url, $flag)->assertSessionHasErrors('h2h');
        $resolve = fn () => ['action' => 'resolve', 'reason' => 'Bukti diperiksa admin', 'password' => 'password',
            'request_id' => (string) Str::uuid(), 'otp' => $this->otp($admin)];
        $this->post($url, $resolve())->assertSessionHasErrors('h2h');
        $this->sendCallback();
        $this->outcome('unpaid', true);
        $this->travel(61)->minutes();
        app(DepositService::class)->expire();
        $this->post($url, $resolve())->assertRedirect()->assertSessionHasNoErrors();
        // Satu admin tidak dapat menutup tinjauan. Pengaju juga tidak dapat menyetujui sendiri.
        $this->outcome('expired', true);
        $this->approvePendingAs($admin)->assertSessionHasErrors('h2h');
        $this->outcome('expired', true);
        $checker = User::factory()->create(['role' => 'admin']);
        $this->approvePendingAs($checker)->assertSessionHasNoErrors();
        $this->outcome('expired');
        $after = json_decode(DB::table('audit_logs')->where('action', 'approval.approved')->where('actor_id', $checker->id)->value('after'), true);
        $this->assertSame(['deposit.resolve', ['deposit', $this->row->id], $admin->id], [$after['type'], $after['target'], $after['maker_id']]);
    }

    public function test_exact_expiry_during_lookup_is_never_credited(): void
    {
        Http::fake(function () {
            $this->travelTo($this->row->expired_at);

            return Http::response(['success' => true, 'data' => $this->detail]);
        });
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('expired', true);
    }

    public function test_frozen_account_blocks_even_signed_payment(): void
    {
        $this->row->user()->update(['status' => 'frozen']);
        $this->sendCallback();
        $this->outcome('unpaid', true);
    }

    public function test_duplicate_gateway_reference_keeps_original_ownership(): void
    {
        Http::fake(function ($request) {
            return Http::response(['success' => true, 'data' => $this->issued($request, ['reference' => 'T1'])]);
        });
        try {
            app(DepositService::class)->create($this->row->user, $this->reviewedDeposit($this->row->user));
            $this->fail('Duplicate accepted');
        } catch (H2hException $error) {
            $this->assertSame('Referensi tagihan perlu diperiksa admin.', $error->getMessage());
        }
        $this->assertDatabaseHas('deposits', ['gateway_ref' => null, 'needs_review' => true]);
        $this->outcome('unpaid');
    }

    public function test_changed_owner_cannot_receive_signed_credit(): void
    {
        $this->row->update(['user_id' => User::factory()->create()->id]);
        $this->sendCallback();
        $this->outcome('unpaid', true);
    }

    public function test_create_and_reopen_one_invoice_then_settle(): void
    {
        Http::fake(function ($request) {
            return Http::response(['success' => true, 'data' => $this->issued($request)]);
        });
        $service = app(DepositService::class);
        $user = $this->row->user;
        $created = $service->create($user, $this->reviewedDeposit($user));
        $this->row = Deposit::where('gateway_ref', 'T2')->firstOrFail();
        $this->assertTrue($created->is($this->row));
        $this->assertTrue($this->row->is($service->reopen($user, $this->row)));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://tripay.co.id/api/transaction/create'
            && $request['signature'] === hash_hmac('sha256', 'test'.$this->row->merchant_ref.'50000', 'fake-secret'));
        $this->sendCallback('PAID', ['merchant_ref' => $this->row->merchant_ref, 'reference' => 'T2',
            'total_amount' => 50000, 'fee_customer' => 0, 'total_fee' => 0]);
        $this->outcome('paid');
    }

    public function test_creation_timeout_quarantines_without_another_request(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        try {
            app(DepositService::class)->create($this->row->user, $this->reviewedDeposit($this->row->user));
            $this->fail('Timeout accepted');
        } catch (H2hException $error) {
            $this->assertStringNotContainsString('fake-secret', $error->getMessage());
            $this->assertDatabaseHas('deposits', ['gateway_ref' => null, 'needs_review' => true, 'checkout_url' => null]);
        }
        $this->assertDatabaseCount('deposits', 2);
        $this->outcome('unpaid');
    }

    public function test_failed_wallet_rolls_back_status_and_counters(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => $this->detail])]);
        $this->mock(WalletService::class)->shouldReceive('creditDeposit')->once()->andThrow(new \RuntimeException('rollback'));
        try {
            app(DepositService::class)->reconcile($this->row->refresh(), app(TripayDetail::class), false);
            $this->fail('Missing rollback');
        } catch (\RuntimeException $error) {
            $this->assertSame('rollback', $error->getMessage());
        }
        $this->assertSame('unpaid', $this->row->refresh()->status);
        $this->assertNull($this->row->checked_at);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertDatabaseCount('balances', 0);
    }

    public function test_two_readers_of_same_snapshot_cannot_double_credit(): void
    {
        $service = app(DepositService::class);
        $driver = app(TripayDetail::class);
        $snapshot = $this->row->refresh();
        Http::fake(['*' => Http::response(['success' => true, 'data' => $this->detail])]);
        $this->assertSame('paid', $service->reconcile($snapshot, $driver, false));
        $this->assertSame('skipped', $service->reconcile($snapshot, $driver, false));
        $this->outcome('paid');
    }

    public function test_create_rejects_inconsistent_invoice(): void
    {
        Http::fake(function ($request) {
            return Http::response(['success' => true, 'data' => $this->issued($request, ['payment_method' => 'BRIVA'])]);
        });
        try {
            app(DepositService::class)->create($this->row->user, $this->reviewedDeposit($this->row->user));
            $this->fail('Wrong channel accepted');
        } catch (H2hException) {
            $this->assertDatabaseHas('deposits', ['gateway_ref' => null, 'needs_review' => true]);
        }
        $this->outcome('unpaid');
    }

    public static function cases(): array
    {
        return [
            [['status' => 'UNPAID', 'paid_at' => null], 'unpaid', false],
            [['status' => 'FAILED', 'paid_at' => null], 'failed', false],
            [['status' => 'EXPIRED', 'paid_at' => null], 'expired', false],
            [['status' => 'REFUND']], [['status' => 'UNKNOWN']], [['paid_at' => null]],
            [['amount' => 50000]], [['amount' => '50500']], [['fee_merchant' => 500]],
            [['total_fee' => 0]], [['amount_received' => 49500]], [['fee_customer' => 0]],
            [['reference' => 'other']], [['merchant_ref' => 'other']], [['payment_method' => 'BRIVA']],
            [['customer_email' => 'other@example.org']], [['expired_time' => 123]],
        ];
    }

    #[DataProvider('cases')]
    public function test_evidence(array $changes, string $status = 'unpaid', bool $review = true): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => array_replace($this->detail, $changes)])]);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome($status, $review);
    }

    public function test_expired_then_late_payment(): void
    {
        app(DepositActivationService::class)->set(User::factory()->create(['role' => 'admin']), false, 'Jeda terjadwal');
        $this->travel(61)->minutes();
        Http::fake(['*' => Http::response(['success' => true, 'data' => $this->detail])]);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->sendCallback();
        $this->outcome('expired', true);
    }

    public function test_callback_wins_while_get_is_in_flight(): void
    {
        $level = DB::transactionLevel();
        Http::fake(function () use ($level) {
            $this->assertSame($level, DB::transactionLevel());
            $this->sendCallback();

            return Http::response(['success' => true, 'data' => $this->detail]);
        });
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('paid');
    }

    public function test_different_final_is_preserved(): void
    {
        Http::fake(function () {
            $this->sendCallback('FAILED');

            return Http::response(['success' => true, 'data' => $this->detail]);
        });
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('failed', true);
    }

    public function test_timeout_is_bounded_and_spaced(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        foreach ([1, 2, 3] as $attempt) {
            $this->artisan('tripay:reconcile')->assertSuccessful();
            $this->artisan('tripay:reconcile')->assertSuccessful();
            $this->outcome('unpaid', $attempt === 3);
            $this->assertEquals($attempt, $this->row->check_count);
            $this->travel(6)->minutes();
        }
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->assertEquals(3, $this->row->refresh()->check_count);
    }

    public function test_owner_changes_during_lookup(): void
    {
        Http::fake(function () {
            $this->row->update(['user_id' => User::factory()->create()->id]);

            return Http::response(['success' => true, 'data' => $this->detail]);
        });
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('unpaid', true);
        $this->assertSame('review-changed', $this->row->check_result);
        $this->artisan('tripay:reconcile --review')->expectsOutputToContain('review-changed')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_throttled_lookup_then_success(): void
    {
        Http::fakeSequence()->push([], 429)->push(['success' => true, 'data' => $this->detail]);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('unpaid');
        $this->travel(5)->minutes();
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->outcome('paid');
    }

    public function test_controls_and_batch(): void
    {
        Http::fake(['*' => Http::response('invalid')]);
        $this->artisan('tripay:reconcile --limit=26')->assertExitCode(2);
        foreach (['reconcile', 'live', 'key'] as $field) {
            $key = "h2h.tripay.$field";
            $old = config($key);
            config([$key => false]);
            $this->artisan('tripay:reconcile')->assertSuccessful();
            config([$key => $old]);
        }
        Cache::lock('sakustok:tripay:reconcile', 300)->get(function () {
            $this->artisan('tripay:reconcile')->assertSuccessful();
        });
        $this->row->update(['environment' => 'mock']);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        Http::assertNothingSent();
        $this->row->update(['environment' => 'live']);
        $this->row->replicate()->fill(['merchant_ref' => 'DEP2', 'gateway_ref' => 'T2',
            'created_at' => now()->subMinutes(10)])->save();
        $this->artisan('tripay:reconcile --limit=1')->assertSuccessful();
        Http::assertSentCount(1);
        $this->outcome('unpaid', true);
    }
}
