<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositAmounts;
use App\Services\Deposits\DepositCode;
use App\Services\Deposits\DepositPayment;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\DepositTariff;
use App\Services\Deposits\TripayDetail;
use App\Services\Deposits\TripayDriver;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DepositBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    private const SAMPLE = ['method' => 'QRIS', 'amount' => 100000];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeSecond();
        $this->member = User::factory()->create();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->member);
        $this->activateDeposits();
    }

    private function configure(int $admin = 0, string $percent = '0,7'): void
    {
        DepositTariff::configure($this->admin, $admin, $percent, 'Simulasi tarif layanan');
    }

    private function preview(array $input = self::SAMPLE): array
    {
        $response = $this->postJson('/deposit/rincian', $input)->assertOk();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $response->assertJsonMissingPath('merchant')->assertJsonMissingPath('merchant_fee');
        $this->assertIsString($response->json('quote'));

        return [...$input, 'quote' => $response->json('quote'), 'terms' => '1'];
    }

    private function gateway(): void
    {
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.tripay.live' => true,
            'h2h.tripay.key' => 'test-only-token', 'h2h.tripay.private_key' => 'test-only-secret',
            'h2h.tripay.merchant' => 'test-only-merchant', 'h2h.tripay.reconcile' => true,
        ]);
        TradingMode::guard();
    }

    private function simulate(int $merchant = 1450, int $customer = 0, array $changes = []): void
    {
        $this->gateway();
        Http::fake(function (Request $request) use ($merchant, $customer, $changes) {
            if (str_contains($request->url(), '/merchant/fee-calculator?')) {
                $this->assertSame('GET', $request->method());
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-only-token'));
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                $this->assertSame(['code', 'amount'], array_keys($query));
                $this->assertSame(100000 + DepositTariff::current()->admin + (DepositTariff::current()->unique ? 458 : 0), (int) $query['amount']);

                return Http::response(['success' => true, 'data' => [[
                    'code' => $query['code'], 'total_fee' => compact('merchant', 'customer'),
                ]]]);
            }
            if (str_contains($request->url(), '/transaction/detail?')) {
                return null;
            }
            $this->assertSame('https://tripay.co.id/api/transaction/create', $request->url());
            $base = $request['amount'];
            // Data contoh tanpa rekening. CRC dihitung independen dari validator aplikasi.
            $qr = match ($base + $customer) {
                100000 => '000201010212530336054061000005802ID6304C5B2',
                100458 => '000201010212530336054061004585802ID63046C30',
                101000 => '000201010212530336054061010005802ID6304BED3',
                default => null,
            };
            $this->assertSame($base, $request['order_items'][0]['price']);
            $this->assertSame(hash_hmac('sha256', 'test-only-merchant'.$request['merchant_ref'].$base, 'test-only-secret'), $request['signature']);

            return Http::response(['success' => true, 'data' => [
                'status' => 'UNPAID', 'merchant_ref' => $request['merchant_ref'], 'reference' => 'TEST-Q1',
                'customer_email' => $request['customer_email'], 'payment_method' => $request['method'],
                'expired_time' => $request['expired_time'], 'checkout_url' => 'https://tripay.co.id/checkout/TEST-Q1',
                'qr_string' => $qr,
                'pay_code' => '00000012345678',
                'amount' => $base + $customer, 'fee_customer' => $customer, 'fee_merchant' => $merchant,
                'total_fee' => $customer + $merchant, 'amount_received' => $base - $merchant, ...$changes,
            ]]);
        });
    }

    private function pay(Deposit $bill, array $changes = []): void
    {
        $raw = json_encode([
            'reference' => $bill->gateway_ref, 'merchant_ref' => $bill->merchant_ref, 'payment_method_code' => $bill->method,
            'total_amount' => 101000, 'fee_customer' => 0, 'amount_received' => 99550, 'fee_merchant' => 1450,
            'total_fee' => 1450, 'status' => 'PAID', 'paid_at' => now()->timestamp, 'is_closed_payment' => 1,
            ...$changes,
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/callbacks/tripay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $raw, 'test-only-secret'),
        ], $raw)->assertOk();
    }

    public function test_member_sees_two_totals_and_nonwithdrawal_before_checkout_even_without_javascript(): void
    {
        $this->configure();
        foreach (['/ketentuan', '/faq', '/deposit'] as $page) {
            $this->get($page)->assertOk()->assertSee('tidak dapat ditarik tunai');
        }
        $review = $this->post('/deposit', self::SAMPLE)->assertOk()
            ->assertSeeInOrder(['Nominal deposit', 'Rp100.000', 'Biaya admin', 'Total bayar', 'Rp100.000',
                'Potongan layanan', '0,7%', '−Rp700', 'Saldo masuk', 'Rp99.300', 'tidak dapat ditarik tunai',
                'name="terms"', 'Buat tagihan'], false)->viewData('summary');
        $this->assertDatabaseCount('deposits', 0);
        $input = self::SAMPLE + ['quote' => $review['quote']];
        $this->post('/deposit', $input)->assertSessionHasErrors('terms');
        $this->assertDatabaseCount('deposits', 0);
        $this->post('/deposit', $input + ['terms' => '1', 'fee' => 500, 'credit' => 500000, 'admin_fee' => 5000])
            ->assertRedirect(route('deposits.show', Deposit::sole()));
        $this->assertDatabaseHas('deposits', ['amount' => 99300, 'deduction' => 700, 'admin_fee' => 0, 'status' => 'paid']);
        $this->assertDatabaseHas('balance_mutations', ['type' => 'deposit', 'amount' => 99300]);
        $this->get('/deposit/riwayat')->assertOk()->assertSee('Rincian biaya')->assertSee('Rp99.300')->assertSee('Rp100.000');
        Http::assertNothingSent();
    }

    public function test_zero_rates_preserve_nominal_and_no_invoice_is_issued_by_a_preview(): void
    {
        $this->postJson('/deposit/rincian', self::SAMPLE)->assertOk()->assertJson([
            'credit' => 100000, 'total' => 100000, 'admin' => 0, 'deduction' => 0, 'channel' => 0,
        ]);
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    #[TestWith([[], 'Setujui rincian dan ketentuan deposit terlebih dahulu.'])]
    #[TestWith([['terms' => '0', 'quote' => 'x'], 'Setujui rincian dan ketentuan deposit terlebih dahulu.'])]
    #[TestWith([['terms' => '1'], 'Periksa rincian biaya deposit terlebih dahulu.'])]
    #[TestWith([['terms' => '1', 'quote' => ''], 'Periksa rincian biaya deposit terlebih dahulu.'])]
    #[TestWith([['terms' => '1', 'quote' => 'x'], 'Rincian tidak cocok atau sudah kedaluwarsa. Periksa kembali sebelum membayar.'])]
    public function test_service_never_issues_an_invoice_without_approval_even_when_every_fee_is_zero(array $input, string $message): void
    {
        $this->assertSame([0, 0, false], [DepositTariff::current()->admin, DepositTariff::current()->bps, DepositTariff::current()->unique]);
        try {
            app(DepositService::class)->create($this->member, self::SAMPLE + $input);
            $this->fail('Tagihan tanpa persetujuan harus ditolak.');
        } catch (H2hException $error) {
            $this->assertSame('23', $error->reason);
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    #[TestWith([100000, '1', 1000, 99000])]
    #[TestWith([100000, '2', 1000, 98000])]
    #[TestWith([50000, '0.70', 0, 49650])]
    #[TestWith([10071, '0,7', 0, 10001])]
    #[TestWith([10072, '0,7', 0, 10001])]
    #[TestWith([10050, '1', 0, 9949])]
    public function test_exact_rupiah_rounding_and_fees_are_independent_of_the_payment_channel(int $amount, string $percent, int $admin, int $credit): void
    {
        $this->configure($admin, $percent);
        foreach (['QRIS', 'BNIVA', 'BRIVA'] as $method) {
            $this->postJson('/deposit/rincian', compact('amount', 'method'))->assertOk()->assertJson([
                'nominal' => $amount, 'credit' => $credit, 'total' => $amount + $admin,
                'admin' => $admin, 'deduction' => $amount - $credit,
            ]);
        }
    }

    public function test_confirmation_rejects_replaced_values_another_user_expired_or_modified_quote(): void
    {
        $this->configure(1000, '1');
        $input = $this->preview();
        $this->actingAs(User::factory()->create())->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->actingAs($this->member);
        foreach ([['method' => 'BRIVA'], ['amount' => 200000], ['quote' => 'invalid']] as $change) {
            $this->post('/deposit', $change + $input)->assertSessionHasErrors('h2h');
        }
        $this->travel(300)->seconds();
        $this->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    public function test_changes_during_review_require_the_member_to_recheck_and_accept(): void
    {
        $input = $this->preview();
        $this->configure(1000, '1');
        $this->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->postJson('/deposit/rincian', ['amount' => 10000000, 'method' => 'QRIS'])->assertUnprocessable();
        $input = $this->preview();
        DB::table('settings')->updateOrInsert(['key' => 'min_deposit'], ['value' => '250000']);
        $this->post('/deposit', $input)->assertSessionHasErrors('amount');
        DB::table('settings')->where('key', 'min_deposit')->delete();
        DB::table('settings')->where('key', 'deposits_activation')->update(['value' => 'off']);
        $this->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    public function test_admin_requires_password_and_reason_and_tariff_updates_never_activate_payments(): void
    {
        DB::table('settings')->where('key', 'deposits_activation')->update(['value' => 'off']);
        $url = route('admin.deposit-tariff.update');
        $data = ['admin_fee' => 1000, 'deduction_percent' => '0,70', 'password' => 'password', 'reason' => 'Tarif layanan baru'];
        $this->post($url, $data)->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/pengaturan')->assertOk()->assertSee('Contoh untuk nominal Rp100.000');
        $this->post($url, ['password' => 'wrong'] + $data)->assertSessionHasErrors('password');
        $this->post($url, ['reason' => ''] + $data)->assertSessionHasErrors('reason');
        $this->post($url, ['admin_fee' => -1] + $data)->assertSessionHasErrors('admin_fee');
        $this->post($url, ['deduction_percent' => '10,01'] + $data)->assertSessionHasErrors('h2h');
        $this->assertDatabaseMissing('settings', ['key' => 'deposit_service_tariff']);
        $this->post($url, $data)->assertSessionHas('notice');
        $this->assertFalse(TradingMode::depositActivated());
        $this->assertSame('0,7', DepositTariff::current()->percent());
        $log = DB::table('audit_logs')->where('action', 'deposit.tariff.updated')->sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame(['admin' => 1000, 'bps' => 70, 'unique' => false, 'reason' => 'Tarif layanan baru'], json_decode($log->after, true));
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    public function test_preset_saves_the_admin_choice_and_still_requires_member_consent(): void
    {
        $this->actingAs($this->admin)->post(route('admin.deposit-tariff.update'), [
            'admin_fee' => 0, 'unique_enabled' => '1', 'deduction_percent' => '0,7',
            'password' => 'password', 'reason' => 'Aktifkan kode unik untuk deposit',
        ])->assertSessionHas('notice');
        $this->assertTrue(DepositTariff::current()->unique);
        $this->assertSame(70, DepositTariff::current()->bps);
        $this->assertSame(0, DepositTariff::current()->admin);
        $this->actingAs($this->member);
        $summary = $this->postJson('/deposit/rincian', self::SAMPLE)->assertOk()->assertJsonPath('credit', 99300)->json();
        $this->assertGreaterThanOrEqual(1, $summary['unique']);
        $this->assertLessThanOrEqual(999, $summary['unique']);
        $this->assertSame(100000 + $summary['unique'], $summary['total']);
        $this->postJson('/deposit', self::SAMPLE + ['quote' => $summary['quote']])->assertJsonValidationErrors('terms');
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['QRIS', ['qr_string' => null]])]
    #[TestWith(['QRIS', ['qr_string' => '000201010212530336054061010015802ID6304669A']])]
    #[TestWith(['QRIS', ['qr_string' => '000201010212530336054061010005802ID6304BED4']])]
    #[TestWith(['BRIVA', ['pay_code' => 'https://example.test/pay']])]
    public function test_unusable_payment_code_is_quarantined_without_sending_member_to_checkout(string $method, array $changes): void
    {
        $this->simulate(changes: $changes);
        $this->configure(1000, '1');
        $input = $this->preview(['amount' => 100000, 'method' => $method]);
        $this->postJson('/deposit', $input)->assertCreated()->assertJsonPath('state', 'review')
            ->assertJsonPath('payment', null)->assertDontSee('tripay.co.id');
        $bill = Deposit::sole();
        $this->assertTrue($bill->needs_review);
        $this->assertNull($bill->payment_data);
        $this->getJson(route('deposits.continue', $bill))->assertConflict();
        $this->pay($bill);
        $this->assertSame('unpaid', $bill->refresh()->status);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertSentCount(2);
    }

    public function test_checkout_uses_gross_invoice_merchant_fee_is_not_deducted_again_and_signed_callback_credits_once(): void
    {
        $this->simulate();
        $this->configure(1000, '1');
        $input = $this->preview();
        $this->assertDatabaseCount('deposits', 0);
        Http::assertSentCount(1);
        $this->post('/deposit', $input)->assertRedirect(route('deposits.show', Deposit::sole()));
        $bill = Deposit::sole();
        $this->assertTrue(Str::isUuid($bill->quote_id));
        $this->assertTrue($bill->terms_accepted_at->equalTo(now()));
        $this->assertTrue(app(TripayDriver::class)->matchesInvoice($bill));
        $this->assertSame([99000, 1000, 1000, 1450, 0], [$bill->amount, $bill->admin_fee, $bill->deduction, $bill->merchant_fee, $bill->fee]);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->get(route('deposits.continue', $bill))->assertRedirect(route('deposits.show', $bill));
        $this->configure(500, '2');
        $this->pay($bill);
        $this->pay($bill);
        $this->assertSame('paid', $bill->refresh()->status);
        $this->assertFalse($bill->needs_review);
        $this->assertSame(99000, app(WalletService::class)->amount($this->member->id));
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseCount('deposits', 1);
        Http::assertSentCount(2);
        $this->get('/deposit/riwayat')->assertOk()->assertSee('Rp101.000')->assertSee('Rp99.000')
            ->assertDontSee('Rp1.450')->assertDontSee('Rp99.550')->assertDontSee($bill->quote_id);
        $this->actingAs($this->admin)->get('/admin/deposit')->assertOk()
            ->assertSee('Rp1.450')->assertSee('Rp99.550')->assertSee('Rp101.000')->assertSee('Rp99.000');
        $csv = $this->get('/admin/deposit/unduh?breakdown=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('nominal_input,admin,potongan,potongan_bps,total_bayar,biaya_merchant,penerimaan_merchant', $csv);
        $this->assertStringContainsString('100000,1000,1000,100,101000,1450,99550', $csv);
        $this->assertStringNotContainsString($bill->quote_id, $csv);
    }

    public function test_va_customer_fee_is_added_to_payment_only_and_detail_uses_the_same_frozen_values(): void
    {
        $this->simulate(1500, 2500);
        $this->configure(1000, '2');
        $input = $this->preview(['method' => 'BRIVA', 'amount' => 100000]);
        $this->post('/deposit', $input)->assertRedirect(route('deposits.show', Deposit::sole()));
        $bill = Deposit::sole();
        $amounts = DepositAmounts::stored($bill);
        $this->assertSame(103500, $amounts->total());
        $this->assertSame(98000, $amounts->credit());
        $this->assertSame(99500, $amounts->received());
        Http::fake(['https://tripay.co.id/api/transaction/detail*' => Http::response(['success' => true, 'data' => [
            'reference' => $bill->gateway_ref, 'merchant_ref' => $bill->merchant_ref, 'payment_method' => 'BRIVA',
            'amount' => 103500, 'fee_customer' => 2500, 'fee_merchant' => 1500, 'total_fee' => 4000,
            'amount_received' => 99500, 'status' => 'PAID', 'paid_at' => (string) now()->timestamp,
            'expired_time' => $bill->expired_at->timestamp, 'customer_email' => $this->member->email,
        ]])]);
        $this->assertSame('paid', app(DepositService::class)->reconcile($bill, app(TripayDetail::class), false));
        $this->assertSame(98000, app(WalletService::class)->amount($this->member->id));
        $this->assertDatabaseCount('balance_mutations', 1);
    }

    #[TestWith([['fee_customer' => 25, 'fee_merchant' => 1425]])]
    #[TestWith([['total_fee' => 0]])]
    #[TestWith([['total_amount' => 99000]])]
    #[TestWith([['amount_received' => 99000]])]
    public function test_even_signed_callback_with_wrong_breakdown_is_quarantined(array $change): void
    {
        $this->simulate();
        $this->configure(1000, '1');
        $this->confirmDeposit(self::SAMPLE)->assertRedirect(route('deposits.show', Deposit::sole()));
        $bill = Deposit::sole();
        $this->pay($bill, $change);
        $this->pay($bill);
        $this->assertTrue($bill->refresh()->needs_review);
        $this->assertSame('unpaid', $bill->status);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    #[TestWith(['admin_fee', 999])]
    #[TestWith(['merchant_fee', 0])]
    #[TestWith(['deduction_bps', 101])]
    #[TestWith(['deduction', 0])]
    #[TestWith(['quote_id', null])]
    #[TestWith(['terms_accepted_at', null])]
    public function test_frozen_invoice_proof_covers_each_new_amount_and_consent(string $column, mixed $value): void
    {
        $this->simulate();
        $this->configure(1000, '1');
        $this->confirmDeposit(self::SAMPLE);
        $bill = Deposit::sole();
        $bill->update([$column => $value]);
        $this->assertFalse(app(TripayDriver::class)->matchesInvoice($bill->refresh()));
        $this->get(route('deposits.continue', $bill))->assertSessionHasErrors('h2h');
        $this->pay($bill);
        $this->assertTrue($bill->refresh()->needs_review);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_create_fee_changes_after_acceptance_do_not_redirect_or_retry_at_gateway(): void
    {
        $this->simulate(changes: ['fee_merchant' => 1470, 'total_fee' => 1470, 'amount_received' => 98530]);
        $input = $this->preview();
        $this->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->post('/deposit', $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas('deposits', ['needs_review' => true, 'gateway_ref' => null, 'checkout_url' => null]);
        $this->assertDatabaseCount('deposits', 1);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertSentCount(2);
    }

    #[TestWith(['QRIS', 0, 500])]
    #[TestWith(['QRIS', '700', 0])]
    #[TestWith(['QRIS', -1, 0])]
    #[TestWith(['QRIS', 100000, 0])]
    #[TestWith(['BNIVA', 0, 0])]
    #[TestWith(['QRIS', 0, PHP_INT_MAX])]
    public function test_untrusted_fee_calculator_or_customer_qris_surcharge_never_creates_an_invoice(string $code, mixed $merchant, mixed $customer): void
    {
        $this->gateway();
        Http::fake(['*' => Http::response(['success' => true, 'data' => [
            ['code' => $code, 'total_fee' => compact('merchant', 'customer')],
        ]])]);
        $this->assertContains($this->postJson('/deposit/rincian', self::SAMPLE)->status(), [422, 503]);
        $this->assertDatabaseCount('deposits', 0);
        Http::assertSentCount(1);
    }

    public function test_calculator_connection_failure_does_not_reserve_quota_or_make_a_payment_request(): void
    {
        $this->gateway();
        Http::fake(['*' => Http::failedConnection()]);
        $this->postJson('/deposit/rincian', self::SAMPLE)->assertStatus(503)->assertJsonMissingPath('trace');
        $this->assertSame(0, app(DepositService::class)->activeInvoiceCount($this->member->id));
        $this->assertDatabaseCount('deposits', 0);
        Http::assertSentCount(1);
    }

    private function withCode(int $merchant = 703): void
    {
        $this->simulate($merchant);
        DepositTariff::configure($this->admin, 0, '0,7', 'Tarif layanan dengan kode unik', true);
        $this->mock(DepositCode::class)->shouldReceive('choose')->andReturn(458);
    }

    public function test_popup_keeps_user_here_and_only_callback_can_credit_and_refresh_each_view(): void
    {
        $this->withCode();
        $this->postJson('/deposit', self::SAMPLE)->assertUnprocessable();
        Http::assertNothingSent();
        $input = $this->preview();
        $response = $this->postJson('/deposit', $input)->assertCreated()
            ->assertJsonPath('state', 'unpaid')->assertJsonPath('kind', 'qr')->assertJsonPath('balance', 0)
            ->assertJsonPath('summary.unique', 458)->assertJsonPath('summary.deduction', 700)
            ->assertJsonPath('summary.credit', 99300)->assertJsonPath('summary.total', 100458);
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $bill = Deposit::sole();
        $this->assertSame(100458, $bill->reserved_total);
        $this->assertNotSame($bill->payment_data, $response->json('payment'));
        $this->assertSame('000201010212530336054061004585802ID63046C30', $response->json('payment'));
        foreach (['merchant_fee', 'invoice_mac', 'quote_id', 'reserved_total', 'checkout_url', 'payment_data', 'gateway_ref', 'margin', 'tripay.co.id'] as $field) {
            $this->assertStringNotContainsString($field, $response->getContent());
        }
        $statusUrl = route('deposits.status', ['ids' => [$bill->id]]);
        $reopen = route('deposits.continue', $bill);
        $detail = route('deposits.show', $bill);
        $this->getJson($reopen)->assertOk()->assertJsonPath('payment', $response->json('payment'))->assertJsonPath('id', $bill->id);
        $this->get($detail)->assertOk()->assertSee('Menunggu pembayaran')->assertSee('Rp100.458')
            ->assertSee('Rp99.300')->assertDontSee('tripay.co.id')->assertDontSee('Biaya merchant');
        $this->getJson($statusUrl)->assertOk()->assertExactJson(['invoices' => [['id' => $bill->id, 'state' => 'unpaid']], 'balance' => null]);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->actingAs(User::factory()->create())->get($detail)->assertNotFound();
        $this->getJson($statusUrl)->assertExactJson(['invoices' => [], 'balance' => null]);
        $this->getJson($reopen)->assertConflict()->assertJsonMissingPath('payment');
        $this->actingAs($this->member);
        $payment = ['total_amount' => 100458, 'fee_merchant' => 703, 'total_fee' => 703, 'amount_received' => 99755];
        $this->pay($bill, $payment);
        $this->pay($bill, $payment);
        $this->getJson($statusUrl)->assertOk()->assertExactJson(['invoices' => [['id' => $bill->id, 'state' => 'paid']], 'balance' => 99300]);
        $this->assertNull($bill->refresh()->reserved_total);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->get($detail)->assertOk()->assertSee('Deposit berhasil')->assertSee('+Rp99.300')->assertDontSee('data-payload')->assertDontSee('data-remaining');
        $this->getJson($reopen)->assertConflict()->assertJsonMissingPath('payment');
        $this->get('/admin/deposit')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/deposit')->assertOk()
            ->assertViewHas('settlements', [['method' => 'QRIS', 'count' => 1, 'credited' => 99300, 'received' => 99755, 'cost' => 703, 'net' => 455]]);
        $this->get('/admin/deposit?status=unpaid')->assertViewHas('settlements', []);
        $bill->update(['needs_review' => true]);
        $this->get('/admin/deposit')->assertViewHas('settlements', []);
        Http::assertSentCount(2);
    }

    public function test_i_can_see_an_actual_negative_settlement_only_in_admin_and_only_for_paid_bills(): void
    {
        $this->withCode(1453);
        $this->postJson('/deposit', $this->preview())->assertCreated();
        $bill = Deposit::sole();
        $this->pay($bill, ['total_amount' => 100458, 'fee_merchant' => 1453, 'total_fee' => 1453, 'amount_received' => 99005]);
        foreach (['/deposit', '/deposit/riwayat', route('deposits.show', $bill), '/dashboard'] as $page) {
            $this->get($page)->assertOk()->assertDontSee('−Rp295')->assertDontSee('Rp1.453')->assertDontSee('Rekap penyelesaian');
        }
        $this->actingAs($this->admin)->get('/admin/deposit')->assertOk()->assertSee('−Rp295')
            ->assertViewHas('settlements', fn ($rows) => $rows[0]['net'] === -295);
    }

    public function test_active_code_collisions_do_not_issue_another_invoice_and_expiry_releases_it(): void
    {
        $this->withCode();
        $this->postJson('/deposit', $this->preview())->assertCreated();
        $other = User::factory()->create();
        $this->actingAs($other);
        $this->postJson('/deposit', $this->preview())->assertConflict();
        $this->assertDatabaseCount('deposits', 1);
        Http::assertSentCount(3);
        $bill = Deposit::sole();
        $this->travelTo($bill->expired_at);
        app(DepositService::class)->expire();
        $this->assertNull($bill->refresh()->reserved_total);
        $this->assertSame('expired', $bill->status);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_payment_instructions_cannot_be_swapped_reused_or_shown_for_another_amount(): void
    {
        $this->withCode();
        $this->postJson('/deposit', $this->preview())->assertCreated();
        $bill = Deposit::sole();
        $this->assertNotNull(DepositPayment::seal($bill, ['qr_string' => '00020101021253033605409100458.005802ID630460B8']));
        foreach (['000201010212530336054061004575802ID6304E703', '000201010212530384054061004585802ID630400A6',
            '000201010212530336054061004585802ID63046C31', '0002010102125303360540610045854061004585802ID6304F6AC', 'https://example.test/qr', '<svg>'] as $qr) {
            $this->assertNull(DepositPayment::seal($bill, ['qr_string' => $qr]));
        }
        $bill->update(['payment_data' => null]);
        $this->getJson(route('deposits.continue', $bill))->assertConflict()->assertJsonMissingPath('payment');
        $this->get(route('deposits.show', $bill))->assertOk()->assertDontSee('data-payload');
        $this->pay($bill, ['total_amount' => 100458, 'fee_merchant' => 703, 'total_fee' => 703, 'amount_received' => 99755]);
        $this->assertTrue($bill->refresh()->needs_review);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_only_active_owner_can_view_va_and_status_endpoint_is_bounded(): void
    {
        $this->simulate(500, 2500, ['pay_code' => '000017171717']);
        $input = $this->preview(['amount' => 100000, 'method' => 'BRIVA']);
        $this->postJson('/deposit', $input)->assertCreated()->assertJsonPath('kind', 'va')
            ->assertJsonPath('summary.total', 102500)->assertJsonPath('payment', '000017171717');
        $bill = Deposit::sole();
        $this->getJson(route('deposits.status', ['ids' => range(1, 21)]))->assertUnprocessable();
        $this->getJson(route('deposits.status', ['ids' => [$bill->id, $bill->id]]))->assertUnprocessable();
        $this->get(route('deposits.show', $bill))->assertOk()->assertSee('000017171717');
        User::whereKey($this->member->id)->update(['status' => 'frozen']);
        $this->get(route('deposits.show', $bill))->assertOk()->assertDontSee('000017171717');
        $this->getJson(route('deposits.continue', $bill))->assertForbidden();
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_active_payment_code_uses_remaining_space_and_respects_existing_reservations(): void
    {
        $this->assertSame(1, app(DepositCode::class)->choose('mock', 'QRIS', 9999999));
        $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'TEMP', 'reserved_total' => 10000000]);
        $this->expectException(H2hException::class);
        app(DepositCode::class)->choose('mock', 'QRIS', 9999999);
    }
}
