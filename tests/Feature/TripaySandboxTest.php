<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Deposits\DepositAmounts;
use App\Services\Deposits\DepositTariff;
use App\Services\Deposits\TripayDriver;
use App\Services\Deposits\TripaySandbox;
use App\Services\H2hException;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TripaySandboxTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/deposit/verifikasi-tripay';

    private const API = 'https://tripay.co.id/api-sandbox/';

    private const TABLE = 'tripay_sandbox_invoices';

    private const TEST_KEY = 'sandbox-test-secret';

    private array $transaction = [];

    private string $status = 'UNPAID';

    private int $sends = 0;

    private int $detailReads = 0;

    private array $detailChanges = [];

    private int $matches = 1;

    private string $method = 'MANDIRIVA';

    private int $customer = 0;

    private int $merchant = 4250;

    private array $channels = [
        ['active' => true, 'code' => 'MANDIRIVA', 'name' => 'Mandiri Virtual Account'],
        ['active' => true, 'code' => 'BRIVA', 'name' => 'BRI Virtual Account', 'minimum_amount' => 11000],
        ['active' => true, 'code' => 'QRIS2', 'name' => 'QRIS', 'maximum_amount' => 5000000],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        config(['h2h.tripay_sandbox' => ['enabled' => true, 'merchant' => 'TEST', 'key' => 'DEV-test', 'private_key' => self::TEST_KEY]]);
    }

    private function gateway(array $changes = [], bool $timeout = false): void
    {
        Http::fake(function (Request $request) use ($changes, $timeout) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer DEV-test'));
            $this->assertStringStartsWith(self::API, $request->url());
            $path = explode('?', substr($request->url(), strlen(self::API)))[0];
            if ($path === 'merchant/payment-channel') {
                $this->assertSame('GET', $request->method());
                $data = $this->channels;
            } elseif ($path === 'merchant/fee-calculator') {
                $this->assertSame('GET', $request->method());
                $this->assertSame($this->method, $request['code']);
                $data = [['code' => $this->method, 'total_fee' => ['customer' => $this->customer, 'merchant' => $this->merchant]]];
            } elseif ($path === 'transaction/create') {
                $this->sends++;
                $this->assertSame('POST', $request->method());
                $this->assertSame($this->method, $request['method']);
                $this->assertSame('sakustok-sandbox@example.com', $request['customer_email']);
                $this->assertSame('http://localhost/api/tripay/callback', $request['callback_url']);
                $this->assertSame('http://localhost/deposit/verifikasi-tripay/'.$request['merchant_ref'], $request['return_url']);
                $this->assertSame(50000, $request['amount']);
                $this->assertSame($request['amount'], $request['order_items'][0]['price']);
                $this->assertSame(hash_hmac('sha256', 'TEST'.$request['merchant_ref'].'50000', self::TEST_KEY), $request['signature']);
                $data = $this->transaction = $changes + [
                    'reference' => 'UJI001', 'merchant_ref' => $request['merchant_ref'],
                    'customer_email' => $request['customer_email'], 'payment_method' => $this->method,
                    'callback_url' => $request['callback_url'], 'return_url' => $request['return_url'],
                    'status' => 'UNPAID', 'pay_code' => '00123456789', 'expired_time' => $request['expired_time'],
                    'amount' => 50000 + $this->customer, 'fee_merchant' => $this->merchant, 'fee_customer' => $this->customer,
                    'total_fee' => $this->merchant + $this->customer, 'amount_received' => 50000 - $this->merchant,
                ];
                if ($timeout) {
                    return Http::failedConnection()($request);
                }
            } elseif ($path === 'merchant/transactions') {
                $this->assertSame('GET', $request->method());
                $this->assertSame($this->transaction['merchant_ref'], $request['merchant_ref']);
                $row = $this->transaction;
                $row['expired_at'] = $row['expired_time'];
                unset($row['expired_time']);
                $data = array_fill(0, $this->matches, $row);
            } else {
                $this->detailReads++;
                $this->assertSame('transaction/detail', $path);
                $this->assertSame('GET', $request->method());
                $this->assertSame($this->transaction['reference'], $request['reference']);
                $data = $this->detailChanges + ['status' => $this->status, 'paid_at' => $this->status === 'PAID' ? now()->timestamp : null] + $this->transaction;
            }

            return Http::response(['success' => true, 'data' => $data]);
        });
    }

    private function preview(): string
    {
        return $this->post(self::PAGE.'/rincian', ['amount' => 50000, 'method' => $this->method])->assertOk()
            ->assertSee('Rp50.000')->assertSee('Buat tagihan')->assertDontSee(self::TEST_KEY)
            ->viewData('review')['quote'];
    }

    private function issue(): string
    {
        $quote = $this->preview();
        $response = $this->post(self::PAGE.'/tagihan', ['quote' => $quote, 'terms' => '1']);
        $ref = DB::table(self::TABLE)->value('merchant_ref');
        $response->assertRedirect(self::PAGE.'/'.$ref);

        return $ref;
    }

    private function notify(array $changes = [], string $path = '/api/tripay/callback', string $key = self::TEST_KEY): TestResponse
    {
        $body = json_encode($changes + [
            'merchant_ref' => $this->transaction['merchant_ref'] ?? 'UNKNOWN', 'reference' => 'UJI001',
            'payment_method_code' => $this->method, 'is_closed_payment' => 1,
            'total_amount' => 50000 + $this->customer, 'fee_customer' => $this->customer, 'fee_merchant' => $this->merchant,
            'total_fee' => $this->customer + $this->merchant, 'amount_received' => 50000 - $this->merchant,
            'status' => 'PAID', 'paid_at' => now()->timestamp,
        ], JSON_THROW_ON_ERROR);

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $body, $key),
        ], $body);
    }

    private function noMoney(): void
    {
        foreach (['deposits', 'balance_mutations', 'transactions', 'transaction_attempts', 'webhook_deliveries'] as $name) {
            $this->assertDatabaseCount($name, 0);
        }
        $this->assertSame(0, (int) DB::table('balances')->sum('amount'));
        $this->assertFalse(TradingMode::depositActivated());
    }

    public function test_signed_reviewer_can_try_one_invoice_without_an_account_or_access_to_member_data(): void
    {
        $this->gateway();
        DB::table('settings')->insert(['key' => 'support_whatsapp', 'value' => '6281234567890']);
        $this->get(self::PAGE)->assertRedirect('/login');
        $this->post(self::PAGE.'/rincian', ['amount' => 50000])->assertForbidden();
        $this->get(self::PAGE.'/akses')->assertForbidden();
        $link = URL::temporarySignedRoute('tripay.sandbox.invite', now()->addMinutes(5));
        $this->get($link.'&altered=1')->assertForbidden();
        $this->get($link)->assertRedirect(self::PAGE)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get(self::PAGE)->assertOk()->assertSee('Jangan transfer uang')->assertHeader('X-LiteSpeed-Cache-Control', 'no-cache')
            ->assertSee('WhatsApp Support')->assertSee('https://wa.me/6281234567890');
        $this->get('/deposit')->assertRedirect('/login');
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $ref = $this->issue();
        $this->get(self::PAGE.'/'.$ref)->assertOk()->assertSee('00123456789')->assertSee('UJI001')->assertDontSee(self::TEST_KEY);
        $this->assertStringNotContainsString('00123456789', DB::table(self::TABLE)->value('payment_code'));
        $this->get(self::PAGE)->assertRedirect(self::PAGE.'/'.$ref);
        $this->travel(6)->minutes();
        $this->get(self::PAGE.'/'.$ref)->assertForbidden();
        $this->get($link)->assertForbidden();
        $this->assertDatabaseCount('users', 0);
        $this->noMoney();
    }

    public function test_verified_member_can_only_access_own_simulation_and_cannot_spend_it(): void
    {
        $this->gateway();
        $member = User::factory()->create();
        $this->actingAs($member)->get('/deposit')->assertOk()->assertSee('TriPay Sandbox')
            ->assertSee('Jangan transfer uang')->assertSee('Pilih nominal')->assertSee('Mandiri Virtual Account')
            ->assertSee('Periksa rincian')->assertDontSee('Buka simulasi')->assertDontSee('Belum ada metode pembayaran')
            ->assertSee(route('tripay.sandbox.review'), false)->assertSee('name="method"', false)
            ->assertSee('BRI Virtual Account')->assertSee('QRIS');
        $ref = $this->issue();
        $this->assertStringStartsWith('SKS-DEP-', $ref);
        $this->get('/deposit')->assertSee('Lihat tagihan')->assertSee(route('tripay.sandbox.show', $ref), false)->assertDontSee('Pilih nominal');
        $this->get(self::PAGE.'/'.$ref)->assertSee('Cek status')->assertSee('Total bayar')->assertSee('Nomor VA Mandiri')
            ->assertDontSee('tagihan uji')->assertDontSee('simulasi')->assertSee('TriPay Sandbox');
        $this->actingAs(User::factory()->create())->get(self::PAGE.'/'.$ref)->assertNotFound();
        $this->post(self::PAGE.'/'.$ref.'/status')->assertNotFound();
        $this->actingAs(User::factory()->unverified()->create())->get(self::PAGE)->assertForbidden();
        $this->actingAs(User::factory()->create(['status' => 'frozen']))->get(self::PAGE)->assertForbidden();
        $this->actingAs($member)->get(self::PAGE.'/'.$ref)->assertOk();
        $this->noMoney();
    }

    public function test_only_active_merchant_channels_with_eligible_amounts_can_issue_an_invoice(): void
    {
        $this->channels[] = ['active' => false, 'name' => 'Disabled VA', 'code' => 'BNIVA'];
        $this->channels[] = ['active' => true, 'name' => 'Outside VA', 'code' => 'BCAVA', 'minimum_amount' => 500000];
        $this->channels[] = ['active' => true, 'name' => '<img src=bad>', 'code' => 'BAD'];
        $this->channels[1]['minimum_amount'] = 100000;
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $page = $this->get(self::PAGE)->assertOk()->assertSee('QRIS')->assertSee('BRI Virtual Account')
            ->assertDontSee('Disabled VA')->assertDontSee('Outside VA')->assertDontSee('src=bad');
        $this->assertSame([100000, 250000], $page->viewData('channels')['BRIVA']['amounts']);
        $this->post(self::PAGE.'/rincian', ['amount' => 50000])->assertSessionHasErrors('method');
        foreach (['BNIVA', 'BCAVA', 'BRIVA', 'BAD', 'UNKNOWN', 'QRIS'] as $method) {
            $this->post(self::PAGE.'/rincian', ['amount' => 50000, 'method' => $method])->assertSessionHasErrors('h2h');
        }
        $this->assertSame(0, $this->sends);
        $this->noMoney();
    }

    public function test_unavailable_channel_feed_does_not_invent_a_payment_method(): void
    {
        Http::fake([self::API.'merchant/payment-channel' => Http::response([], 503)]);
        $this->actingAs(User::factory()->create())->get('/deposit')->assertOk()->assertSee('Muat ulang')
            ->assertDontSee('Mandiri Virtual Account')->assertDontSee('Periksa rincian');
        $this->post(self::PAGE.'/rincian', ['amount' => 50000, 'method' => 'MANDIRIVA'])->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->noMoney();
    }

    public function test_method_consent_availability_and_fees_are_rechecked_before_issue(): void
    {
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $payload = ['quote' => $this->preview(), 'terms' => '1'];
        $this->post(self::PAGE.'/tagihan', $payload + ['method' => 'BRIVA'])->assertSessionHasErrors('method');
        $this->channels[0]['active'] = false;
        $this->post(self::PAGE.'/tagihan', $payload)->assertSessionHasErrors('sandbox');
        $this->channels[0]['active'] = true;
        $this->merchant++;
        $this->post(self::PAGE.'/tagihan', $payload)->assertSessionHasErrors('sandbox');
        $this->merchant--;
        $this->customer++;
        $this->post(self::PAGE.'/tagihan', $payload)->assertSessionHasErrors('sandbox');
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->noMoney();
    }

    public function test_bri_is_preserved_for_status_and_callback_after_channel_deactivation(): void
    {
        $this->method = 'BRIVA';
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->channels = [];
        $this->get(self::PAGE.'/'.$ref)->assertSee('Nomor VA BRI')->assertSee('00123456789')->assertDontSee('Mandiri');
        $this->notify(['payment_method_code' => 'MANDIRIVA'])->assertConflict();
        $this->detailChanges = ['payment_method' => 'MANDIRIVA'];
        $this->post(self::PAGE.'/'.$ref.'/status')->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas(self::TABLE, ['method' => 'BRIVA', 'status' => 'unpaid']);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['method' => 'BRIVA', 'status' => 'paid']);
        $this->noMoney();
    }

    public function test_qris_uses_the_sandbox_breakdown_and_a_verified_dynamic_code_without_credit(): void
    {
        $this->method = 'QRIS2';
        $this->customer = 1100;
        $this->merchant = 0;
        $qr = '00020101021253033605405511005802ID63049002';
        $this->gateway(['qr_string' => $qr, 'pay_code' => null]);
        $this->actingAs(User::factory()->create());
        $review = $this->post(self::PAGE.'/rincian', ['method' => 'QRIS2', 'amount' => 50000])
            ->assertOk()->assertSee('QRIS')->assertSee('Rp1.100')->assertSee('Rp51.100')->assertDontSee('Mandiri');
        $this->post(self::PAGE.'/tagihan', ['terms' => 1, 'quote' => $review->viewData('review')['quote']])->assertRedirect();
        $ref = $this->transaction['merchant_ref'];
        $this->assertDatabaseHas(self::TABLE, ['method' => 'QRIS2', 'fee_customer' => 1100, 'status' => 'unpaid']);
        $this->assertStringNotContainsString($qr, DB::table(self::TABLE)->value('payment_code'));
        $this->get(self::PAGE.'/'.$ref)->assertOk()->assertSee($qr)->assertSee('Unduh QRIS')->assertDontSee('Nomor VA');
        $this->notify(['total_amount' => 50000])->assertConflict();
        $this->notify(['payment_method_code' => 'QRIS'])->assertConflict();
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Pembayaran berhasil')->assertDontSee($qr);
        $this->noMoney();
        $this->expectException(H2hException::class);
        DepositAmounts::quote(DepositTariff::withoutFees(), 'QRIS2', 50000, 1100, 0, 0);
    }

    #[TestWith(['00020101021253033605405500005802ID6304AE00'])]
    #[TestWith(['00020101021253033605405511005802ID63049003'])]
    #[TestWith([null])]
    public function test_invalid_qr_and_external_images_are_not_displayed(?string $code): void
    {
        $this->method = 'QRIS2';
        $this->customer = 1100;
        $this->merchant = 0;
        $this->gateway(['qr_string' => $code, 'qr_url' => 'https://example.org/untrusted', 'pay_code' => null]);
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Cari tagihan')->assertDontSee('Unduh QRIS')->assertDontSee('example.org');
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'payment_code' => null]);
        $this->noMoney();
    }

    public function test_qris_recovery_reuses_the_same_order_and_never_displays_another_channel(): void
    {
        $this->method = 'QRIS2';
        $this->gateway(['qr_string' => '00020101021253033605405500005802ID6304AE00', 'pay_code' => null], true);
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->detailChanges = ['payment_method' => 'BRIVA'];
        $this->post(self::PAGE.'/'.$ref.'/status')->assertSessionHasErrors('h2h');
        $this->detailChanges = [];
        $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Unduh QRIS');
        $this->status = 'PAID';
        $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Pembayaran berhasil')->assertDontSee('Unduh QRIS');
        $this->assertSame(1, $this->sends);
        $this->noMoney();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_sandbox_qr_marker_uses_the_confirmed_checkout_for_the_same_invoice(bool $recover): void
    {
        $this->method = 'QRIS2';
        $this->customer = 1100;
        $this->merchant = 0;
        $url = 'https://tripay.co.id/checkout/DEV-TEST0001';
        $this->gateway(['reference' => 'DEV-TEST0001', 'pay_code' => null], $recover);
        $this->detailChanges = ['qr_string' => 'SANDBOX MODE', 'checkout_url' => $url];
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        if ($recover) {
            $this->get(self::PAGE.'/'.$ref)->assertSee('Cari tagihan');
            $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect(self::PAGE.'/'.$ref);
        }
        $this->get(self::PAGE.'/'.$ref)->assertOk()->assertSee('Lihat QRIS di TriPay')->assertSee($url)
            ->assertSee('Rp51.100')->assertSee('Menunggu pembayaran')->assertDontSee('SANDBOX MODE')->assertDontSee('Unduh QRIS');
        $this->assertSame(1, $this->sends);
        $this->assertSame(1, $this->detailReads);
        $this->assertStringNotContainsString($url, DB::table(self::TABLE)->value('payment_code'));
        $this->status = 'PAID';
        $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Pembayaran berhasil')->assertDontSee($url);
        $this->noMoney();
    }

    #[TestWith(['SANDBOX MODE', null])]
    #[TestWith(['SANDBOX MODE', 'https://tripay.co.id/checkout/DEV-OTHER'])]
    #[TestWith(['SANDBOX MODE', 'https://tripay.co.id.example.org/checkout/DEV-TEST0001'])]
    #[TestWith(['00020101021253033605405500005802ID6304AE00', 'https://tripay.co.id/checkout/DEV-TEST0001'])]
    #[TestWith(['00020101021253033605405511005802ID63049003', 'https://tripay.co.id/checkout/DEV-TEST0001'])]
    #[TestWith(['SANDBOX MODE!', 'https://tripay.co.id/checkout/DEV-TEST0001'])]
    public function test_checkout_never_masks_a_corrupt_qr_or_mismatched_detail(string $qr, ?string $url): void
    {
        $this->method = 'QRIS2';
        $this->customer = 1100;
        $this->merchant = 0;
        $this->gateway(['reference' => 'DEV-TEST0001', 'qr_string' => $qr, 'checkout_url' => 'https://tripay.co.id/checkout/DEV-TEST0001']);
        $this->detailChanges = ['checkout_url' => $url];
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Cari tagihan')->assertDontSee('Lihat QRIS di TriPay')->assertDontSee('Unduh QRIS');
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'payment_code' => null]);
        $this->noMoney();
    }

    #[TestWith(['QRIS2', 'https://tripay.co.id/checkout/DEV-TEST0001', true])]
    #[TestWith(['DANA', 'https://tripay.co.id/checkout/DEV-TEST0001', true])]
    #[TestWith(['DANA', 'https://tripay.co.id/checkout/DEV-OTHER', false])]
    #[TestWith(['QRIS2', 'https://tripay.co.id.example.org/checkout/DEV-TEST0001', false])]
    public function test_hosted_payment_is_only_used_for_an_exact_sandbox_reference(string $method, string $url, bool $valid): void
    {
        $this->channels[] = ['active' => true, 'code' => 'DANA', 'name' => 'DANA'];
        $this->method = $method;
        $this->gateway(['reference' => 'DEV-TEST0001', 'checkout_url' => $url, 'qr_string' => null, 'pay_code' => null]);
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $page = $this->get(self::PAGE.'/'.$ref)->assertOk();
        if ($valid) {
            $page->assertSee($url)->assertSee('rel="noopener noreferrer"', false)->assertDontSee('Nomor VA');
        } else {
            $page->assertDontSee($url)->assertSee('Cari tagihan');
        }
        $this->noMoney();
    }

    public function test_quote_binds_the_visitor_price_method_and_consent_and_cannot_be_issued_twice(): void
    {
        $this->gateway();
        $this->actingAs($user = User::factory()->create());
        $this->post(self::PAGE.'/rincian', ['amount' => 1])->assertSessionHasErrors('amount');
        $quote = $this->preview();
        $payload = ['quote' => $quote, 'terms' => '1'];
        $this->post(self::PAGE.'/tagihan', ['quote' => $quote])->assertSessionHasErrors('terms');
        $this->post(self::PAGE.'/tagihan', $payload + ['amount' => 1])->assertSessionHasErrors('amount');
        $this->actingAs(User::factory()->create())->post(self::PAGE.'/tagihan', $payload)->assertSessionHasErrors('sandbox');
        $this->assertSame(0, $this->sends);
        $this->actingAs($user)->post(self::PAGE.'/tagihan', $payload)->assertRedirect();
        $this->post(self::PAGE.'/tagihan', $payload)->assertRedirect(self::PAGE.'/'.DB::table(self::TABLE)->value('merchant_ref'));
        $this->assertSame(1, $this->sends);
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->noMoney();
    }

    public function test_stale_quote_and_changed_merchant_are_rejected_before_posting(): void
    {
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $payload = ['quote' => $this->preview(), 'terms' => '1'];
        config(['h2h.tripay_sandbox.merchant' => 'OTHER']);
        $this->post(self::PAGE.'/tagihan', $payload)->assertSessionHasErrors('sandbox');
        config(['h2h.tripay_sandbox.merchant' => 'TEST']);
        $this->travel(5)->minutes();
        $this->post(self::PAGE.'/tagihan', $payload)->assertSessionHasErrors('sandbox');
        $this->assertSame(0, $this->sends);
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_both_callback_routes_reject_cross_keys_and_only_valid_matching_sandbox_data_changes_the_demo_once(): void
    {
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        config(['h2h.tripay.private_key' => 'different-secret']);
        $this->notify(path: '/api/callbacks/tripay')->assertForbidden();
        $this->notify(key: 'different-secret')->assertForbidden();
        $this->notify(path: '/api/tripay/callback?not_signed=1')->assertForbidden();
        $this->notify(['total_amount' => 49999])->assertConflict();
        $this->notify(['payment_method_code' => 'BNIVA'])->assertConflict();
        $this->notify(['merchant_ref' => 'REAL-DEPOSIT'])->assertConflict();
        $this->notify(['reference' => 'other'])->assertConflict();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'unpaid']);
        $now = now()->timestamp;
        $this->notify()->assertOk()->assertExactJson(['success' => true]);
        $updated = DB::table(self::TABLE)->value('updated_at');
        $this->travel(5)->seconds();
        $this->notify(['paid_at' => $now])->assertOk();
        $this->assertSame($updated, DB::table(self::TABLE)->value('updated_at'));
        $this->notify(['status' => 'FAILED', 'paid_at' => null])->assertConflict();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Pembayaran berhasil')->assertSee('Tanda tangan terverifikasi')->assertDontSee('00123456789');
        $this->noMoney();
    }

    public function test_status_read_and_later_callback_match_without_second_issue_or_credit(): void
    {
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'unpaid']);
        $this->status = 'PAID';
        $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'paid', 'callback_at' => null]);
        $this->notify()->assertOk();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Pembayaran berhasil')->assertSee('Tanda tangan terverifikasi');
        $this->assertSame(1, $this->sends);
        $this->noMoney();
    }

    public function test_expired_bill_hides_payment_and_late_payment_does_not_revive_it(): void
    {
        $this->gateway();
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $at = now()->timestamp;
        $this->travel(61)->minutes();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Kedaluwarsa')->assertDontSee('00123456789');
        $this->notify()->assertConflict();
        $this->notify(['paid_at' => $at])->assertOk();
        $this->notify(['paid_at' => $at])->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review']);
        $this->noMoney();
    }

    public function test_adjusted_sandbox_expiry_is_verified_before_showing_the_va_and_pinned_for_subsequent_reads(): void
    {
        $expiry = now()->addHour()->addSeconds(61);
        $this->gateway(['expired_time' => $expiry->timestamp]);
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->assertSame(1, $this->detailReads);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'unpaid', 'expired_at' => $expiry->toDateTimeString()]);
        $this->get(self::PAGE.'/'.$ref)->assertOk()->assertSee('00123456789')->assertSee($expiry->copy()->timezone('Asia/Jakarta')->format('H:i:s'));
        $this->detailChanges = ['expired_time' => $expiry->timestamp + 1];
        $this->status = 'PAID';
        $this->post(self::PAGE.'/'.$ref.'/status')->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas(self::TABLE, ['status' => 'unpaid']);
        $this->detailChanges = [];
        $this->post(self::PAGE.'/'.$ref.'/status')->assertRedirect(self::PAGE.'/'.$ref);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'paid']);
        $this->assertSame(1, $this->sends);
        $this->noMoney();
    }

    #[TestWith([['pay_code' => '9900123456789']])]
    #[TestWith([['callback_url' => 'https://example.test/wrong']])]
    #[TestWith([['amount' => 51000]])]
    #[TestWith([['expired_time' => 123456]])]
    public function test_time_adjustment_needs_an_exact_second_response(array $changes): void
    {
        $this->gateway(['expired_time' => now()->timestamp + 3661]);
        $this->detailChanges = $changes;
        $this->actingAs(User::factory()->create());
        $ref = $this->issue();
        $this->get(self::PAGE.'/'.$ref)->assertSee('Cari tagihan')->assertDontSee('00123456789');
        $this->assertSame(1, $this->detailReads);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'reference' => null, 'payment_code' => null]);
        $this->noMoney();
    }

    #[TestWith([-1])]
    #[TestWith([121])]
    public function test_shortened_or_unbounded_sandbox_expiry_is_rejected(int $extension): void
    {
        $this->gateway(['expired_time' => now()->timestamp + 3600 + $extension]);
        $this->actingAs(User::factory()->create());
        $this->issue();
        $this->assertSame(0, $this->detailReads);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'reference' => null]);
        $this->noMoney();
    }

    public function test_recovery_reads_a_unique_existing_invoice_and_never_reissues_after_timeout(): void
    {
        $this->gateway(['expired_time' => now()->timestamp + 3661], true);
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $ref = $this->issue();
        $url = self::PAGE.'/'.$ref;
        $this->get($url)->assertSee('Cari tagihan')->assertDontSee('00123456789');
        $this->actingAs(User::factory()->create())->post($url.'/status')->assertNotFound();
        $this->actingAs($owner);
        foreach ([0, 2] as $n) {
            $this->matches = $n;
            $this->post($url.'/status')->assertSessionHasErrors('h2h');
            $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'reference' => null]);
        }
        $this->matches = 1;
        $this->detailChanges = ['reference' => 'OTHER'];
        $this->post($url.'/status')->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'reference' => null]);
        $this->detailChanges = [];
        $this->post($url.'/status')->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('00123456789')->assertDontSee('Cari tagihan');
        $this->assertDatabaseHas(self::TABLE, ['status' => 'unpaid', 'reference' => 'UJI001']);
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertSame(1, $this->sends);
        $this->noMoney();
    }

    #[TestWith([['amount' => 50001], false])]
    #[TestWith([['pay_code' => 'bad-code'], false])]
    #[TestWith([[], true])]
    public function test_unconfirmed_result_keeps_a_single_reservation(array $changes, bool $timeout): void
    {
        $this->gateway($changes, $timeout);
        $this->actingAs(User::factory()->create());
        $payload = ['quote' => $this->preview(), 'terms' => '1'];
        $this->post(self::PAGE.'/tagihan', $payload)->assertRedirect();
        $this->post(self::PAGE.'/tagihan', $payload)->assertRedirect();
        $this->assertSame(1, $this->sends);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'reference' => null]);
        $this->noMoney();
    }

    public function test_sandbox_cannot_enable_production_and_automatically_closes_when_live_starts(): void
    {
        $this->assertTrue(TripaySandbox::open());
        config(['h2h.tripay.live' => true, 'h2h.tripay.merchant' => 'TEST', 'h2h.tripay.key' => 'DEV-test', 'h2h.tripay.private_key' => 'different-secret']);
        $this->assertFalse(app(TripayDriver::class)->configured());
        $this->get(self::PAGE)->assertNotFound();
        config(['h2h.tripay.key' => 'different-key', 'h2h.tripay.private_key' => self::TEST_KEY]);
        $this->assertFalse(app(TripayDriver::class)->configured());
        $this->notify()->assertForbidden();
        $this->notify(path: '/api/callbacks/tripay')->assertForbidden();
        config(['h2h.tripay.live' => false, 'h2h.tripay.private_key' => null, 'h2h.tripay_sandbox.enabled' => false]);
        $this->get(self::PAGE)->assertNotFound();
        config(['h2h.tripay_sandbox.enabled' => true, 'h2h.tripay_sandbox.key' => 'not-a-sandbox-key']);
        $this->get(self::PAGE)->assertNotFound();
        Http::assertNothingSent();
    }
}
