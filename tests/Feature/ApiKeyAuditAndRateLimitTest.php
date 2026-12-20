<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\H2hException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ApiKeyAuditAndRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function apiBalance(array $keys): TestResponse
    {
        $time = (string) now()->timestamp;

        return $this->call('GET', '/api/v1/balance', [], [], [], [
            'HTTP_X_API_KEY' => $keys['key'],
            'HTTP_X_TIMESTAMP' => $time,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.', $keys['secret']),
            'CONTENT_TYPE' => 'application/json',
        ], '');
    }

    public function test_issue_via_http_records_single_audit_log_and_security_event_without_secrets(): void
    {
        $user = User::factory()->create();
        $password = 'password';

        $response = $this->actingAs($user)
            ->post('/integrasi', [
                'password' => $password,
                'mode' => 'production',
                'ip_whitelist' => '127.0.0.1',
                'webhook_url' => 'https://example.com/secret-hook',
            ])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $issued = $response->viewData('issued');
        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'api_credential.issued')->count());
        $this->assertSame(1, DB::table('security_events')->where('event', 'api.key_issued')->count());

        $audit = DB::table('audit_logs')->where('action', 'api_credential.issued')->first();
        $this->assertSame($user->id, $audit->actor_id);
        $this->assertSame('api_credential', $audit->subject_type);
        $this->assertSame($credential->id, $audit->subject_id);
        $this->assertSame('127.0.0.1', $audit->ip);
        $this->assertNull($audit->before);

        $after = json_decode($audit->after, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['mode' => 'production', 'status' => 'active', 'revoked_at' => null], $after);

        $event = DB::table('security_events')->where('event', 'api.key_issued')->first();
        $this->assertSame($user->id, $event->user_id);
        $this->assertSame('127.0.0.1', $event->ip);
        $this->assertSame(200, $event->http_status);

        $signatureSample = hash_hmac('sha256', now()->timestamp.'.', $issued['secret']);
        $combinedDump = json_encode([$audit, $event], JSON_THROW_ON_ERROR);
        foreach ([
            $issued['key'],
            $issued['secret'],
            $credential->api_key_hash,
            $credential->api_key_prefix,
            $password,
            $signatureSample,
            'secret-hook',
            'Authorization',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $combinedDump);
        }
    }

    public function test_failed_issue_and_transaction_rollback_record_no_audit_or_event(): void
    {
        $user = User::factory()->create();

        // Validasi form gagal (password salah).
        $this->actingAs($user)->from('/integrasi')
            ->post('/integrasi', ['password' => 'salah', 'mode' => 'sandbox'])
            ->assertRedirect('/integrasi')
            ->assertSessionHasErrors('password');

        $this->assertDatabaseCount('api_credentials', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('security_events', 0);

        // Webhook URL tidak valid di service.
        try {
            app(CredentialService::class)->issue($user, 'sandbox', [], 'http://insecure.example.com/hook');
            $this->fail('Webhook non-HTTPS harus ditolak.');
        } catch (H2hException) {
        }

        $this->assertDatabaseCount('api_credentials', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('security_events', 0);

        // Rollback atomik jika insert security_events gagal di dalam transaksi.
        $failure = new \PDOException('Simulasi kegagalan security_events');
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use ($failure) {
            if (str_starts_with($sql, 'insert into '.$connection->getQueryGrammar()->wrapTable('security_events').' ')
                && in_array('api.key_issued', $bindings, true)) {
                throw new QueryException($connection->getName(), $sql, $bindings, $failure);
            }
        });

        try {
            app(CredentialService::class)->issue($user, 'sandbox', [], null, '127.0.0.1');
            $this->fail('Kegagalan security_events harus memicu rollback.');
        } catch (QueryException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertDatabaseCount('api_credentials', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('security_events', 0);
    }

    public function test_reissue_after_revoke_activates_new_key_resets_revocation_and_keeps_old_key_invalid(): void
    {
        $user = User::factory()->create();
        $service = app(CredentialService::class);

        $firstKeys = $service->issue($user, 'production', ['127.0.0.1'], null, '127.0.0.1');
        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();
        $originalId = $credential->id;

        $this->apiBalance($firstKeys)->assertOk();
        $this->assertNotNull($credential->fresh()->last_used_at);

        $service->revoke($user, 'production', 'Kunci lama dicabut', '127.0.0.1');
        $revokedAt = $credential->fresh()->revoked_at;
        $this->assertNotNull($revokedAt);
        $this->apiBalance($firstKeys)->assertUnauthorized()->assertJsonPath('code', '13');

        $secondKeys = $service->issue($user, 'production', ['127.0.0.1'], 'https://example.com/new-hook', '127.0.0.1');
        $reissued = $credential->fresh();

        $this->assertSame($originalId, $reissued->id);
        $this->assertDatabaseCount('api_credentials', 1);
        $this->assertNull($reissued->revoked_at);
        $this->assertNull($reissued->revoked_reason);
        $this->assertNull($reissued->last_used_at);
        $this->assertTrue($reissued->isActive());
        $this->assertFalse($reissued->isRevoked());
        $this->assertNotSame($firstKeys['key'], $secondKeys['key']);
        $this->assertNotSame($firstKeys['secret'], $secondKeys['secret']);

        // Kunci lama tetap ditolak, kunci baru langsung aktif dengan secret baru.
        $this->apiBalance($firstKeys)->assertUnauthorized()->assertJsonPath('code', '13');
        $this->apiBalance($secondKeys)->assertOk()->assertJsonPath('data.balance', 0);

        $this->assertSame(2, DB::table('audit_logs')->where('action', 'api_credential.issued')->count());
        $this->assertSame(2, DB::table('security_events')->where('event', 'api.key_issued')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(1, DB::table('security_events')->where('event', 'api.key_revoked')->count());

        $latestAudit = DB::table('audit_logs')->where('action', 'api_credential.issued')->latest('id')->first();
        $before = json_decode($latestAudit->before, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('revoked', $before['status']);
        $this->assertSame($revokedAt->toIso8601String(), $before['revoked_at']);
    }

    public function test_frozen_user_cannot_reissue_and_unverified_user_cannot_issue(): void
    {
        $frozen = User::factory()->create(['status' => 'active']);
        $service = app(CredentialService::class);
        $service->issue($frozen, 'production', ['127.0.0.1'], null);
        $service->revoke($frozen, 'production', 'Dicabut');
        $frozen->forceFill(['status' => 'frozen'])->save();

        $this->actingAs($frozen)->from('/integrasi')
            ->post('/integrasi', ['password' => 'password', 'mode' => 'production', 'ip_whitelist' => '127.0.0.1'])
            ->assertRedirect('/integrasi')
            ->assertSessionHasErrors('h2h');

        $this->assertTrue(ApiCredential::where('user_id', $frozen->id)->firstOrFail()->isRevoked());
        $this->assertSame(1, DB::table('security_events')->where('event', 'api.key_issued')->count());

        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)
            ->post('/integrasi', ['password' => 'password', 'mode' => 'sandbox'])
            ->assertRedirect(route('verification.notice'));

        try {
            $service->issue($unverified, 'sandbox', [], null);
            $this->fail('User belum verifikasi email harus ditolak.');
        } catch (H2hException) {
        }

        $this->assertSame(0, DB::table('audit_logs')->where('actor_id', $unverified->id)->count());
        $this->assertSame(0, DB::table('security_events')->where('user_id', $unverified->id)->count());
    }

    public function test_repeated_revoke_never_creates_duplicate_audit_or_event_and_contains_no_secrets(): void
    {
        $user = User::factory()->create();
        $service = app(CredentialService::class);
        $issued = $service->issue($user, 'sandbox', [], null, '127.0.0.1');
        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();

        $service->revoke($user, 'sandbox', 'Audit check', '127.0.0.1');
        $service->revoke($user, 'sandbox', 'Duplikat', '127.0.0.1');

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(1, DB::table('security_events')->where('event', 'api.key_revoked')->count());

        $allAudits = json_encode(DB::table('audit_logs')->get(), JSON_THROW_ON_ERROR);
        $allEvents = json_encode(DB::table('security_events')->get(), JSON_THROW_ON_ERROR);
        foreach ([$issued['key'], $issued['secret'], $credential->api_key_hash, $credential->api_key_prefix, 'password'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $allAudits);
            $this->assertStringNotContainsString($forbidden, $allEvents);
        }
    }

    public function test_credentials_store_rate_limiter_is_isolated_from_deposit_testimonial_and_revoke(): void
    {
        /** @var Router $router */
        $router = app('router');
        $storeRoute = $router->getRoutes()->getByName('credentials.store');
        $revokeRoute = $router->getRoutes()->getByName('credentials.destroy');

        $this->assertNotNull($storeRoute);
        $this->assertNotNull($revokeRoute);
        $this->assertContains('throttle:5,1,credentials-store', $storeRoute->gatherMiddleware());
        $this->assertContains('throttle:5,1,credentials-revoke', $revokeRoute->gatherMiddleware());

        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], null);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)
                ->post('/integrasi', ['password' => 'salah', 'mode' => 'sandbox'])
                ->assertStatus(302);
        }

        $this->actingAs($user)
            ->post('/integrasi', ['password' => 'salah', 'mode' => 'sandbox'])
            ->assertTooManyRequests();

        $this->assertNotSame(429, $this->actingAs($user)->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->getStatusCode());
        $this->assertNotSame(429, $this->actingAs($user)->post('/testimoni', ['display_name' => 'Uji', 'quote' => 'Ulasan cukup panjang untuk validasi.', 'consent' => '1'])->getStatusCode());
        $this->assertNotSame(429, $this->actingAs($user)->delete('/integrasi/sandbox', ['password' => 'password'])->getStatusCode());
    }
}
