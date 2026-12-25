<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CredentialService;
use App\Services\H2hException;
use App\Services\TwoFactorGate;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminCredentialTest extends TestCase
{
    use RefreshDatabase;

    private function balance(array $keys): TestResponse
    {
        $stamp = (string) now()->timestamp;

        return $this->get('/api/v1/balance', [
            'X-API-Key' => $keys['key'], 'X-Timestamp' => $stamp,
            'X-Signature' => hash_hmac('sha256', $stamp.'.', $keys['secret']),
        ]);
    }

    private function legacy(): array
    {
        $user = User::factory()->create();
        foreach (['production', 'sandbox'] as $mode) {
            $keys[] = app(CredentialService::class)->issue($user, $mode, ['127.0.0.1'], null);
        }
        User::whereKey($user->id)->update(['role' => 'admin', 'two_factor_confirmed_at' => now()]);
        $user->fresh()->forceFill(['two_factor_secret' => UserFactory::OTP_SECRET])->save();

        return [$user, $keys];
    }

    public function test_stale_member_object_cannot_issue_keys_after_promotion(): void
    {
        [$user, $keys] = $this->legacy();
        foreach ($keys as $key) {
            $this->balance($key)->assertUnauthorized()->assertJsonPath('code', '13');
        }
        foreach (['production', 'sandbox'] as $mode) {
            try {
                app(CredentialService::class)->issue($user, $mode, [], null);
                $this->fail('Admin tidak boleh menerbitkan kunci.');
            } catch (H2hException $e) {
                $this->assertSame('13', $e->reason);
            }
        }
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'api_credential.issued')->count());
    }

    public function test_reset_revokes_both_modes_atomically_and_preserves_other_members(): void
    {
        [$target, $keys] = $this->legacy();
        $member = User::factory()->create();
        $other = app(CredentialService::class)->issue($member, 'sandbox', [], null);
        $actor = User::factory()->create(['role' => 'admin']);
        $otp = $this->otp($actor);
        $reset = fn () => app(TwoFactorGate::class)->resetAdmin($target, $actor, 'Ponsel hilang', $otp);
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_contains($sql, 'security_events') && str_contains($sql, 'insert')) {
                $fail = false;
                throw new \RuntimeException('audit gagal');
            }
        });
        try {
            $reset();
            $this->fail('Rollback wajib');
        } catch (\RuntimeException $error) {
            $this->assertSame('audit gagal', $error->getMessage());
        }
        $this->assertTrue($target->refresh()->hasTwoFactor());
        $this->assertSame(2, $target->apiCredentials()->whereNull('revoked_at')->count());
        $reset();
        $this->assertFalse($target->refresh()->hasTwoFactor());
        $this->assertSame(2, $target->apiCredentials()->whereNotNull('revoked_at')->where('revoked_reason', 'admin_2fa_reset')->count());
        $audit = DB::table('audit_logs')->where('action', 'account.admin_credentials_revoked')->sole();
        $this->assertSame([$actor->id, $target->id, 2], [$audit->actor_id, $audit->subject_id, json_decode($audit->after, true)['revoked']]);
        $target->forceFill(['role' => 'member'])->save();
        foreach ($keys as $key) {
            $this->balance($key)->assertUnauthorized();
        }
        $this->balance($other)->assertOk();
    }

    public function test_disabling_two_factor_revokes_legacy_keys(): void
    {
        [$target] = $this->legacy();
        $this->actingAs($target->refresh())->delete(route('two-factor.destroy'), [
            'password' => 'password', 'code' => $this->otp($target),
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $target->apiCredentials()->whereNotNull('revoked_at')->where('revoked_reason', 'admin_2fa_disabled')->count());
    }

    public function test_member_access_survives_until_revocation(): void
    {
        $this->seed();
        $member = User::factory()->create();
        foreach (['production', 'sandbox'] as $mode) {
            $keys = app(CredentialService::class)->issue($member, $mode, ['127.0.0.1'], null);
            $this->balance($keys)->assertOk();
            app(CredentialService::class)->revoke($member, $mode);
            $this->balance($keys)->assertUnauthorized();
        }
    }
}
