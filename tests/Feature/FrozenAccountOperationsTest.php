<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Jobs\ProcessTransaction;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\CompanyService;
use App\Services\CredentialService;
use App\Services\Deposits\DepositService;
use App\Services\H2hException;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FrozenAccountOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    private const ORDER = ['ref_id' => 'ACCOUNT-1', 'sku' => 'FF70', 'destination' => '00123456'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
        $this->seed();
        $this->member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->admin = User::factory()->create(['role' => 'admin']);
        app(WalletService::class)->creditDeposit($this->member->id, 1000, 50000);
    }

    private function changeStatus(string $action): void
    {
        app(AdminOperations::class)->member($this->admin, $this->member, [
            'action' => $action, 'reason' => 'Peninjauan internal untuk pengujian',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id, 'subject_id' => $this->member->id, 'action' => 'member.'.$action,
        ]);
    }

    private function assertFunds(int $amount): void
    {
        $this->assertSame($amount, app(WalletService::class)->amount($this->member->id));
        $this->assertSame($amount, (int) BalanceMutation::where('user_id', $this->member->id)->sum('amount'));
        Http::assertNothingSent();
    }

    public function test_previously_debited_order_can_finish_after_freeze_without_another_charge(): void
    {
        app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], 'https://example.invalid/mock-webhook');
        $order = app(TransactionService::class)->create($this->member, self::ORDER);
        $this->changeStatus('freeze');
        $this->assertSame('pending', $order->status);
        $this->assertFunds(40500);
        $processor = app(TransactionProcessor::class);
        $processor->process($order->id);
        $processor->process($order->id);
        $this->assertTrue($this->member->fresh()->isFrozen());
        $this->assertSame('success', $order->refresh()->status);
        $this->assertDatabaseCount('transaction_attempts', 1);
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
        $this->assertDatabaseMissing('balance_mutations', ['type' => 'refund']);
        $this->assertDatabaseCount('webhook_deliveries', 1);
        Queue::assertPushed(DispatchMemberWebhook::class, 1);
        $this->assertFunds(40500);
    }

    public function test_uncertain_order_stays_pending_and_signed_failure_refunds_once_even_when_frozen(): void
    {
        config(['h2h.callback_secret' => 'freeze-test-only']);
        Product::where('sku', 'FF70')->sole()->sellers()->firstOrFail()->update(['buyer_sku_code' => 'TEST-TIMEOUT']);
        $order = app(TransactionService::class)->create($this->member, self::ORDER);
        app(TransactionProcessor::class)->process($order->id);
        $attempt = $order->attempts()->sole();
        $this->changeStatus('freeze');
        $send = function (string $rc, bool $valid = true) use ($attempt) {
            $body = json_encode(['data' => [...$attempt->request, 'status' => 'Gagal', 'rc' => $rc]]);

            return $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE' => $valid ? 'sha1='.hash_hmac('sha1', $body, 'freeze-test-only') : 'invalid',
            ], $body);
        };
        $send('54', false)->assertForbidden();
        $send('70')->assertOk();
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertFunds(40500);
        $send('54')->assertOk();
        $send('54')->assertOk();
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertTrue($this->member->fresh()->isFrozen());
        $this->assertDatabaseCount('transaction_attempts', 1);
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
        $this->assertSame(1, BalanceMutation::where('type', 'refund')->count());
        $this->assertDatabaseHas('balance_mutations', ['type' => 'refund', 'amount' => 9500,
            'user_id' => $this->member->id, 'reference_type' => 'transaction', 'reference_id' => $order->id]);
        $this->assertFunds(50000);
    }

    public function test_frozen_payment_remains_under_review_after_unfreezing_and_redelivery(): void
    {
        config(['h2h.tripay.private_key' => 'freeze-test-only']);
        $bill = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'INV-HOLD', 'gateway_ref' => 'GW-HOLD']);
        $body = json_encode([
            'merchant_ref' => $bill->merchant_ref, 'reference' => $bill->gateway_ref, 'payment_method_code' => $bill->method,
            'total_amount' => $bill->amount, 'fee_merchant' => 0, 'total_fee' => 0, 'fee_customer' => 0,
            'amount_received' => $bill->amount, 'is_closed_payment' => 1, 'paid_at' => now()->timestamp, 'status' => 'PAID',
        ]);
        $send = fn () => $this->call('POST', '/api/callbacks/tripay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CALLBACK_EVENT' => 'payment_status',
            'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $body, 'freeze-test-only'),
        ], $body);
        $this->changeStatus('freeze');
        $send()->assertOk();
        $this->assertTrue($bill->refresh()->needs_review);
        $this->changeStatus('unfreeze');
        $send()->assertOk();
        $this->assertFalse($this->member->fresh()->isFrozen());
        $this->assertDatabaseHas('deposits', ['id' => $bill->id, 'status' => 'unpaid', 'needs_review' => true, 'paid_at' => null]);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertFunds(50000);
    }

    public function test_password_reset_does_not_reactivate_member_or_restore_key_access(): void
    {
        $keys = app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], null);
        $this->changeStatus('freeze');
        $this->post('/forgot-password', ['email' => $this->member->email])->assertSessionHas('status');
        $reset = Notification::sent($this->member, ResetPassword::class)->sole();
        $this->post('/reset-password', [
            'token' => $reset->token, 'email' => $this->member->email,
            'password' => 'changed-test-password', 'password_confirmation' => 'changed-test-password',
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();
        $this->assertGuest();
        $this->assertTrue($this->member->refresh()->isFrozen());
        $this->assertTrue(Hash::check('changed-test-password', $this->member->password));
        $stamp = (string) now()->timestamp;
        $this->getJson('/api/v1/balance', [
            'X-API-Key' => $keys['key'], 'X-Timestamp' => $stamp,
            'X-Signature' => hash_hmac('sha256', $stamp.'.', $keys['secret']),
        ])->assertUnauthorized()->assertJsonPath('code', '13');
        $this->assertFunds(50000);
    }

    public function test_existing_api_keys_in_both_modes_are_denied_without_activity_then_work_again_after_admin_restores_access(): void
    {
        $keys = [];
        foreach (['production', 'sandbox'] as $mode) {
            $keys[$mode] = app(CredentialService::class)->issue($this->member, $mode, ['127.0.0.1'], null);
        }
        $request = function (string $mode, string $path, ?array $input = null) use ($keys) {
            $stamp = (string) now()->timestamp;
            $body = $input ? json_encode($input) : '';

            return $this->call($input ? 'POST' : 'GET', '/api/v1/'.$path, [], [], [], [
                'HTTP_X_API_KEY' => $keys[$mode]['key'], 'HTTP_X_TIMESTAMP' => $stamp,
                'HTTP_X_SIGNATURE' => hash_hmac('sha256', $stamp.'.'.$body, $keys[$mode]['secret']),
                'CONTENT_TYPE' => 'application/json',
            ], $body);
        };
        $this->changeStatus('freeze');
        foreach (array_keys($keys) as $mode) {
            $order = [...self::ORDER, 'sku' => $mode === 'sandbox' ? 'TEST-SUCCESS' : 'FF70'];
            foreach (['balance' => null, 'products' => null, 'check-id' => $order, 'transactions' => $order, 'transactions/ACCOUNT-1' => null] as $path => $input) {
                $request($mode, $path, $input)->assertUnauthorized()->assertJsonPath('code', '13');
            }
        }
        $this->assertSame(2, DB::table('api_credentials')->whereNull('last_used_at')->count());
        $this->assertDatabaseCount('transactions', 0);
        $this->assertFunds(50000);
        $this->changeStatus('unfreeze');
        foreach (array_keys($keys) as $mode) {
            $request($mode, 'balance')->assertOk()->assertJsonPath('code', '00');
        }
        Queue::assertNotPushed(ProcessTransaction::class);
        $this->assertFunds(50000);
    }

    public static function staleRequests(): array
    {
        return [
            'pembelian' => ['order'],
            'pembelian sandbox' => ['sandbox'],
            'deposit dengan kuota' => ['deposit', 3],
            'deposit tanpa kuota' => ['deposit', 0],
            'penerbitan kunci' => ['issue'],
            'testimoni' => ['testimonial'],
        ];
    }

    #[DataProvider('staleRequests')]
    public function test_a_request_loaded_before_freeze_cannot_commit_new_operations(string $operation, int $quota = 3): void
    {
        $this->activateDeposits();
        config(['h2h.tripay.max_active_invoices' => $quota]);
        // Model ini dibaca ketika permintaan dimulai. Admin berkomit di antara autentikasi dan penulisan.
        $snapshot = $this->member->fresh();
        $this->changeStatus('freeze');
        $this->assertFalse($snapshot->isFrozen());
        $this->assertTrue($this->member->fresh()->isFrozen());

        try {
            match ($operation) {
                'order' => app(TransactionService::class)->create($snapshot, self::ORDER),
                'sandbox' => app(TransactionService::class)->create($snapshot, [...self::ORDER, 'sku' => 'TEST-SUCCESS'], 'sandbox'),
                'deposit' => app(DepositService::class)->create($snapshot, ['method' => 'QRIS', 'amount' => 50000]),
                'issue' => app(CredentialService::class)->issue($snapshot, 'sandbox', [], null),
                'testimonial' => app(CompanyService::class)->testimonial($snapshot, ['display_name' => 'Ayu', 'quote' => 'Contoh ulasan member']),
            };
            $this->fail('Operasi masih diterima setelah pembekuan.');
        } catch (H2hException $error) {
            $this->assertSame('13', $error->reason);
            $this->assertSame(403, $error->http);
        }
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('api_credentials', 0);
        $this->assertDatabaseCount('testimonials', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'api_credential.issued']);
        $this->assertDatabaseMissing('security_events', ['event' => 'api.key_issued']);
        $this->assertDatabaseCount('balance_mutations', 1);
        Queue::assertNotPushed(ProcessTransaction::class);
        $this->assertFunds(50000);
    }

    public function test_existing_session_keeps_unexpired_invoice_history_but_cannot_open_payment_after_freeze(): void
    {
        $this->activateDeposits();
        $bill = $this->makeDeposit([
            'user_id' => $this->member->id, 'merchant_ref' => 'INV-VISIBLE', 'gateway_ref' => 'GW-VISIBLE',
            'checkout_url' => 'https://tripay.co.id/checkout/VISIBLE', 'expired_at' => now()->addMinutes(15),
        ]);
        $continue = route('deposits.continue', $bill);
        $history = route('deposits.history');
        $login = $this->post('/login', ['email' => $this->member->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $cookie = config('session.cookie');
        $this->withCookie($cookie, $login->getCookie($cookie)->getValue());
        foreach (['/dashboard', $history] as $page) {
            $this->get($page)->assertOk()->assertSee('INV-VISIBLE')->assertSee($continue);
        }
        $this->changeStatus('freeze');
        Auth::forgetGuards();
        foreach (['/dashboard', $history] as $page) {
            $this->get($page)->assertOk()->assertSee('INV-VISIBLE')->assertSee('mode baca-saja')
                ->assertDontSee($continue)->assertDontSee($bill->checkout_url);
        }
        $this->from($history)->get($continue)->assertRedirect($history)->assertSessionHasErrors('h2h');
        $this->assertTrue($bill->refresh()->expired_at->isFuture());
        $this->assertSame('unpaid', $bill->status);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertFunds(50000);
        $this->changeStatus('unfreeze');
        Auth::forgetGuards();
        $this->get($history)->assertOk()->assertSee($continue);
        $this->get($continue)->assertRedirect($bill->checkout_url);
        $this->assertFunds(50000);
    }

    public function test_checkout_from_an_old_request_is_denied_until_admin_reactivates_the_account(): void
    {
        $service = app(DepositService::class);
        $bill = $this->makeDeposit([
            'user_id' => $this->member->id, 'merchant_ref' => 'INV-REOPEN', 'gateway_ref' => 'GW-REOPEN',
            'checkout_url' => 'https://tripay.co.id/checkout/REOPEN',
        ]);
        $snapshot = $this->member->fresh();
        $this->assertSame($bill->checkout_url, $service->checkoutUrl($snapshot, $bill));
        $this->changeStatus('freeze');
        try {
            $service->checkoutUrl($snapshot, $bill);
            $this->fail('Tautan pembayaran masih diberikan setelah pembekuan.');
        } catch (H2hException $error) {
            $this->assertSame('13', $error->reason);
            $this->assertSame(403, $error->http);
        }
        $this->changeStatus('unfreeze');
        $this->assertSame($bill->checkout_url, $service->checkoutUrl($this->member->fresh(), $bill));
        // Tagihan bisa masuk tinjauan setelah dimuat oleh route.
        $bill->fresh()->update(['needs_review' => true]);
        try {
            $service->checkoutUrl($this->member->fresh(), $bill);
            $this->fail('Tagihan yang perlu ditinjau masih dapat dibuka.');
        } catch (H2hException $error) {
            $this->assertSame('23', $error->reason);
            $this->assertSame(409, $error->http);
        }
        $this->assertSame('unpaid', $bill->refresh()->status);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertFunds(50000);
    }
}
