<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\MemberTransfer;
use App\Models\User;
use App\Services\H2hException;
use App\Services\LedgerInspection;
use App\Services\MemberNetwork;
use App\Services\SecurityPin;
use App\Services\WalletService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemberTransfersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $source;

    private User $target;

    private User $other;

    private MemberNetwork $network;

    private WalletService $wallet;

    private const PIN = '032519';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['h2h.member_transfers' => true]);
        $this->wallet = app(WalletService::class);
        $this->network = app(MemberNetwork::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->source = User::factory()->create(['role' => 'member', 'h2h_level' => 'special', 'store_name' => 'Toko Induk']);
        $this->target = User::factory()->create(['role' => 'member', 'h2h_level' => 'revoked', 'store_name' => 'Toko Cabang']);
        $this->other = User::factory()->create(['role' => 'member']);
        $this->network->setAccess($this->admin, $this->source, true, 'Pengajuan berhasil diperiksa');
        $this->network->join($this->target, $this->source->refresh()->partner_code, $this->source->id);
        app(SecurityPin::class)->set($this->source, ['pin' => self::PIN, 'current_password' => 'password']);
        $deposit = $this->makeDeposit(['user_id' => $this->source->id, 'merchant_ref' => 'NETWORK-DEPOSIT',
            'status' => 'paid', 'paid_at' => now(), 'amount' => 50000]);
        $this->wallet->creditDeposit($this->source->id, $deposit->id, $deposit->amount);
    }

    private function review(string $kind = 'transfer', int $amount = 17000, ?string $id = null): string
    {
        return $this->wallet->reviewTransfer($this->source, $this->target->id, $kind, $amount, $id ?? (string) Str::uuid())['review'];
    }

    private function denied(callable $attempt, ?string $reason = null): void
    {
        try {
            $attempt();
            $this->fail('Tindakan seharusnya ditolak.');
        } catch (H2hException $error) {
            $this->assertSame($reason ?? $error->reason, $error->reason);
        }
    }

    private function balances(int $sender, int $recipient): void
    {
        $this->assertSame($sender, $this->wallet->amount($this->source->id));
        $this->assertSame($recipient, $this->wallet->amount($this->target->id));
        $this->assertSame(0, array_sum(app(LedgerInspection::class)->counts()));
        $this->assertSame('special', $this->source->refresh()->h2h_level);
        $this->assertSame('revoked', $this->target->refresh()->h2h_level);
        Http::assertNothingSent();
    }

    public function test_transfer_is_idempotent_and_cannot_change_recipient_amount_kind_or_pricing(): void
    {
        $id = (string) Str::uuid();
        $review = $this->review(id: $id);
        $result = $this->wallet->confirmTransfer($this->source, $review, self::PIN);
        $this->assertNull($result['code']);
        $this->assertFalse($result['duplicate']);
        $this->assertTrue($this->wallet->confirmTransfer($this->source, $review, self::PIN)['duplicate']);
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $this->review('voucher', id: $id), self::PIN), '24');
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $this->review(amount: 1, id: $id), self::PIN), '24');
        $this->denied(fn () => $this->wallet->confirmTransfer($this->other, $review, self::PIN), '23');
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, 'broken'.$review, self::PIN), '23');
        $this->assertDatabaseCount('balance_mutations', 3);
        $this->assertDatabaseCount('member_transfers', 1);
        $this->balances(33000, 17000);
    }

    public function test_review_and_final_debit_recheck_permissions_active_accounts_pin_and_balance(): void
    {
        $review = $this->review();
        $this->denied(fn () => $this->review(amount: 0), '23');
        $this->denied(fn () => $this->wallet->reviewTransfer($this->source, $this->source->id, 'transfer', 1, (string) Str::uuid()), '23');
        $this->denied(fn () => $this->wallet->reviewTransfer($this->source, $this->other->id, 'transfer', 1, (string) Str::uuid()), '23');
        $this->denied(fn () => $this->wallet->reviewTransfer($this->source, 99999999, 'transfer', 1, (string) Str::uuid()), '23');
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, '234567'), '13');
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $this->review(amount: 50001), self::PIN), '20');
        foreach ([$this->target, $this->source] as $member) {
            User::whereKey($member->id)->update(['status' => 'frozen']);
            $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '13');
            User::whereKey($member->id)->update(['status' => 'active']);
        }
        config(['h2h.member_transfers' => false]);
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '22');
        config(['h2h.member_transfers' => true]);
        $this->network->setAccess($this->admin, $this->source, false, 'Pencabutan setelah evaluasi');
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '13');
        $this->travel(10)->minutes();
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '23');
        $this->assertDatabaseCount('member_transfers', 0);
        $this->balances(50000, 0);
    }

    public function test_second_leg_failure_rolls_back_debit_source_and_audit(): void
    {
        $review = $this->review();
        Balance::updateOrCreate(['user_id' => $this->target->id], ['amount' => 1]);
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '99');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'member_transfer.paid']);
        $this->assertDatabaseCount('member_transfers', 0);
        $this->assertDatabaseCount('balance_mutations', 1);
        Balance::where('user_id', $this->target->id)->update(['amount' => 0]);
        $this->balances(50000, 0);
    }

    public function test_voucher_is_reserved_redeemed_once_only_by_its_recipient_and_never_exposes_plaintext_again(): void
    {
        $review = $this->review('voucher');
        $voucher = $this->wallet->confirmTransfer($this->source, $review, self::PIN);
        $this->balances(33000, 0);
        $code = $voucher['code'];
        $this->assertMatchesRegularExpression('/^[A-F0-9]{4}(-[A-F0-9]{4}){7}$/', $code);
        $this->assertNull($this->wallet->confirmTransfer($this->source, $review, self::PIN)['code']);
        $this->assertStringNotContainsString(str_replace('-', '', $code), json_encode(DB::table('member_transfers')->get()));
        $this->assertStringNotContainsString($code, json_encode(DB::table('audit_logs')->get()));
        $this->denied(fn () => $this->wallet->redeemVoucher($this->other, $code), '23');
        $this->denied(fn () => $this->network->leave($this->target, $this->source->id), '24');
        config(['h2h.member_transfers' => false]);
        $this->assertSame('paid', $this->wallet->redeemVoucher($this->target, strtolower($code))->status);
        $this->assertSame('paid', $this->wallet->redeemVoucher($this->target, $code)->status);
        $this->denied(fn () => $this->wallet->cancelVoucher($this->source, $voucher['transfer']->id), '24');
        $this->assertDatabaseCount('balance_mutations', 3);
        $this->balances(33000, 17000);
    }

    public function test_cancellation_and_expiry_only_restore_the_original_hold_even_for_frozen_senders(): void
    {
        $first = $this->wallet->confirmTransfer($this->source, $this->review('voucher'), self::PIN);
        $this->wallet->cancelVoucher($this->source, $first['transfer']->id);
        $this->denied(fn () => $this->wallet->redeemVoucher($this->target, $first['code']), '23');
        $this->balances(50000, 0);
        $second = $this->wallet->confirmTransfer($this->source, $this->review('voucher'), self::PIN);
        $this->wallet->confirmTransfer($this->source, $this->review('voucher'), self::PIN);
        $this->travel(24)->hours();
        $this->assertSame('expired', $this->wallet->redeemVoucher($this->target, $second['code'])->status);
        $this->source->forceFill(['status' => 'frozen'])->save();
        config(['h2h.member_transfers' => false]);
        $this->assertSame(1, $this->wallet->expireVouchers());
        $this->assertSame(0, $this->wallet->expireVouchers());
        $this->assertDatabaseCount('balance_mutations', 7);
        $this->balances(50000, 0);
    }

    public function test_corrupt_destination_or_amount_is_not_credited_and_the_ledger_detects_mismatches(): void
    {
        $voucher = $this->wallet->confirmTransfer($this->source, $this->review('voucher'), self::PIN);
        $id = $voucher['transfer']->id;
        DB::table('member_transfers')->where('id', $id)->update(['recipient_id' => $this->other->id]);
        $this->assertGreaterThan(0, app(LedgerInspection::class)->counts()['referensi']);
        $this->denied(fn () => $this->wallet->redeemVoucher($this->other, $voucher['code']), '24');
        DB::table('member_transfers')->where('id', $id)->update(['amount' => 50000]);
        $this->denied(fn () => $this->wallet->cancelVoucher($this->source, $id), '24');
        $this->assertGreaterThan(0, app(LedgerInspection::class)->counts()['referensi']);
        $this->assertSame(0, $this->wallet->amount($this->other->id));
        $this->assertSame(33000, $this->wallet->amount($this->source->id));
    }

    public function test_invalid_proof_is_isolated_while_other_expired_vouchers_are_returned(): void
    {
        $first = $this->wallet->confirmTransfer($this->source, $this->review('voucher'), self::PIN)['transfer'];
        $next = $this->wallet->confirmTransfer($this->source, $this->review('voucher', 10000), self::PIN)['transfer'];
        DB::table('member_transfers')->where('id', $first->id)->update(['source_mac' => str_repeat('0', 64)]);
        $this->travel(25)->hours();
        $this->assertSame(1, $this->wallet->expireVouchers());
        $this->assertSame(0, $this->wallet->expireVouchers());
        $this->assertSame('held', $first->refresh()->status);
        $this->assertSame('expired', $next->refresh()->status);
        $this->assertSame(33000, $this->wallet->amount($this->source->id));
        $this->assertSame(0, $this->wallet->amount($this->target->id));
        $this->assertSame(1, app(LedgerInspection::class)->counts()['referensi']);
    }

    public function test_cycles_or_rejoining_are_rejected_and_relinked_accounts_need_new_review(): void
    {
        $this->network->setAccess($this->admin, $this->target, true, 'Pemeriksaan jaringan');
        $this->denied(fn () => $this->network->join($this->source, $this->target->refresh()->partner_code, $this->target->id), '23');
        $this->denied(fn () => $this->network->join($this->target, $this->source->partner_code, $this->source->id), '24');
        $review = $this->review();
        $this->network->leave($this->target, $this->source->id);
        $this->network->join($this->target, $this->source->partner_code, $this->source->id);
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '24');
        $this->balances(50000, 0);
    }

    public function test_member_routes_review_confirm_redeem_and_protect_account_data(): void
    {
        $pages = ['network.index', 'transfers.index', 'vouchers.create', 'vouchers.index', 'pin.edit'];
        foreach ($pages as $page) {
            $this->get(route($page))->assertRedirectToRoute('login');
        }
        $this->actingAs($this->source->refresh());
        foreach ($pages as $page) {
            $this->get(route($page))->assertOk()->assertDontSee($this->target->email)
                ->assertDontSee($this->source->security_pin_hash);
        }
        $payload = ['kind' => 'voucher', 'recipient_id' => $this->target->id, 'amount' => '25000',
            'request_id' => (string) Str::uuid()];
        $preview = $this->post(route('transfers.review'), $payload)->assertRedirect()->headers->get('Location');
        $review = $this->get($preview)->assertOk()->assertSee('Toko Cabang')->assertSee('Rp25.000')->viewData('review');
        $this->from($preview)->post(route('transfers.confirm'), ['review' => $review, 'pin' => '002592'])
            ->assertRedirect($preview)->assertSessionHasErrors('h2h')->assertSessionMissing('_old_input.pin');
        $confirm = $this->post(route('transfers.confirm'), ['review' => $review, 'pin' => self::PIN, 'amount' => 1, 'recipient_id' => $this->other->id]);
        $code = $confirm->assertOk()->assertSee('Rp25.000')->viewData('code');
        $this->assertStringContainsString('no-store', $confirm->headers->get('Cache-Control'));
        $this->get(route('vouchers.create'))->assertOk()->assertDontSee($code);
        $this->actingAs($this->other)->get($preview)->assertRedirect();
        $this->delete(route('vouchers.cancel', MemberTransfer::first()), ['confirm' => 1])->assertNotFound();
        $this->post(route('vouchers.redeem'), ['voucher_code' => $code])->assertSessionHasErrors('h2h');
        $this->actingAs($this->target)->post(route('vouchers.redeem'), ['voucher_code' => $code])->assertRedirectToRoute('vouchers.index');
        $this->get('/mutasi?type=voucher_in')->assertOk()->assertSee('Penukaran voucher')->assertSee('Rp25.000');
        $this->balances(25000, 25000);
    }

    public function test_pin_and_invitation_forms_require_credentials_and_consent_and_do_not_flash_secrets(): void
    {
        $user = $this->other;
        $this->actingAs($user);
        $input = ['pin' => '205887', 'pin_confirmation' => '205887', 'current_password' => 'password'];
        $this->put(route('pin.save'), ['pin_confirmation' => '000000'] + $input)
            ->assertSessionHasErrors('pin')->assertSessionMissing('_old_input.pin')->assertSessionMissing('_old_input.pin_confirmation');
        $this->put(route('pin.save'), $input)->assertRedirectToRoute('pin.edit');
        $this->put(route('pin.save'), $input)->assertSessionHasErrors('h2h');
        $changed = ['current_pin' => $input['pin'], 'pin' => '430580', 'pin_confirmation' => '430580'] + $input;
        $this->put(route('pin.save'), $changed)->assertRedirectToRoute('pin.edit');
        $this->assertTrue(Hash::check($changed['pin'], $user->refresh()->security_pin_hash));
        $join = ['partner_code' => $this->source->partner_code, 'sponsor_id' => $this->source->id];
        $this->post(route('network.preview'), $join)->assertOk()->assertSee('Toko Induk')->assertDontSee($this->source->email);
        $this->post(route('network.join'), $join)->assertSessionHasErrors('consent')->assertSessionMissing('_old_input.partner_code');
        $this->post(route('network.join'), ['consent' => 1] + $join)->assertRedirectToRoute('network.index');
        $this->get(route('network.index'))->assertOk()->assertSee('Toko Induk')->assertDontSee('Toko Cabang')->assertDontSee($join['partner_code']);
        $this->delete(route('network.leave'), ['password' => 'password', 'sponsor_id' => $this->source->id])->assertRedirectToRoute('network.index');
        $this->assertDatabaseMissing('reseller_links', ['member_id' => $user->id]);
    }

    public function test_premium_is_separate_from_price_level_and_requires_an_active_admin_and_audited_reason(): void
    {
        $route = route('admin.members.premium', $this->source);
        $data = ['enabled' => '0', 'reason' => 'Izin berakhir', 'password' => 'password'];
        $this->actingAs($this->other)->post($route, $data)->assertForbidden();
        $this->actingAs($this->admin)->post($route, ['reason' => ''] + $data)->assertSessionHasErrors('reason');
        $this->post($route, ['password' => 'x'] + $data)->assertSessionHasErrors('password');
        $this->post($route, $data)->assertRedirect();
        $this->assertNull($this->source->refresh()->partner_code);
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.premium_changed', 'actor_id' => $this->admin->id]);
        $this->actingAs($this->source)->get('/premium/transfer')->assertOk()->assertSee('Admin perlu mengaktifkan izin Premium');
        $this->balances(50000, 0);
    }

    public function test_admin_can_follow_premium_access_and_outstanding_vouchers_without_seeing_codes(): void
    {
        $result = $this->wallet->confirmTransfer($this->source, $this->review('voucher'), self::PIN);
        $voucher = $result['transfer'];
        $transfer = $this->wallet->confirmTransfer($this->source, $this->review('transfer', 10000), self::PIN)['transfer'];
        $route = route('admin.transfers.index');
        $this->actingAs($this->source)->get($route)->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.members.index', ['premium' => 1]))
            ->assertOk()->assertSee($this->source->email)->assertDontSee($this->target->email);
        $this->get(route('admin.members.index', ['premium' => 0]))
            ->assertOk()->assertSee($this->target->email)->assertDontSee($this->source->email);
        $this->get($route)->assertOk()->assertSee($voucher->reference())->assertSee($transfer->reference())
            ->assertSee('Rp17.000')->assertDontSee($result['code'])->assertDontSee($voucher->code_hash)
            ->assertDontSee($this->source->partner_code)->assertDontSee($voucher->source_mac);
        $this->get($route.'?member='.$this->target->id.'&kind=voucher')->assertOk()
            ->assertSee($voucher->reference())->assertDontSee($transfer->reference());
        $this->get($route.'?reference='.strtolower($transfer->reference()))->assertOk()
            ->assertSee($transfer->reference())->assertDontSee($voucher->reference());
        $this->get($route.'?status=overdue')->assertOk()->assertDontSee($voucher->reference());
        $this->travel(25)->hours();
        $this->get($route.'?status=overdue')->assertOk()->assertSee($voucher->reference());
        $this->get(route('admin.index'))->assertOk()
            ->assertViewHas('premium', 1)->assertViewHas('members', 3)
            ->assertViewHas('overdueVouchers', 1)->assertViewHas('waitingTickets', 0);
        DB::table('member_transfers')->where('id', $voucher->id)->update(['source_mac' => str_repeat('0', 64)]);
        $this->get($route)->assertOk()->assertSee('Bukti tidak cocok');
        $this->assertSame(23000, $this->wallet->amount($this->source->id));
        $this->assertSame(10000, $this->wallet->amount($this->target->id));
    }

    public function test_pin_and_otp_are_rechecked_inside_the_wallet_transaction(): void
    {
        $this->source->forceFill(['two_factor_secret' => UserFactory::OTP_SECRET, 'two_factor_confirmed_at' => now()])->save();
        $review = $this->review();
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $review, self::PIN), '13');
        $otp = $this->otp($this->source);
        $this->wallet->confirmTransfer($this->source, $review, self::PIN, $otp);
        $this->denied(fn () => $this->wallet->confirmTransfer($this->source, $this->review(), self::PIN, $otp), '13');
        $this->assertTrue(Hash::check(self::PIN, $this->source->refresh()->security_pin_hash));
        foreach (['partner_code', 'security_pin_hash'] as $field) {
            $this->assertArrayNotHasKey($field, $this->source->toArray());
        }
        $this->balances(33000, 17000);
    }
}
