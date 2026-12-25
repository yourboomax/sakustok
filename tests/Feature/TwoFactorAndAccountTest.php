<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TwoFactorAndAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->user = User::factory()->create(['role' => 'member', 'whatsapp' => null]);
        $this->user->forceFill(['email_verified_at' => now()])->save();
    }

    public function test_totp_matches_rfc_6238_test_vector(): void
    {
        $service = app(TwoFactorService::class);
        // RFC 6238 Lampiran B (SHA-1), kunci "12345678901234567890", 8 digit terakhir 94287082.
        $secret = $service->base32Encode('12345678901234567890');
        $this->assertSame('287082', $service->code($secret, intdiv(59, 30)));
        $this->assertSame('081804', $service->code($secret, intdiv(1111111109, 30)));
        $this->travelTo(now()->setTimestamp(59));
        $this->assertSame(1, $service->step($secret, '287082'));
        // Langkah yang sudah dipakai, atau lebih lama, tidak pernah diterima lagi.
        $this->assertNull($service->step($secret, '287082', 1));
        $this->assertNull($service->step($secret, '287082', 2));
        $this->assertNull($service->step($secret, '000000'));
        $this->assertNull($service->step($secret, 'abc'));
        $this->travelTo(now()->setTimestamp(1111111111));
        $this->assertSame(intdiv(1111111109, 30), $service->step($secret, '081804'));
    }

    public function test_enable_flow_then_login_code(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $this->actingAs($this->user)->get('/profile/dua-langkah')->assertOk()->assertSee('Kunci rahasia');
        $secret = session('2fa.setup');

        $this->actingAs($this->user)->post('/profile/dua-langkah', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($this->user)->post('/profile/dua-langkah', ['code' => $twoFactor->code($secret, intdiv(time(), 30))])
            ->assertOk()->assertSessionMissing('recovery_codes')->assertViewHas('codes');
        $this->user->refresh();
        $this->assertTrue($this->user->hasTwoFactor());
        $this->assertCount(8, $this->user->two_factor_recovery_codes);
        // Secret terenkripsi di database, bukan teks biasa.
        $this->assertNotSame($secret, DB::table('users')->where('id', $this->user->id)->value('two_factor_secret'));

        auth()->logout();
        $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');

        $this->post('/two-factor-challenge', ['code' => '111111'])->assertSessionHasErrors('code');
        $this->assertGuest();
        // Kode aktivasi sudah terpakai. Tunggu langkah berikutnya.
        $this->post('/two-factor-challenge', ['code' => $twoFactor->code($secret, intdiv(time(), 30))])->assertSessionHasErrors('code');
        $this->travel(30)->seconds();
        $this->post('/two-factor-challenge', ['code' => $twoFactor->code($secret, intdiv(now()->getTimestamp(), 30))])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_recovery_code_works_once(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $codes = $twoFactor->recoveryCodes(2);
        $this->user->forceFill([
            'two_factor_secret' => $twoFactor->generateSecret(),
            'two_factor_recovery_codes' => array_map(fn ($code) => hash('sha256', $code), $codes),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => strtolower($codes[0])])->assertRedirect('/dashboard');
        $this->assertAuthenticated();
        $this->assertCount(1, $this->user->refresh()->two_factor_recovery_codes);

        auth()->logout();
        $this->post('/login', ['email' => $this->user->email, 'password' => 'password']);
        $this->post('/two-factor-challenge', ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_disabling_code(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $this->user->forceFill([
            'two_factor_secret' => $twoFactor->generateSecret(), 'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($this->user)->delete('/profile/dua-langkah', ['password' => 'salah'])->assertSessionHasErrors('password');
        $this->assertTrue($this->user->refresh()->hasTwoFactor());

        $this->actingAs($this->user)->delete('/profile/dua-langkah', ['password' => 'password'])->assertSessionHas('notice');
        $this->assertFalse($this->user->refresh()->hasTwoFactor());
    }

    public function test_challenge_code(): void
    {
        $this->get('/two-factor-challenge')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
    }

    public function test_profile_updates_whatsapp_with_normalization_and_uniqueness(): void
    {
        $other = User::factory()->create(['whatsapp' => '6281111111111']);

        $this->actingAs($this->user)->patch('/profile', ['name' => 'Nama Baru', 'email' => $this->user->email, 'whatsapp' => '0812-3456-7890'])
            ->assertRedirect('/profile')->assertSessionHas('status', 'profile-updated');
        $this->assertSame('6281234567890', $this->user->refresh()->whatsapp);
        $this->assertSame('Nama Baru', $this->user->name);

        $this->actingAs($this->user)->patch('/profile', ['name' => 'X', 'email' => $this->user->email, 'whatsapp' => $other->whatsapp])
            ->assertSessionHasErrors('whatsapp');
        $this->actingAs($this->user)->patch('/profile', ['name' => 'X', 'email' => $this->user->email, 'whatsapp' => '12345'])
            ->assertSessionHasErrors('whatsapp');
    }
}
