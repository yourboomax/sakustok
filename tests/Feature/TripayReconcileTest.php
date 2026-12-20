<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $user = User::factory()->create();
        $this->row = Deposit::create(['user_id' => $user->id, 'merchant_ref' => 'DEP1', 'gateway_ref' => 'T1',
            'method' => 'QRIS', 'environment' => 'live', 'status' => 'unpaid', 'amount' => 50000,
            'fee' => 500, 'expired_at' => now()->addHour(), 'created_at' => now()->subMinutes(10)]);
        $this->detail = ['reference' => 'T1', 'merchant_ref' => 'DEP1', 'payment_method' => 'QRIS',
            'amount' => 50500, 'fee_customer' => 500, 'fee_merchant' => 0, 'total_fee' => 500,
            'amount_received' => 50000, 'status' => 'PAID', 'paid_at' => (string) now()->timestamp,
            'expired_time' => now()->addHour()->timestamp, 'customer_email' => $user->email];
    }

    private function sendCallback(string $status = 'PAID'): void
    {
        $body = json_encode(['reference' => 'T1', 'merchant_ref' => 'DEP1', 'payment_method_code' => 'QRIS',
            'total_amount' => 50500, 'fee_customer' => 500, 'amount_received' => 50000,
            'status' => $status, 'paid_at' => $status === 'PAID' ? now()->timestamp : null, 'is_closed_payment' => 1]);
        $this->call('POST', '/api/callbacks/tripay', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $body, 'fake-secret')], $body)->assertOk();
    }

    private function outcome(string $status, bool $review = false): void
    {
        $this->assertSame($status, $this->row->refresh()->status);
        $this->assertSame($review, $this->row->needs_review);
        $this->assertDatabaseCount('balance_mutations', $status === 'paid' ? 1 : 0);
        $this->assertSame($status === 'paid' ? 50000 : 0, app(WalletService::class)->amount($this->row->user_id));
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
