<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Models\ApiCredential;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionProcessor;
use App\Services\WalletService;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class H2hRevokedKeyAuthTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->user = User::factory()->create();
        $this->keys = app(CredentialService::class)->issue($this->user, 'production', ['127.0.0.1'], 'https://1.1.1.1/receive');
        config(['h2h.callback_secret' => 'test-only']);
    }

    private function api(string $path, ?array $body = null, array $headers = [], ?array $keys = null): TestResponse
    {
        $keys ??= $this->keys;
        $raw = $body === null ? '' : json_encode($body);
        $time = (string) now()->timestamp;
        $server = [
            'HTTP_X_API_KEY' => $keys['key'],
            'HTTP_X_TIMESTAMP' => $time,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $keys['secret']),
            'CONTENT_TYPE' => 'application/json',
            ...$headers,
        ];

        return $this->call($body === null ? 'GET' : 'POST', '/api/v1/'.$path, [], [], [], $server, $raw);
    }

    public function test_active_api_key_accesses_h2h_and_updates_last_used_at(): void
    {
        $credential = ApiCredential::where('user_id', $this->user->id)->where('mode', 'production')->firstOrFail();
        $this->assertNull($credential->last_used_at);

        $firstTime = now()->startOfSecond();
        $this->travelTo($firstTime);
        $this->api('balance')->assertOk()->assertJsonPath('data.balance', 0);
        $this->assertSame($firstTime->toIso8601String(), $credential->fresh()->last_used_at->toIso8601String());

        $secondTime = $firstTime->copy()->addMinutes(3);
        $this->travelTo($secondTime);
        $this->api('balance')->assertOk()->assertJsonPath('data.balance', 0);
        $this->assertSame($secondTime->toIso8601String(), $credential->fresh()->last_used_at->toIso8601String());
    }

    public function test_revoked_api_key_is_rejected_immediately_without_updating_last_used_at_or_leaking_details(): void
    {
        $credential = ApiCredential::where('user_id', $this->user->id)->where('mode', 'production')->firstOrFail();
        $lastUsed = now()->startOfSecond();
        $this->travelTo($lastUsed);
        $this->api('balance')->assertOk();
        $this->assertSame($lastUsed->toIso8601String(), $credential->fresh()->last_used_at->toIso8601String());

        $rawBefore = DB::table('api_credentials')->where('id', $credential->id)->first();

        $this->travelTo($lastUsed->copy()->addMinutes(5));
        app(CredentialService::class)->revoke($this->user, 'production', 'Rotasi rahasia', '127.0.0.1');

        $response = $this->api('balance')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', '13')
            ->assertJsonPath('message', 'Akses API ditolak.');

        $content = $response->getContent();
        $this->assertStringNotContainsString($this->keys['key'], $content);
        $this->assertStringNotContainsString($this->keys['secret'], $content);
        $this->assertStringNotContainsString($credential->api_key_hash, $content);
        $this->assertStringNotContainsString('Rotasi rahasia', $content);

        $rawAfter = DB::table('api_credentials')->where('id', $credential->id)->first();
        $this->assertNotNull($rawAfter);
        $this->assertSame($rawBefore->api_key_hash, $rawAfter->api_key_hash);
        $this->assertSame($rawBefore->secret, $rawAfter->secret);
        $this->assertSame($rawBefore->last_used_at, $rawAfter->last_used_at);
        $this->assertNotNull($rawAfter->revoked_at);

        $log = DB::table('api_logs')->latest('id')->first();
        $this->assertSame(401, $log->status_code);
        $this->assertNull($log->user_id);
        $this->assertSame('13', json_decode($log->response, true)['code']);
    }

    public function test_revoked_api_key_cannot_create_transactions(): void
    {
        app(WalletService::class)->creditDeposit($this->user->id, 1, 20000);
        app(CredentialService::class)->revoke($this->user, 'production', 'Dicabut');

        $this->api('transactions', [
            'ref_id' => 'REV-TRX-1',
            'sku' => 'ML86',
            'destination' => '0012345',
            'zone' => '1001',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', '13');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_revoking_sandbox_does_not_affect_active_production_key(): void
    {
        $sandboxKeys = app(CredentialService::class)->issue($this->user, 'sandbox', [], null);
        app(CredentialService::class)->revoke($this->user, 'sandbox');

        $this->api('balance', null, [], $sandboxKeys)
            ->assertUnauthorized()
            ->assertJsonPath('code', '13');

        $this->api('balance')->assertOk()->assertJsonPath('data.balance', 0);
    }

    public function test_unknown_credential_mode_is_never_treated_as_production_or_sandbox(): void
    {
        ApiCredential::where('user_id', $this->user->id)->update(['mode' => 'unknown']);
        $this->api('balance')->assertUnauthorized()->assertJsonPath('code', '13')->assertJsonMissingPath('data');
        $this->assertNull(ApiCredential::where('user_id', $this->user->id)->sole()->last_used_at);
    }

    public function test_rotation_during_authentication_never_marks_replacement_used_or_returns_balance(): void
    {
        $replacement = null;
        DB::listen(function ($query) use (&$replacement) {
            if ($replacement === null && str_contains(str_replace(['"', chr(96)], '', $query->sql), 'from api_credentials ')) {
                $replacement = [];
                $replacement = app(CredentialService::class)->issue($this->user, 'production', ['127.0.0.1'], null);
            }
        });
        $this->api('balance')->assertUnauthorized()->assertJsonPath('code', '13')->assertJsonMissingPath('data');
        $this->assertNull(ApiCredential::where('user_id', $this->user->id)->sole()->last_used_at);
        $this->freezeSecond();
        $this->api('balance', null, [], $replacement)->assertOk();
        $this->api('balance', null, [], $replacement)->assertOk();
    }

    public function test_h2h_accepts_clock_boundaries_and_enforces_independent_key_and_ip_limits(): void
    {
        $this->freezeSecond();
        foreach ([-300, 300] as $seconds) {
            $time = (string) (now()->timestamp + $seconds);
            $this->api('balance', null, [
                'HTTP_X_TIMESTAMP' => $time, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.', $this->keys['secret']),
            ])->assertOk();
        }
        $key = 'h2h:key:'.hash('sha256', $this->keys['key']);
        $ip = 'h2h:ip:127.0.0.1';
        $this->assertSame(2, RateLimiter::attempts($key));
        $this->assertSame(2, RateLimiter::attempts($ip));
        RateLimiter::increment($key, 60, 117);
        $this->api('balance')->assertOk();
        $this->api('balance')->assertStatus(429)->assertJsonPath('code', '29');
        $sandbox = app(CredentialService::class)->issue($this->user, 'sandbox', [], null);
        RateLimiter::increment($ip, 60, 295);
        $this->api('balance', null, [], $sandbox)->assertOk()->assertJsonPath('data.mode', 'sandbox');
        $this->api('balance', null, [], $sandbox)->assertStatus(429)->assertJsonPath('code', '29');
        $this->travel(61)->seconds();
        $this->api('balance')->assertOk()->assertJsonPath('data.mode', 'production');
    }

    public function test_rotation_after_authentication_blocks_reservation_and_allows_retry_with_the_new_key(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->user->id, 1, 20000);
        $input = ['ref_id' => 'KEY-CHANGE', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001'];
        $replacement = null;
        DB::listen(function ($query) use (&$replacement) {
            if ($replacement === null && str_contains(str_replace(['"', chr(96)], '', $query->sql), 'from products ')) {
                $replacement = app(CredentialService::class)->issue($this->user, 'production', ['127.0.0.1'], null);
            }
        });
        $this->api('transactions', $input)->assertUnauthorized()->assertJsonPath('code', '13');
        $this->assertNotNull($replacement);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(20000, $wallet->amount($this->user->id));
        Queue::assertNothingPushed();
        $this->api('transactions', $input, [], $replacement)->assertOk();
        $this->api('transactions', $input, [], $replacement)->assertOk();
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('balance_mutations', 2);
        $this->assertSame(500, $wallet->amount($this->user->id));
    }

    public function test_existing_auth_validations_remain_unchanged(): void
    {
        $this->api('balance', null, ['HTTP_X_TIMESTAMP' => (string) (now()->timestamp - 301)])
            ->assertUnauthorized()
            ->assertJsonPath('code', '11');

        $this->api('balance', null, ['HTTP_X_SIGNATURE' => 'invalid-signature'])
            ->assertUnauthorized()
            ->assertJsonPath('code', '10');

        $this->api('balance', null, ['REMOTE_ADDR' => '198.51.100.99'])
            ->assertForbidden()
            ->assertJsonPath('code', '12');

        $this->api('balance', null, ['HTTP_X_API_KEY' => 'sks_prod_'.str_repeat('0', 48)])
            ->assertUnauthorized()
            ->assertJsonPath('code', '13');

        $this->user->forceFill(['status' => 'frozen'])->save();
        $this->api('balance')
            ->assertUnauthorized()
            ->assertJsonPath('code', '13');
    }

    public function test_pending_transaction_still_delivers_webhook_after_api_key_revoked(): void
    {
        app(WalletService::class)->creditDeposit($this->user->id, 1, 20000);
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->firstOrFail()->update(['buyer_sku_code' => 'TEST-PENDING']);
        Http::fake(['*' => Http::response(null, 204)]);

        $this->api('transactions', [
            'ref_id' => 'OPT-A-001',
            'sku' => 'ML86',
            'destination' => '0012345',
            'zone' => '1001',
        ])->assertOk();

        $order = Transaction::where('ref_id', 'OPT-A-001')->firstOrFail();
        $processor = app(TransactionProcessor::class);
        $processor->process($order->id);
        $attempt = $order->attempts()->firstOrFail();
        $this->assertSame('pending', $order->fresh()->status);

        // Cabut kunci setelah transaksi pending diterima.
        app(CredentialService::class)->revoke($this->user, 'production', 'Kunci dihentikan sementara');

        // Request H2H baru wajib ditolak seketika.
        $this->api('balance')->assertUnauthorized()->assertJsonPath('code', '13');
        $this->api('transactions/OPT-A-001')->assertUnauthorized()->assertJsonPath('code', '13');

        // Callback pemasok menyelesaikan transaksi pending; webhook tetap terkirim.
        $callbackBody = json_encode(['data' => [...$attempt->request, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-OPTA-1']]);
        $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $callbackBody, 'test-only'),
        ], $callbackBody)->assertOk();

        $this->assertSame('success', $order->fresh()->status);
        Queue::assertPushed(DispatchMemberWebhook::class, 1);

        $deliveryId = Queue::pushed(DispatchMemberWebhook::class)->sole()->deliveryId;
        app(WebhookService::class)->deliver($deliveryId);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($order) {
            $expectedSignature = hash_hmac('sha256', $request->body(), $this->keys['secret']);

            return $request->hasHeader('X-SakuStok-Event', 'transaction.updated')
                && $request->hasHeader('X-SakuStok-Event-Id')
                && $request->hasHeader('X-SakuStok-Signature', $expectedSignature)
                && $request['data']['ref_id'] === $order->ref_id
                && $request['data']['status'] === 'success';
        });
    }
}
