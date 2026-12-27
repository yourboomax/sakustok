<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\H2hException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiKeyRevocationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_revoke_own_sandbox_api_key_and_audit_contains_no_secrets(): void
    {
        $user = User::factory()->create();
        $issued = app(CredentialService::class)->issue($user, 'sandbox', [], 'https://example.com/hook');
        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();

        $response = $this->actingAs($user)
            ->delete('/integrasi/sandbox', ['password' => 'password', 'reason' => '  Pengujian selesai  ']);

        $response->assertRedirect(route('credentials.index'))
            ->assertSessionHas('status', 'API key Development telah dicabut.')
            ->assertHeader('Cache-Control', 'no-store, private');

        $reloaded = $credential->fresh();
        $this->assertTrue($reloaded->isRevoked());
        $this->assertSame('Pengujian selesai', $reloaded->revoked_reason);

        $audit = DB::table('audit_logs')->where('action', 'api_credential.revoked')->first();
        $this->assertNotNull($audit);
        $this->assertSame($user->id, $audit->actor_id);
        $this->assertSame('api_credential', $audit->subject_type);
        $this->assertSame($credential->id, $audit->subject_id);
        $this->assertStringNotContainsString($issued['key'], $audit->before.$audit->after);
        $this->assertStringNotContainsString($issued['secret'], $audit->before.$audit->after);
        $this->assertStringNotContainsString($credential->api_key_hash, $audit->before.$audit->after);
        $this->assertStringNotContainsString($credential->api_key_prefix, $audit->before.$audit->after);
        $this->assertStringNotContainsString('password', $audit->before.$audit->after);

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(1, DB::table('security_events')->where('event', 'api.key_revoked')->count());
        $this->assertDatabaseHas('security_events', [
            'event' => 'api.key_revoked',
            'user_id' => $user->id,
            'http_status' => 200,
        ]);
    }

    public function test_user_can_revoke_own_production_api_key_without_affecting_sandbox(): void
    {
        $user = User::factory()->create();
        $service = app(CredentialService::class);
        $service->issue($user, 'sandbox', [], null);
        $service->issue($user, 'production', ['203.0.113.10'], 'https://example.com/prod-hook');

        $this->actingAs($user)
            ->delete('/integrasi/production', ['password' => 'password'])
            ->assertRedirect(route('credentials.index'))
            ->assertSessionHas('status', 'API key Production telah dicabut.');

        $production = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();
        $sandbox = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();

        $this->assertTrue($production->isRevoked());
        $this->assertNull($production->revoked_reason);
        $this->assertTrue($sandbox->isActive());
    }

    public function test_wrong_password_rejects_revoke_in_mode_error_bag(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'production', ['203.0.113.10'], null);

        $this->actingAs($user)->from('/integrasi')
            ->delete('/integrasi/production', ['password' => 'salah-password'])
            ->assertRedirect('/integrasi')
            ->assertSessionHasErrorsIn('revokeProduction', 'password');

        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();
        $this->assertTrue($credential->isActive());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(0, DB::table('security_events')->where('event', 'api.key_revoked')->count());
    }

    public function test_empty_password_rejects_revoke_in_mode_error_bag(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], null);

        $this->actingAs($user)->from('/integrasi')
            ->delete('/integrasi/sandbox', ['password' => ''])
            ->assertRedirect('/integrasi')
            ->assertSessionHasErrorsIn('revokeSandbox', 'password');

        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();
        $this->assertTrue($credential->isActive());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(0, DB::table('security_events')->where('event', 'api.key_revoked')->count());
    }

    public function test_user_cannot_revoke_another_users_credential_or_spoof_identifiers(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $service = app(CredentialService::class);
        $service->issue($owner, 'production', ['203.0.113.10'], null);
        $service->issue($attacker, 'sandbox', [], null);

        $ownerCredential = ApiCredential::where('user_id', $owner->id)->where('mode', 'production')->firstOrFail();
        $attackerSandbox = ApiCredential::where('user_id', $attacker->id)->where('mode', 'sandbox')->firstOrFail();

        $this->actingAs($attacker)
            ->delete('/integrasi/production', [
                'password' => 'password',
                'user_id' => $owner->id,
                'credential_id' => $ownerCredential->id,
                'mode' => 'sandbox',
            ])
            ->assertNotFound();

        $this->assertTrue($ownerCredential->fresh()->isActive());
        $this->assertTrue($attackerSandbox->fresh()->isActive());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(0, DB::table('security_events')->where('event', 'api.key_revoked')->count());
    }

    public function test_invalid_mode_is_rejected_on_route_and_service(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->delete('/integrasi/invalid', ['password' => 'password'])
            ->assertNotFound();

        $this->expectException(H2hException::class);
        app(CredentialService::class)->revoke($user, 'invalid');
    }

    public function test_missing_credential_returns_404(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->delete('/integrasi/production', ['password' => 'password'])
            ->assertNotFound();

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('security_events', 0);
    }

    public function test_repeated_revoke_is_idempotent_and_preserves_history(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], null);

        $this->actingAs($user)
            ->delete('/integrasi/sandbox', ['password' => 'password', 'reason' => 'Alasan pertama'])
            ->assertRedirect(route('credentials.index'))
            ->assertSessionHas('status', 'API key Development telah dicabut.');

        $firstRevoke = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();
        $firstTimestamp = $firstRevoke->revoked_at->toIso8601String();

        $this->travel(5)->minutes();

        $this->actingAs($user)
            ->delete('/integrasi/sandbox', ['password' => 'password', 'reason' => 'Alasan kedua'])
            ->assertRedirect(route('credentials.index'))
            ->assertSessionHas('status', 'API key Development sudah dicabut sebelumnya.');

        $secondRevoke = $firstRevoke->fresh();
        $this->assertSame($firstTimestamp, $secondRevoke->revoked_at->toIso8601String());
        $this->assertSame('Alasan pertama', $secondRevoke->revoked_reason);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'api_credential.revoked')->count());
        $this->assertSame(1, DB::table('security_events')->where('event', 'api.key_revoked')->count());
    }

    public function test_frozen_account_can_revoke_own_key_with_correct_password_only(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        app(CredentialService::class)->issue($user, 'production', ['203.0.113.10'], null);
        $user->forceFill(['status' => 'frozen'])->save();

        $this->actingAs($user)->from('/integrasi')
            ->delete('/integrasi/production', ['password' => 'salah'])
            ->assertRedirect('/integrasi')
            ->assertSessionHasErrorsIn('revokeProduction', 'password');

        $credential = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();
        $this->assertTrue($credential->isActive());

        $this->actingAs($user)
            ->delete('/integrasi/production', ['password' => 'password', 'reason' => 'Kunci diduga bocor'])
            ->assertRedirect(route('credentials.index'))
            ->assertSessionHas('status', 'API key Production telah dicabut.');

        $this->assertTrue($credential->fresh()->isRevoked());
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $user->id, 'action' => 'api_credential.revoked']);
        $this->assertDatabaseHas('security_events', ['event' => 'api.key_revoked', 'user_id' => $user->id]);
    }

    public function test_frozen_account_still_cannot_issue_api_key(): void
    {
        $user = User::factory()->create(['status' => 'frozen']);

        $this->actingAs($user)->from('/integrasi')
            ->post('/integrasi', ['password' => 'password', 'mode' => 'sandbox'])
            ->assertRedirect('/integrasi')
            ->assertSessionHasErrors('h2h');

        $this->assertDatabaseCount('api_credentials', 0);
    }

    public function test_unverified_user_cannot_revoke_api_key(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->delete('/integrasi/production', ['password' => 'password'])
            ->assertRedirect(route('verification.notice'));

        $this->expectException(H2hException::class);
        app(CredentialService::class)->revoke($user, 'production');
    }

    public function test_revoke_preserves_credential_row_secrets_metadata_and_last_used_at(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'production', ['203.0.113.10', '198.51.100.20'], 'https://example.com/cb');
        $lastUsed = now()->subHour()->startOfSecond();

        DB::table('api_credentials')->where('user_id', $user->id)->update(['last_used_at' => $lastUsed]);
        $before = DB::table('api_credentials')->where('user_id', $user->id)->first();

        $this->actingAs($user)
            ->delete('/integrasi/production', ['password' => 'password'])
            ->assertRedirect(route('credentials.index'));

        $after = DB::table('api_credentials')->where('id', $before->id)->first();
        $this->assertNotNull($after);
        $this->assertSame($before->api_key_hash, $after->api_key_hash);
        $this->assertSame($before->api_key_prefix, $after->api_key_prefix);
        $this->assertSame($before->secret, $after->secret);
        $this->assertSame($before->ip_whitelist, $after->ip_whitelist);
        $this->assertSame($before->webhook_url, $after->webhook_url);
        $this->assertSame($before->last_used_at, $after->last_used_at);
        $this->assertNotNull($after->revoked_at);
    }

    public function test_auth_and_csrf_middleware_are_enforced_on_revoke_route(): void
    {
        $this->delete('/integrasi/production', ['password' => 'password'])
            ->assertRedirect('/login');

        /** @var Router $router */
        $router = app('router');
        $route = $router->getRoutes()->getByName('credentials.destroy');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('web', $middleware);
        $this->assertContains('auth', $middleware);
        $this->assertContains('verified', $middleware);
        $this->assertContains('throttle:5,1,credentials-revoke', $middleware);
        $this->assertContains(ValidateCsrfToken::class, $router->getMiddlewareGroups()['web']);
    }

    public function test_revoke_rate_limiter_is_isolated_from_deposit_endpoint(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'production', ['203.0.113.10'], null);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)
                ->delete('/integrasi/production', ['password' => 'salah'])
                ->assertStatus(302);
        }

        $this->actingAs($user)
            ->delete('/integrasi/production', ['password' => 'salah'])
            ->assertTooManyRequests();

        $depositResponse = $this->actingAs($user)
            ->post('/deposit', ['method' => 'QRIS', 'amount' => 50000]);

        $this->assertNotSame(429, $depositResponse->getStatusCode());
    }
}
