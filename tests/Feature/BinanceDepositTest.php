<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\BinanceRate;
use App\Services\Deposits\BinanceReview;
use App\Services\Deposits\DepositActivationService;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDetail;
use App\Services\Deposits\TripayDriver;
use App\Services\H2hException;
use App\Services\LedgerInspection;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class BinanceDepositTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $maker;

    private User $checker;

    private const INPUT = ['method' => 'BINANCE', 'amount' => 500000];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeSecond();
        $this->buyer = User::factory()->create(['role' => 'member']);
        $this->maker = User::factory()->create(['role' => 'admin']);
        $this->checker = User::factory()->create(['role' => 'admin']);
        $this->activateDeposits();
        $this->actingAs($this->buyer);
        config([
            'binance.enabled' => true, 'binance.pay_id' => 'DEMO0001', 'binance.account' => 'Toko Simulasi',
            'binance.minutes' => '30', 'binance.spread' => '2', 'binance.members' => (string) $this->buyer->id,
        ]);
    }

    private function rates(): void
    {
        Http::fake(['https://indodax.com/api/ticker/usdtidr' => Http::response(['ticker' => ['last' => '16000', 'server_time' => now()->timestamp]])]);
    }

    private function quote(): array
    {
        $response = $this->postJson('/deposit/rincian', self::INPUT)->assertOk();
        $response->assertJsonPath('total', 500000)->assertJsonPath('credit', 500000)
            ->assertJsonPath('conversion.usdt', '31.88')->assertJsonPath('conversion.minutes', 30)
            ->assertDontSee(['DEMO0001', 'Toko Simulasi', 'bps', 'spread', 'merchant_fee', 'Indodax']);

        return self::INPUT + ['terms' => '1', 'quote' => $response->json('quote')];
    }

    private function issue(): Deposit
    {
        $input = $this->quote();
        $response = $this->postJson('/deposit', $input)->assertCreated()
            ->assertJsonPath('kind', 'binance')->assertJsonPath('state', 'unpaid')
            ->assertJsonPath('binance.payId', 'DEMO0001')->assertJsonPath('binance.account', 'Toko Simulasi')
            ->assertJsonPath('binance.usdt', '31.88')->assertJsonPath('summary.credit', 500000)
            ->assertDontSee(['tripay.co.id', 'manual_proof', 'spread', 'Indodax']);

        return Deposit::findOrFail($response->json('id'));
    }

    private function submit(Deposit $bill, string $code = 'TX-DEMO-123'): void
    {
        $this->postJson(route('deposits.binance', $bill), ['binance_reference' => $code])
            ->assertOk()->assertJsonPath('state', 'submitted')->assertJsonMissingPath('binance')
            ->assertDontSee(['DEMO0001', 'TX-DEMO-123', 'manual_proof']);
    }

    private function refuse(callable $action): void
    {
        try {
            $action();
            $this->fail('Tindakan seharusnya ditolak.');
        } catch (H2hException $e) {
            $this->assertContains($e->http, [403, 409, 422, 503]);
        }
    }

    public function test_manual_method_is_opt_in_and_has_its_own_minimum_and_no_payment_api(): void
    {
        foreach (['*', '', '2,3,4', '01'] as $list) {
            config(['binance.members' => $list]);
            $this->postJson('/deposit/rincian', self::INPUT)->assertUnprocessable();
        }
        config(['binance.members' => $this->buyer->id, 'binance.enabled' => false]);
        $this->get('/deposit')->assertOk()->assertDontSee('value="BINANCE"', false);
        $this->postJson('/deposit/rincian', self::INPUT)->assertUnprocessable();
        config(['binance.enabled' => true, 'binance.minutes' => '181']);
        $this->postJson('/deposit/rincian', self::INPUT)->assertUnprocessable();
        config(['binance.minutes' => '30']);
        $this->postJson('/deposit/rincian', ['amount' => 499999] + self::INPUT)->assertUnprocessable()->assertSee('500.000');
        $this->actingAs($this->maker)->postJson('/deposit/rincian', self::INPUT)->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_channel_switches_are_independent_but_global_closure_stops_both_and_keeps_existing_proof_open(): void
    {
        $this->rates();
        $other = User::factory()->create(['role' => 'member']);
        $activation = app(DepositActivationService::class);
        app(DepositMethods::class)->update($this->maker, array_fill_keys(array_keys(DepositMethods::configured()), 'off'));
        $this->assertFalse($activation->status()['enabled']);
        $this->assertTrue($activation->status()['binance_enabled']);
        $this->assertTrue(BinancePay::accepting());
        $this->get('/dashboard')->assertViewHas('depositsEnabled', true);
        $this->get('/deposit')->assertViewHas('depositsEnabled', true)->assertSee('value="BINANCE"', false)
            ->assertDontSee('value="QRIS"', false);
        $bill = $this->issue();
        $this->actingAs($other)->get('/dashboard')->assertViewHas('depositsEnabled', false);
        $this->get('/deposit')->assertViewHas('depositsEnabled', false);
        $this->actingAs($this->maker)->get('/admin/deposit/aktivasi')->assertOk()
            ->assertSee('Deposit TriPay')->assertSee('Binance Pay manual')->assertSee('Terbatas untuk akun yang disetujui');
        $activation->set($this->maker, false, 'Hentikan semua tagihan baru');
        $this->assertFalse(BinancePay::accepting());
        $this->assertFalse($activation->status()['binance_enabled']);
        $this->actingAs($this->buyer)->get('/deposit')->assertViewHas('depositsEnabled', false);
        $this->postJson('/deposit/rincian', self::INPUT)->assertStatus(503);
        $this->submit($bill);
        $this->assertDatabaseCount('deposits', 1);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertSentCount(1);
    }

    #[TestWith([500000, 160000000, 200, 3188])]
    #[TestWith([500000, 160000000, 0, 3125])]
    #[TestWith([500001, 160000000, 0, 3126])]
    #[TestWith([10000000, 50000000, 2000, 240000])]
    public function test_conversion_rounds_up_in_integer_cents(int $amount, int $rate, int $bps, int $cents): void
    {
        $this->assertSame($cents, BinanceRate::cents($amount, $rate, $bps));
    }

    public function test_fallback_decimal_is_exact_stale_prices_never_open_a_new_invoice(): void
    {
        Http::fake([
            'https://indodax.com/*' => Http::sequence()->push(['ticker' => ['last' => '5', 'server_time' => now()->timestamp]])->pushStatus(500)->pushStatus(500),
            'https://api.coingecko.com/*' => Http::sequence()->push('{"tether":{"idr":16000.1234,"last_updated_at":'.now()->timestamp.'}}')->pushStatus(429)->pushStatus(503),
        ]);
        $source = app(BinanceRate::class);
        $this->assertSame(160001234, $source->current()['rate']);
        $this->assertSame('CoinGecko', $source->current()['source']);
        Http::assertSentCount(2);
        $this->travel(120)->seconds();
        $this->assertSame(160001234, $source->current()['rate']);
        $this->travel(760)->seconds();
        $input = $this->quote();
        $this->travel(21)->seconds();
        $this->postJson('/deposit', $input)->assertConflict();
        $this->postJson('/deposit/rincian', self::INPUT)->assertStatus(503);
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_old_provider_response_cannot_renew_a_quote_or_extend_its_deadline(): void
    {
        $now = now()->timestamp;
        Http::fake([
            'https://indodax.com/*' => Http::response(['ticker' => ['last' => '18120', 'server_time' => $now - 900]]),
            'https://api.coingecko.com/*' => Http::response('{"tether": {"last_updated_at": '.($now - 840).', "idr": 16000.1234}}'),
        ]);
        $response = $this->postJson('/deposit/rincian', self::INPUT)->assertOk()
            ->assertJsonPath('valid_for', 60)->assertJsonPath('conversion.usdt', '31.88');
        $this->assertSame(['rate' => 160001234, 'source' => 'CoinGecko', 'at' => $now - 840], app(BinanceRate::class)->cached());
        $this->travel(60)->seconds();
        $this->postJson('/deposit', self::INPUT + ['terms' => '1', 'quote' => $response->json('quote')])->assertConflict();
        $this->postJson('/deposit/rincian', self::INPUT)->assertStatus(503);
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_missing_or_implausible_source_time_fails_closed_and_older_updates_do_not_replace_a_fresh_price(): void
    {
        $now = now()->timestamp;
        Http::fake([
            'https://indodax.com/*' => Http::sequence()
                ->push(['ticker' => ['last' => '16000']])
                ->push(['ticker' => ['last' => '16100', 'server_time' => $now + 32]])
                ->push(['ticker' => ['last' => '16200', 'server_time' => $now - 10]]),
            'https://api.coingecko.com/*' => Http::sequence()
                ->push(['tether' => ['idr' => 16000, 'last_updated_at' => $now + 31]])
                ->push(['tether' => ['idr' => 17000, 'last_updated_at' => $now - 20]]),
        ]);
        $this->postJson('/deposit/rincian', self::INPUT)->assertStatus(503);
        $this->travel(31)->seconds();
        $rates = app(BinanceRate::class);
        $this->assertTrue($rates->refresh());
        $this->assertSame(['rate' => 161000000, 'source' => 'Indodax', 'at' => $now + 31], $rates->cached());
        $this->travel(31)->seconds();
        $this->assertFalse($rates->refresh());
        $this->assertSame(161000000, $rates->current()['rate']);
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_tariff_cannot_change_locked_amount_and_other_modes_or_members_cannot_reuse_approval(): void
    {
        $this->rates();
        DB::table('settings')->insert(['key' => 'deposit_service_tariff', 'value' => '{"admin":1000,"bps":70,"unique":true}']);
        $data = $this->quote();
        $this->postJson('/deposit', self::INPUT + ['quote' => $data['quote']])->assertJsonValidationErrors('terms');
        $this->postJson('/deposit', ['amount' => 600000] + $data)->assertConflict();
        $this->postJson('/deposit', ['method' => 'QRIS'] + $data)->assertConflict();
        config(['binance.pay_id' => 'CHANGED']);
        $this->postJson('/deposit', $data)->assertConflict();
        config(['binance.pay_id' => 'DEMO0001']);
        $this->travel(61)->seconds();
        $this->postJson('/deposit', $data)->assertCreated();
        $this->postJson('/deposit', $data)->assertConflict();
        $bill = Deposit::sole();
        $this->assertFalse(app(TripayDriver::class)->matchesInvoice($bill));
        $this->assertSame('configuration', app(DepositService::class)->reconcile($bill, app(TripayDetail::class), false));
        $this->refuse(fn () => app(DepositService::class)->callback(['merchant_ref' => $bill->merchant_ref, 'reference' => 'FAKE']));
        $this->assertNull($bill->gateway_ref);
        $this->assertNull($bill->checkout_url);
        $this->assertStringNotContainsString('DEMO0001', $bill->payment_data);
        Cache::forget(BinanceRate::KEY);
        config(['binance.spread' => '4']);
        $this->travel(20)->minutes();
        $this->getJson(route('deposits.continue', $bill))->assertOk()->assertJsonPath('binance.usdt', '31.88');
        $other = User::factory()->create(['role' => 'member']);
        config(['binance.members' => $this->buyer->id.','.$other->id]);
        $this->actingAs($other)->postJson('/deposit', $data)->assertConflict();
        $this->postJson(route('deposits.binance', $bill), ['binance_reference' => 'OTHER-123'])->assertNotFound();
        $this->get(route('deposits.show', $bill))->assertNotFound();
        $this->actingAs($this->buyer);
        $this->travel(10)->minutes();
        $this->getJson(route('deposits.continue', $bill))->assertConflict();
        $this->postJson(route('deposits.binance', $bill), ['binance_reference' => 'TOO-LATE'])->assertConflict();
        app(DepositService::class)->expire();
        $this->assertSame('expired', $bill->refresh()->status);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertSentCount(1);
    }

    public function test_only_verified_admin_pair_can_credit_once_after_on_time_proof_even_when_review_is_later(): void
    {
        $this->rates();
        $bill = $this->issue();
        $this->submit($bill);
        $this->submit($bill);
        $this->postJson(route('deposits.binance', $bill), ['binance_reference' => 'SWITCHED'])->assertConflict();
        $this->assertStringNotContainsString('TX-DEMO-123', $bill->refresh()->manual_proof);
        $this->getJson(route('deposits.status', ['ids' => [$bill->id]]))->assertJsonPath('invoices.0.state', 'submitted');
        $this->getJson(route('deposits.continue', $bill))->assertConflict();
        $this->travel(90)->minutes();
        app(DepositService::class)->expire();
        $this->assertSame(1, app(DepositService::class)->activeInvoiceCount($this->buyer->id));
        $this->assertSame('unpaid', $bill->refresh()->status);
        $this->assertSame(0, array_sum(app(LedgerInspection::class)->counts()));
        $id = $this->propose($this->maker, BinanceReview::ACTION, $bill->id, ['result' => 'paid', 'receipt' => 'RECEIVED-334']);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->refuse(fn () => $this->approve($this->maker, $id, check: ['reference' => 'RECEIVED-334']));
        $this->refuse(fn () => $this->approve($this->checker, $id, check: ['reference' => 'MISMATCH-123']));
        $this->assertDatabaseCount('balance_mutations', 0);
        $decision = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->assertSame('approved', $this->approve($this->checker, $id, decisionId: $decision, check: ['reference' => 'RECEIVED-334']));
        }
        $this->assertSame('paid', $bill->refresh()->status);
        $this->assertSame(500000, app(WalletService::class)->amount($this->buyer->id));
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->getJson(route('deposits.status', ['ids' => [$bill->id]]))->assertJsonPath('invoices.0.state', 'paid')->assertJsonPath('balance', 500000);
        $this->assertSame(0, array_sum(app(LedgerInspection::class)->counts()));
        $this->assertStringNotContainsString('RECEIVED-334', DB::table('approval_requests')->find($id)->decision_check);
        $bill->update(['amount' => 500001]);
        $this->assertGreaterThan(0, app(LedgerInspection::class)->counts()['referensi']);
    }

    public function test_repeated_proof_frozen_member_and_replaced_evidence_cannot_be_credited(): void
    {
        $this->rates();
        $bill = $this->issue();
        $second = $this->issue();
        $this->submit($bill);
        $this->postJson(route('deposits.binance', $second), ['binance_reference' => 'tx.demo-123'])->assertConflict();
        $this->submit($second, 'SECOND-999');
        $id = $this->propose($this->maker, BinanceReview::ACTION, $bill->id, ['result' => 'paid', 'receipt' => 'ABCDEF123']);
        User::whereKey($this->buyer->id)->update(['status' => 'frozen']);
        $this->refuse(fn () => $this->approve($this->checker, $id, check: ['reference' => 'ABCDEF123']));
        User::whereKey($this->buyer->id)->update(['status' => 'active']);
        $bill->refresh()->update(['manual_proof' => $second->refresh()->manual_proof]);
        $this->refuse(fn () => $this->approve($this->checker, $id, check: ['reference' => 'ABCDEF123']));
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertGreaterThan(0, app(LedgerInspection::class)->counts()['referensi']);
    }

    public function test_admin_can_refresh_rates_pause_and_adjust_future_invoices_without_redirecting_existing_payments(): void
    {
        $this->rates();
        $url = route('admin.binance.settings');
        $changes = ['paused' => '0', 'minutes' => '60', 'spread' => '1,25', 'reason' => 'Perbarui durasi pelanggan', 'password' => 'password'];
        $this->put($url, $changes)->assertForbidden();
        $this->post(route('admin.binance.rate'))->assertForbidden();
        $this->actingAs($this->maker)->post(route('admin.binance.rate'))->assertSessionHas('notice');
        $this->get(route('admin.binance.index'))->assertOk()->assertSee('Indodax')->assertSee('31.88 USDT')
            ->assertSee('Pengaturan Binance Pay');
        $this->put($url, ['password' => 'wrong'] + $changes)->assertSessionHasErrors('password');
        $this->put($url, ['pay_id' => 'DIFFERENT'] + $changes)->assertSessionHasErrors('pay_id');
        $this->put($url, ['spread' => '20,01'] + $changes)->assertSessionHasErrors('h2h');
        $this->actingAs($this->buyer);
        $issued = $this->issue();
        $old = $this->quote();
        $this->actingAs($this->maker)->put($url, $changes)->assertSessionHas('notice');
        $this->actingAs($this->buyer)->postJson('/deposit', $old)->assertConflict();
        $this->getJson(route('deposits.continue', $issued))->assertOk()->assertJsonPath('binance.usdt', '31.88')
            ->assertJsonPath('binance.minutes', 30);
        $this->postJson('/deposit/rincian', self::INPUT)->assertOk()->assertJsonPath('conversion.usdt', '31.65')
            ->assertJsonPath('conversion.minutes', 60)->assertDontSee(['spread', 'Indodax']);
        $this->actingAs($this->maker)->put($url, ['paused' => '1'] + $changes)->assertSessionHas('notice');
        $this->actingAs($this->buyer)->postJson('/deposit/rincian', self::INPUT)->assertUnprocessable();
        $this->getJson(route('deposits.continue', $issued))->assertOk()->assertJsonPath('binance.usdt', '31.88');
        $this->submit($issued);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'deposit.binance.settings')->count());
        Http::assertSentCount(1);
    }

    public function test_admin_verification_views_and_member_screens_do_not_share_payment_proof(): void
    {
        $this->rates();
        $this->get('/deposit')->assertOk()->assertSee('Binance Pay USDT');
        $bill = $this->issue();
        $this->get(route('deposits.show', $bill))->assertOk()->assertSee('DEMO0001')->assertSee('31.88 USDT');
        $this->submit($bill);
        foreach (['/deposit', '/deposit/riwayat', '/dashboard', route('deposits.show', $bill)] as $url) {
            $this->get($url)->assertOk()->assertSee('Bukti sedang diperiksa')
                ->assertSeeInOrder(['Total bayar', '31.88 USDT', 'Saldo masuk'])
                ->assertDontSee(['TX-DEMO-123', 'DEMO0001', 'manual_receipt_hash', 'Kirim melalui Binance Pay']);
        }
        $this->get(route('admin.binance.index'))->assertForbidden();
        $this->actingAs($this->maker)->get(route('admin.deposits.index'))->assertOk()->assertSee('Periksa bukti Binance Pay');
        $this->get(route('admin.binance.index', ['invoice' => $bill->id]))->assertOk()->assertSee('TX-DEMO-123')->assertSee('31.88 USDT');
        $form = ['result' => 'paid', 'receipt' => 'RECEIPT-909', 'reason' => 'Cocok pada riwayat penerima',
            'password' => 'password', 'request_id' => (string) Str::uuid(), 'otp' => $this->otp($this->maker)];
        $this->post(route('admin.binance.propose', $bill), ['receipt' => ''] + $form)->assertSessionHasErrors('receipt');
        $this->post(route('admin.binance.propose', $bill), $form)->assertRedirect(route('admin.approvals.index'));
        $id = DB::table('approval_requests')->sole()->id;
        $this->actingAs($this->checker)->get(route('admin.approvals.index'))->assertOk()
            ->assertSee('ID penerimaan dari riwayat Binance Pay')->assertDontSee('RECEIPT-909');
        $this->post(route('admin.approvals.decide', $id), [
            'decision' => 'approve', 'check' => ['reference' => 'RECEIPT-909'], 'decision_request_id' => (string) Str::uuid(),
            'reason' => 'Terlihat di riwayat rekening tujuan', 'password' => 'password', 'otp' => $this->otp($this->checker),
        ])->assertSessionHas('notice');
        $this->assertSame('paid', $bill->refresh()->status);
        $this->actingAs($this->buyer)->get(route('deposits.show', $bill))->assertOk()->assertSee('Deposit berhasil')
            ->assertDontSee(['RECEIPT-909', 'TX-DEMO-123', 'DEMO0001']);
        $this->assertDatabaseCount('balance_mutations', 1);
    }

    public function test_canonical_receipt_used_for_another_proof_and_rejection_never_add_funds(): void
    {
        $this->rates();
        $a = $this->issue();
        $b = $this->issue();
        $this->submit($a);
        $this->submit($b, 'OTHER-112233');
        $input = ['result' => 'paid', 'receipt' => 'APP-456'];
        $id = $this->propose($this->maker, BinanceReview::ACTION, $a->id, $input);
        $this->approve($this->checker, $id, check: ['reference' => 'APP-456']);
        $this->refuse(fn () => $this->propose($this->maker, BinanceReview::ACTION, $b->id, $input));
        $reject = $this->propose($this->maker, BinanceReview::ACTION, $b->id, ['result' => 'failed']);
        $this->approve($this->checker, $reject);
        $this->assertSame('failed', $b->refresh()->status);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertSame(0, array_sum(app(LedgerInspection::class)->counts()));
    }
}
