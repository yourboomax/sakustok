<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\AdminEntry;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class FrozenAdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_frozen_admin_is_rejected_before_login_or_challenge_without_exposing_the_status(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'frozen']);
        $credentials = ['email' => $admin->email, 'password' => 'password', 'remember' => 1];
        $url = '/'.AdminEntry::segment();
        foreach ([false, true] as $hasTwoFactor) {
            if ($hasTwoFactor) {
                $admin->forceFill(['two_factor_secret' => app(TwoFactorService::class)->base32Encode(random_bytes(20)),
                    'two_factor_confirmed_at' => now()])->save();
            }
            $this->post($url, $credentials)->assertSessionHasErrors(['email' => trans('auth.failed')])
                ->assertSessionMissing('2fa.pending');
            $this->assertGuest();
        }
        $this->assertDatabaseMissing('security_events', ['event' => 'login.success', 'user_id' => $admin->id]);
        $this->post('/login', $credentials)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->get('/admin')->assertNotFound();
        Notification::assertNothingSent();
    }

    public function test_freeze_during_two_factor_challenge_denies_login_without_consuming_recovery_code(): void
    {
        Notification::fake();
        $recovery = [hash('sha256', 'RECOVERY')];
        $admin = User::factory()->create([
            'role' => 'admin', 'status' => 'active', 'two_factor_secret' => app(TwoFactorService::class)->base32Encode(random_bytes(20)),
            'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $recovery,
        ]);
        $credentials = ['email' => $admin->email, 'password' => 'password'];
        $this->post('/'.AdminEntry::segment(), $credentials)->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $admin->forceFill(['status' => 'frozen'])->save();
        $this->post('/two-factor-challenge', ['code' => 'RECOVERY'])->assertSessionHasErrors('code')
            ->assertSessionMissing('2fa.pending')->assertSessionMissing('2fa.role')->assertSessionMissing('2fa.expires');
        $this->assertGuest();
        $this->assertSame($recovery, $admin->refresh()->two_factor_recovery_codes);
        $this->assertDatabaseMissing('security_events', ['event' => 'auth.two_factor_passed', 'user_id' => $admin->id]);
        $this->actingAs($admin)->get('/admin')->assertForbidden();
    }

    public function test_previously_signed_in_admin_loses_panel_access_when_frozen(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $response = $this->post('/'.AdminEntry::segment(), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect('/two-factor-challenge');
        $cookie = config('session.cookie');
        $this->withCookie($cookie, $response->getCookie($cookie)->getValue());
        $response = $this->post('/two-factor-challenge', ['code' => $this->otp($admin)])->assertRedirect('/admin');
        $this->withCookie($cookie, $response->getCookie($cookie)->getValue());
        $admin->forceFill(['status' => 'frozen'])->save();
        $this->app['auth']->forgetGuards();
        $this->get('/admin')->assertForbidden();
        $this->post('/admin/monitoring/scan')->assertForbidden();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'monitor.scan']);
        foreach (['/dashboard', '/profile', '/profile/dua-langkah', '/integrasi'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->put('/password')->assertForbidden();
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }
}
