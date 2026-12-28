<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayChannels;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TripayChannelsTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private array $rows = [];

    private int $fee = 4250;

    private int $merchantFee = 0;

    private array $overrides = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->member = User::factory()->create(['whatsapp' => '6281234567812']);
        $this->actingAs($this->member);
        $this->activateDeposits();
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.tripay.live' => true,
            'h2h.tripay.key' => 'test-api', 'h2h.tripay.private_key' => 'test-secret',
            'h2h.tripay.merchant' => 'demo', 'h2h.tripay.merchant_channels' => true,
            'h2h.tripay.methods' => TripayChannels::METHODS,
        ]);
        TradingMode::guard();
        foreach (TripayChannels::METHODS as $method => $name) {
            $this->rows[$method] = [
                'code' => $method, 'name' => $name, 'active' => true,
                'minimum_amount' => $method === 'BRIVA' ? 11000 : 10000, 'maximum_amount' => 2500000,
                'type' => TripayChannels::kind($method) === 'wallet' ? 'redirect' : 'direct',
                'fee_customer' => ['flat' => 0, 'percent' => 0],
            ];
        }
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-api'));
            $this->assertStringStartsWith('https://tripay.co.id/api/', $request->url());
            if (str_ends_with($request->url(), '/merchant/payment-channel')) {
                return Http::response(['success' => true, 'data' => array_values($this->rows)]);
            }
            $customer = $this->fee;
            $merchant = $this->merchantFee;
            if (str_contains($request->url(), '/merchant/fee-calculator?')) {
                return Http::response(['success' => true, 'data' => [[
                    'code' => $request['code'], 'total_fee' => compact('merchant', 'customer'),
                ]]]);
            }
            $this->assertSame('https://tripay.co.id/api/transaction/create', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame(100000, $request['amount']);
            $this->assertSame(100000, $request['order_items'][0]['price']);
            $this->assertSame(route('callbacks.tripay'), $request['callback_url']);
            if (in_array(TripayChannels::kind($request['method']), ['wallet', 'store'], true)) {
                $this->assertSame('081234567812', $request['customer_phone']);
            }

            return Http::response(['success' => true, 'data' => $this->overrides + [
                'status' => 'UNPAID', 'merchant_ref' => $request['merchant_ref'], 'reference' => 'TTEST123456',
                'customer_email' => $request['customer_email'], 'payment_method' => $request['method'],
                'expired_time' => $request['expired_time'], 'checkout_url' => 'https://tripay.co.id/checkout/TTEST123456',
                'qr_string' => '000201010212530336054061000005802ID6304C5B2',
                'pay_code' => TripayChannels::kind($request['method']) === 'store' ? 'TST00023456' : '0000123456789',
                'fee_customer' => $customer, 'fee_merchant' => $merchant, 'total_fee' => $merchant + $customer,
                'amount' => 100000 + $customer, 'amount_received' => 100000 - $merchant,
            ]]);
        });
    }

    public static function methods(): array
    {
        return array_map(fn ($code) => [$code], array_keys(TripayChannels::METHODS));
    }

    private function quote(string $code): array
    {
        $input = ['method' => $code, 'amount' => 100000];
        $response = $this->postJson('/deposit/rincian', $input)->assertOk()->assertJsonPath('credit', 100000)
            ->assertJsonPath('total', 100000 + $this->fee)->assertDontSee('081234567812');
        if (TripayChannels::kind($code) === 'store') {
            $response->assertJsonPath('cashier', 3000)->assertJsonPath('cash_total', 106500);
        }

        return $input + ['quote' => $response->json('quote'), 'terms' => '1'];
    }

    #[DataProvider('methods')]
    public function test_every_method_issues_one_closed_invoice_and_one_credit(string $code): void
    {
        config(['h2h.admin_notifications' => true]);
        $kind = TripayChannels::kind($code);
        $this->fee = match ($kind) {
            'qr' => 0, 'store' => 3500, 'wallet' => 3000, default => $code === 'BCAVA' ? 5500 : 4250,
        };
        $this->merchantFee = $kind === 'qr' ? 1450 : 0;
        $approved = $this->quote($code);
        $response = $this->postJson('/deposit', $approved)->assertCreated()->assertJsonPath('kind', $kind)
            ->assertJsonPath('state', 'unpaid')->assertDontSee('tripay.co.id')->assertDontSee('081234567812');
        $bill = Deposit::sole();
        $this->assertSame($code, $bill->method);
        $this->assertFalse($bill->needs_review);
        $detail = $this->get(route('deposits.show', $bill))->assertOk();
        if ($kind === 'wallet') {
            $local = route('deposits.wallet', $bill);
            $response->assertJsonPath('payment', $local);
            $detail->assertSee($local)->assertDontSee('tripay.co.id');
            $this->get($local)->assertRedirect($bill->checkout_url)->assertHeader('Referrer-Policy', 'no-referrer');
            $this->actingAs(User::factory()->create())->getJson($local)->assertStatus(409);
            $this->actingAs($this->member);
        } elseif ($kind === 'store') {
            $response->assertJsonPath('payment', 'TST00023456')->assertJsonPath('summary.cash_total', 106500);
            $detail->assertSee('TST00023456')->assertSee('Rp106.500');
            $this->assertStringNotContainsString('TST00023456', $bill->payment_data);
        } elseif ($kind === 'qr') {
            $detail->assertSee('Unduh QRIS');
        } else {
            $response->assertJsonPath('payment', '0000123456789');
        }
        $this->postJson('/deposit', $approved)->assertStatus(409);
        $this->assertDatabaseCount('deposits', 1);
        Http::assertSentCount(5);
        $raw = json_encode([
            'merchant_ref' => $bill->merchant_ref, 'reference' => $bill->gateway_ref, 'payment_method_code' => $code,
            'total_amount' => 100000 + $this->fee, 'amount_received' => 100000 - $this->merchantFee,
            'fee_customer' => $this->fee, 'fee_merchant' => $this->merchantFee, 'total_fee' => $this->fee + $this->merchantFee,
            'status' => 'PAID', 'is_closed_payment' => 1, 'paid_at' => now()->timestamp,
        ], JSON_THROW_ON_ERROR);
        for ($i = 0; $i < 2; $i++) {
            $this->call('POST', '/api/callbacks/tripay', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_EVENT' => 'payment_status',
                'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $raw, 'test-secret'),
            ], $raw)->assertOk();
        }
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseCount('admin_notifications', 2);
        $this->assertDatabaseHas('admin_notifications', ['kind' => 'deposit.paid', 'source_id' => $bill->id, 'amount' => 100000]);
        $this->assertDatabaseHas('balances', ['user_id' => $this->member->id, 'amount' => 100000]);
        if ($kind === 'wallet') {
            $this->getJson($local)->assertStatus(409);
        }
    }

    public function test_customer_qris_is_visible_but_not_payable_and_unavailable_channels_stay_hidden(): void
    {
        foreach (['QRIS', 'QRIS2'] as $code) {
            $this->rows[$code]['fee_customer']['flat'] = 750;
        }
        $this->rows['MANDIRIVA']['active'] = false;
        $this->rows['OVO']['type'] = 'wrong';
        $this->rows[] = ['code' => 'ALIEN', 'active' => true, 'name' => 'Kanal asing'];
        DB::table('settings')->insert(['key' => 'deposit_method.BCAVA', 'value' => 'off']);
        $this->get('/deposit')->assertOk()->assertSee('QRIS by ShopeePay')
            ->assertSee('value="QRIS2" disabled', false)->assertSee('value="QRIS" disabled', false)
            ->assertSee('value="BNIVA"', false)->assertDontSee('value="BCAVA"', false)
            ->assertDontSee('value="MANDIRIVA"', false)->assertDontSee('Kanal asing')->assertDontSee('value="OVO"', false);
        foreach (['QRIS', 'QRIS2', 'MANDIRIVA', 'OVO'] as $code) {
            $this->postJson('/deposit/rincian', ['method' => $code, 'amount' => 100000])->assertStatus(409);
        }
        Http::assertSentCount(1);
    }

    #[TestWith(['fee'])]
    #[TestWith(['channel'])]
    #[TestWith(['phone'])]
    public function test_changes_before_confirmation_require_a_new_quote_without_creating_a_bill(string $field): void
    {
        $approved = $this->quote('OVO');
        match ($field) {
            'fee' => $this->fee++,
            'channel' => $this->rows['OVO']['active'] = false,
            'phone' => User::whereKey($this->member->id)->update(['whatsapp' => '6281234500000']),
        };
        $this->postJson('/deposit', $approved)->assertStatus(409);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_channel_limits_are_checked_on_the_server(): void
    {
        foreach ([10000, 2500001] as $amount) {
            $this->postJson('/deposit/rincian', ['method' => 'BRIVA', 'amount' => $amount])->assertUnprocessable();
        }
        Http::assertSentCount(1);
    }

    #[TestWith(['OVO', ['checkout_url' => 'https://tripay.co.id/checkout/OTHER']])]
    #[TestWith(['DANA', ['checkout_url' => 'https://tripay.co.id/checkout/TTEST123456?redirect=bad']])]
    #[TestWith(['INDOMARET', ['pay_code' => 'https://example.test']])]
    public function test_unsafe_instructions_cannot_be_reopened(string $code, array $overrides): void
    {
        $this->overrides = $overrides;
        $this->fee = 3500;
        $this->postJson('/deposit', $this->quote($code))->assertCreated()->assertJsonPath('state', 'review')->assertJsonPath('payment', null);
        $this->assertFalse(app(DepositService::class)->canReopen($this->member, Deposit::sole()));
    }
}
