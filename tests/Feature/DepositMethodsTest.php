<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositService;
use App\Services\H2hException;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class DepositMethodsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/pengaturan/metode-deposit';

    private const ALL = ['QRIS' => 'on', 'BRIVA' => 'on', 'BNIVA' => 'on'];

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create();
    }

    public function test_only_verified_active_admin_with_current_password_can_change_methods(): void
    {
        $input = ['methods' => ['QRIS' => 'off'] + self::ALL, 'password' => 'password'];
        $this->post(self::URL, $input)->assertNotFound();
        $this->actingAs($this->member)->post(self::URL, $input)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'frozen']))
            ->post(self::URL, $input)->assertForbidden();
        $this->actingAs(User::factory()->unverified()->create(['role' => 'admin']))
            ->post(self::URL, $input)->assertRedirect(route('verification.notice'));
        $this->actingAs($this->admin)->get('/admin/pengaturan')->assertOk()
            ->assertSee('Metode deposit')->assertSee('name="methods[QRIS]"', false)
            ->assertSee('BRI Virtual Account')->assertSee('BNI Virtual Account');
        $this->post(self::URL, ['password' => 'salah'] + $input)->assertSessionHasErrors('password');
        $this->post(self::URL, ['methods' => self::ALL])->assertSessionHasErrors('password');
        $this->assertSame(config('h2h.tripay.methods'), DepositMethods::active());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_admin_frozen_after_opening_settings_cannot_commit_a_change(): void
    {
        User::whereKey($this->admin->id)->update(['status' => 'frozen']);
        try {
            app(DepositMethods::class)->update($this->admin, ['QRIS' => 'off'] + self::ALL);
            $this->fail('Perubahan dari akun beku harus ditolak.');
        } catch (H2hException $error) {
            $this->assertSame(403, $error->http);
        }
        // evidence_baseline ditulis migrasi, bukan oleh pengaturan deposit.
        $this->assertSame([], DB::table('settings')->where('key', '!=', 'evidence_baseline')->pluck('key')->all());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    #[TestWith([['QRIS' => 'off']])]
    #[TestWith([['QRIS' => 'off', 'BRIVA' => 'on', 'ASING' => 'on']])]
    #[TestWith([['QRIS' => 'off', 'BRIVA' => 'on', 'BNIVA' => 'on', 'ASING' => 'off']])]
    #[TestWith([['QRIS' => 'off', 'BRIVA' => 'on', 'BNIVA' => 'ubah nama']])]
    #[TestWith([['QRIS' => 'off', 'BRIVA' => 'on', 'BNIVA' => ['on']]])]
    public function test_invalid_or_incomplete_method_lists_never_change_settings(array $methods): void
    {
        $this->actingAs($this->admin)->postJson(self::URL, ['methods' => $methods, 'password' => 'password'])
            ->assertUnprocessable();
        // evidence_baseline ditulis migrasi, bukan oleh pengaturan deposit.
        $this->assertSame([], DB::table('settings')->where('key', '!=', 'evidence_baseline')->pluck('key')->all());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_disabling_and_restoring_methods_is_audited_and_does_not_activate_or_reprice_deposits(): void
    {
        $methods = ['QRIS' => 'off', 'BRIVA' => 'off'] + self::ALL;
        $this->actingAs($this->admin)->post(self::URL, [
            'methods' => $methods, 'password' => 'password', 'min_deposit' => 99999,
            'default_margin' => 1, 'deposits_activation' => 'on',
        ])->assertSessionHas('notice');
        $this->assertFalse(TradingMode::depositActivated());
        $this->assertDatabaseMissing('settings', ['key' => 'min_deposit']);
        $this->assertDatabaseMissing('settings', ['key' => 'default_margin']);
        $this->get('/admin/pengaturan')->assertViewHas('activeMethods', ['BNIVA' => 'BNI Virtual Account']);
        $audit = DB::table('audit_logs')->where('action', 'deposit.methods.updated')->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertEquals(self::ALL, json_decode($audit->before, true));
        $this->assertEquals($methods, json_decode($audit->after, true));
        $this->post(self::URL, ['methods' => self::ALL, 'password' => 'password'])->assertSessionHas('notice');
        $this->assertSame(config('h2h.tripay.methods'), DepositMethods::active());
        $audit = DB::table('audit_logs')->latest('id')->first();
        $this->assertEquals($methods, json_decode($audit->before, true));
        $this->assertEquals(self::ALL, json_decode($audit->after, true));
        $this->assertFalse(TradingMode::depositsEnabled());
    }

    public function test_member_sees_only_active_methods_and_stale_forms_cannot_issue_invoices(): void
    {
        $this->activateDeposits();
        $this->actingAs($this->member)->get('/deposit')->assertOk()->assertSee('QRIS')->assertSee('BRI Virtual Account');
        app(DepositMethods::class)->update($this->admin, ['QRIS' => 'off', 'BRIVA' => 'off'] + self::ALL);
        foreach (['QRIS', 'BRIVA', 'ASING'] as $method) {
            $this->from('/deposit')->post('/deposit', ['method' => $method, 'amount' => 50000])
                ->assertSessionHasErrors('method');
            $this->get('/deposit')->assertOk()->assertDontSee($method)->assertDontSee('QRIS')
                ->assertDontSee('BRI Virtual Account')->assertSee('BNI Virtual Account')
                ->assertViewHas('methodGroups', ['Virtual Account' => ['BNIVA' => 'BNI Virtual Account']]);
        }
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->confirmDeposit(['method' => 'BNIVA', 'amount' => 50000])->assertRedirect(route('deposits.show', Deposit::sole()));
        $this->assertDatabaseHas('deposits', ['method' => 'BNIVA', 'status' => 'paid']);
        $this->assertDatabaseCount('balance_mutations', 1);
        Http::assertNothingSent();
    }

    public function test_service_rechecks_the_method_before_reserving_an_invoice(): void
    {
        $this->activateDeposits();
        $service = app(DepositService::class);
        $approved = $this->reviewedDeposit($this->member);
        app(DepositMethods::class)->update($this->admin, ['QRIS' => 'off'] + self::ALL);
        foreach (['QRIS', 'ASING'] as $method) {
            try {
                $service->create($this->member, ['method' => $method] + $approved);
                $this->fail('Metode yang tidak tersedia harus ditolak.');
            } catch (H2hException $error) {
                $this->assertSame('23', $error->reason);
                $this->assertSame('Pilih metode pembayaran yang tersedia.', $error->getMessage());
            }
        }
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    public function test_unrelated_settings_and_a_change_to_the_configured_list_cannot_restore_disabled_methods(): void
    {
        $this->activateDeposits();
        $this->actingAs($this->admin)->post(self::URL, [
            'methods' => ['BRIVA' => 'off', 'BNIVA' => 'off'] + self::ALL, 'password' => 'password',
        ])->assertSessionHas('notice');
        $this->post('/admin/pengaturan', [
            'min_deposit' => 30000, 'default_margin' => 500, 'password' => 'password', 'methods' => self::ALL,
        ])->assertSessionHas('notice');
        $this->actingAs($this->member)->get('/deposit')->assertOk()->assertSee('QRIS')
            ->assertDontSee('Virtual Account')->assertViewHas('methodGroups', ['QRIS' => ['QRIS' => 'QRIS']]);
        config(['h2h.tripay.methods' => ['BRIVA' => 'BRI Virtual Account']]);
        $this->assertSame([], DepositMethods::active());
        $this->actingAs($this->admin)->post(self::URL, ['methods' => self::ALL, 'password' => 'password'])
            ->assertSessionHasErrors('methods');
        $this->assertSame([], DepositMethods::active());
    }

    public function test_no_active_methods_hides_order_form_without_changing_activation_or_existing_invoices(): void
    {
        $this->activateDeposits();
        $invoice = $this->makeDeposit([
            'user_id' => $this->member->id, 'merchant_ref' => 'LAMA', 'gateway_ref' => 'GATEWAY',
            'checkout_url' => 'https://tripay.co.id/checkout/GATEWAY',
        ]);
        app(DepositMethods::class)->update($this->admin, array_fill_keys(array_keys(self::ALL), 'off'));
        $this->assertTrue(TradingMode::depositActivated());
        $this->assertFalse(TradingMode::depositsEnabled());
        $this->actingAs($this->member)->get('/deposit')->assertOk()->assertSee('Belum ada metode pembayaran')
            ->assertDontSee('name="method"', false)->assertSee('LAMA')->assertSee(route('deposits.continue', $invoice), false);
        $this->get(route('deposits.continue', $invoice))->assertRedirect(route('deposits.show', $invoice));
        $this->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->assertSessionHasErrors('method');
        $this->assertDatabaseCount('deposits', 1);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    public function test_restoring_a_method_never_reopens_payment_for_a_frozen_member(): void
    {
        $this->activateDeposits();
        $invoice = $this->makeDeposit([
            'user_id' => $this->member->id, 'merchant_ref' => 'BEKU', 'gateway_ref' => 'BEKU-1',
            'checkout_url' => 'https://tripay.co.id/checkout/BEKU-1',
        ]);
        $deadline = $invoice->expired_at;
        $this->member->forceFill(['status' => 'frozen'])->save();
        $this->actingAs($this->member);
        $disabled = array_fill_keys(array_keys(self::ALL), 'off');
        foreach ([$disabled, ['QRIS' => 'on'] + $disabled] as $methods) {
            app(DepositMethods::class)->update($this->admin, $methods);
            $url = route('deposits.continue', $invoice);
            $this->get('/deposit/riwayat')->assertOk()->assertSee('BEKU')->assertDontSee($url);
            $this->from('/deposit/riwayat')->get($url)->assertRedirect('/deposit/riwayat')->assertSessionHasErrors('h2h');
        }
        $this->assertTrue(TradingMode::depositsEnabled());
        $this->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->assertSessionHasErrors('h2h');
        $this->assertSame('unpaid', $invoice->refresh()->status);
        $this->assertTrue($invoice->expired_at->equalTo($deadline));
        $this->assertDatabaseCount('deposits', 1);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    public function test_settings_cannot_invent_or_relabel_methods_and_unknown_states_fail_closed(): void
    {
        config(['h2h.tripay.methods' => ['BRIVA' => 'Virtual Account BRI']]);
        DB::table('settings')->insert([
            ['key' => 'deposit_method.QRIS', 'value' => 'on'],
            ['key' => 'deposit_method.ASING', 'value' => 'on'],
        ]);
        $this->assertSame(['BRIVA' => 'Virtual Account BRI'], DepositMethods::active());
        DB::table('settings')->insert(['key' => 'deposit_method.BRIVA', 'value' => 'rusak']);
        $this->assertSame([], DepositMethods::active());
        config(['h2h.tripay.methods' => []]);
        $this->actingAs($this->admin)->get('/admin/pengaturan')->assertOk()
            ->assertSee('Belum ada metode deposit')->assertDontSee('Simpan metode deposit');
        $this->post(self::URL, ['methods' => ['QRIS' => 'on'], 'password' => 'password'])
            ->assertSessionHasErrors('methods');
        $this->assertSame([], DepositMethods::active());
    }

    public function test_audit_failure_rolls_back_method_changes(): void
    {
        $failure = new RuntimeException('Audit tidak tersedia');
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use ($failure) {
            if (str_starts_with($sql, 'insert into '.$connection->getQueryGrammar()->wrapTable('audit_logs').' ')) {
                throw $failure;
            }
        });
        try {
            app(DepositMethods::class)->update($this->admin, ['QRIS' => 'off'] + self::ALL);
            $this->fail('Perubahan tanpa audit harus dibatalkan.');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error);
        }
        // evidence_baseline ditulis migrasi, bukan oleh pengaturan deposit.
        $this->assertSame([], DB::table('settings')->where('key', '!=', 'evidence_baseline')->pluck('key')->all());
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
