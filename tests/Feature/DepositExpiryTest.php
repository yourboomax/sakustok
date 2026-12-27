<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositService;
use App\Services\H2hException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DepositExpiryTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private array $invoices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->member = User::factory()->create();
        $this->activateDeposits();
        Http::preventStrayRequests();
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false,
            'h2h.tripay.live' => true, 'h2h.tripay.reconcile' => true,
            'h2h.tripay.key' => 'fake', 'h2h.tripay.private_key' => 'fake-secret', 'h2h.tripay.merchant' => 'test',
        ]);
        Http::fake([
            'https://tripay.co.id/api/transaction/create' => function (Request $request) {
                $ref = 'TEST-'.(count($this->invoices) + 1);
                $this->invoices[$ref] = [
                    'reference' => $ref, 'merchant_ref' => $request['merchant_ref'], 'customer_email' => $request['customer_email'],
                    'payment_method' => $request['method'], 'amount' => $request['amount'], 'amount_received' => $request['amount'],
                    'total_fee' => 0, 'fee_customer' => 0, 'fee_merchant' => 0, 'status' => 'UNPAID',
                    'expired_time' => $request['expired_time'], 'checkout_url' => 'https://tripay.co.id/checkout/'.$ref,
                    'qr_string' => self::QRIS_50000,
                ];

                return Http::response(['success' => true, 'data' => $this->invoices[$ref]]);
            },
            'https://tripay.co.id/api/transaction/detail?reference=*' => function (Request $request) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

                return Http::response(['success' => true, 'data' => $this->invoices[$query['reference']]]);
            },
        ]);
    }

    private function issue(): Deposit
    {
        app(DepositService::class)->create($this->member, $this->reviewedDeposit($this->member));

        return Deposit::latest('id')->firstOrFail();
    }

    public function test_empty_environment_uses_one_hour_for_new_invoices(): void
    {
        $this->assertEmpty(env('DEPOSIT_EXPIRY_MINUTES'));
        $this->assertSame(60, config('h2h.tripay.expiry_minutes'));
        $this->assertTrue($this->issue()->expired_at->equalTo(now()->addHour()));
    }

    public static function durations(): array
    {
        return [
            [10, 10], ['1440', 1440], ['37', 37],
            [9, 60], [1441, 60], ['9', 60], ['1441', 60], ['15.5', 60], ['25menit', 60],
            ['1e2', 60], [true, 60], [null, 60], [[], 60],
        ];
    }

    #[DataProvider('durations')]
    public function test_duration_is_validated_before_storing_and_sending_the_deadline(mixed $value, int $minutes): void
    {
        config(['h2h.tripay.expiry_minutes' => $value]);
        $invoice = $this->issue();
        $expected = $invoice->created_at->addMinutes($minutes)->timestamp;
        $this->assertSame($expected, $invoice->expired_at->timestamp);
        $this->assertSame($expected, $this->invoices[$invoice->gateway_ref]['expired_time']);
    }

    public function test_member_pages_count_down_to_the_stored_deadline_only_for_open_invoices(): void
    {
        config(['h2h.tripay.expiry_minutes' => 37]);
        $invoice = $this->issue();
        $this->issue()->update(['status' => 'paid', 'paid_at' => now()]);
        config(['h2h.tripay.expiry_minutes' => 10]);
        $this->travel(11)->minutes();
        $this->actingAs($this->member);
        foreach (['/deposit', '/deposit/riwayat'] as $url) {
            $response = $this->get($url)->assertOk()->assertSee('Sisa waktu')->assertSee('data-remaining="1560"', false)
                ->assertSee($invoice->expired_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB')
                ->assertSee(route('deposits.continue', $invoice), false)->assertSee('Dibayar');
            $this->assertSame(1, substr_count($response->getContent(), 'role="timer"'));
        }
        $this->travelTo($invoice->expired_at);
        foreach (['/deposit', '/deposit/riwayat'] as $url) {
            $this->get($url)->assertOk()->assertSee('Kedaluwarsa')->assertDontSee('role="timer"', false)
                ->assertDontSee(route('deposits.continue', $invoice), false);
        }
    }

    public function test_quota_is_released_at_the_original_deadline_and_a_new_invoice_uses_the_new_duration(): void
    {
        config(['h2h.tripay.expiry_minutes' => 10, 'h2h.tripay.max_active_invoices' => 1]);
        $first = $this->issue();
        config(['h2h.tripay.expiry_minutes' => 90]);
        $this->travel(599)->seconds();
        try {
            $this->issue();
            $this->fail('Kuota harus tetap terpakai satu detik sebelum tenggat.');
        } catch (H2hException $error) {
            $this->assertSame(429, $error->http);
            $this->assertSame('29', $error->reason);
        }
        Http::assertSentCount(1);
        $this->travel(1)->second();
        $next = $this->issue();
        $this->assertSame('expired', $first->refresh()->status);
        $this->assertTrue($next->expired_at->equalTo(now()->addMinutes(90)));
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_local_expiration_uses_the_configured_minute_and_never_credits_a_late_payment(): void
    {
        config(['h2h.tripay.expiry_minutes' => 23]);
        $invoice = $this->issue();
        $this->travel(23 * 60 - 1)->seconds();
        app(DepositService::class)->expire();
        $this->assertSame('unpaid', $invoice->refresh()->status);
        $this->travel(1)->second();
        app(DepositService::class)->expire();
        $this->assertSame('expired', $invoice->refresh()->status);
        $this->invoices[$invoice->gateway_ref]['status'] = 'PAID';
        $this->invoices[$invoice->gateway_ref]['paid_at'] = now()->timestamp;
        $this->artisan('tripay:reconcile')->expectsOutputToContain('review-paid')->assertSuccessful();
        $this->assertTrue($invoice->refresh()->needs_review);
        $this->assertSame('expired', $invoice->status);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_payment_before_a_longer_deadline_is_credited_once_even_when_settings_change(): void
    {
        config(['h2h.tripay.expiry_minutes' => 90]);
        $invoice = $this->issue();
        config(['h2h.tripay.expiry_minutes' => 10]);
        $this->travelTo($invoice->expired_at->subSecond());
        $this->invoices[$invoice->gateway_ref]['status'] = 'PAID';
        $this->invoices[$invoice->gateway_ref]['paid_at'] = now()->timestamp;
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->travel(5)->minutes();
        app(DepositService::class)->expire();
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->assertSame('paid', $invoice->refresh()->status);
        $this->assertFalse($invoice->needs_review);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseHas('balance_mutations', ['reference_id' => $invoice->id, 'amount' => 50000]);
    }

    public function test_long_invoice_remains_payable_until_reconciliation_closes_it_at_expiry(): void
    {
        config(['h2h.tripay.expiry_minutes' => 1440]);
        $invoice = $this->issue();
        foreach (range(1, 15) as $attempt) {
            $this->travel(5)->minutes();
            $this->artisan('tripay:reconcile')->assertSuccessful();
        }
        $this->assertSame(14, $invoice->refresh()->check_count);
        $this->assertTrue(app(DepositService::class)->canReopen($this->member, $invoice));
        $this->travelTo($invoice->expired_at);
        $this->artisan('tripay:reconcile')->assertSuccessful();
        $this->assertSame('expired', $invoice->refresh()->status);
        $this->assertFalse($invoice->needs_review);
        $this->assertSame(15, $invoice->check_count);
        $this->assertDatabaseCount('balance_mutations', 0);
    }
}
