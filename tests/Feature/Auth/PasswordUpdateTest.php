<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\TwoFactorGate;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function devices(User $admin): array
    {
        config(['session.driver' => 'database']);
        $this->actingAs($admin);
        session()->put(auth()->guard('web')->getName(), $admin->id);
        $current = session()->getId();
        $other = Str::random(40);
        foreach ([$current, $other] as $id) {
            DB::table('sessions')->updateOrInsert(['id' => $id], ['user_id' => $admin->id, 'payload' => base64_encode(serialize(session()->all())), 'last_activity' => time()]);
        }

        return [$current, $other];
    }

    private function change(User $admin): array
    {
        return ['current_password' => 'password', 'password' => 'another-Strong1!',
            'password_confirmation' => 'another-Strong1!', 'otp' => $this->otp($admin)];
    }

    public function test_admin_replaces_only_current_authenticated_session(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $old = RequireAdminTwoFactor::proof($admin);
        $token = $admin->getRememberToken();
        [$current, $other] = $this->devices($admin);
        $this->withCookie(config('session.cookie'), $current)->put('/password', $this->change($admin))->assertSessionHas('status', 'password-updated');
        $this->assertNotSame($current, session()->getId());
        $this->assertDatabaseMissing('sessions', ['id' => $other]);
        $this->assertDatabaseMissing('sessions', ['id' => $current]);
        $this->assertDatabaseHas('sessions', ['id' => session()->getId(), 'user_id' => $admin->id]);
        auth()->forgetGuards();
        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($token, $admin->refresh()->getRememberToken());
        $this->assertNotSame($old, RequireAdminTwoFactor::proof($admin));
        $this->assertSame(RequireAdminTwoFactor::proof($admin), session(RequireAdminTwoFactor::SESSION_KEY));
        $this->assertDatabaseHas('security_events', ['event' => 'auth.admin_password_changed', 'user_id' => $admin->id]);
    }

    public function test_failure_after_revocation_rolls_back_every_change(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        [, $other] = $this->devices($admin);
        $token = $admin->getRememberToken();
        $this->withoutExceptionHandling();
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_contains($sql, 'security_events') && str_contains($sql, 'insert')) {
                throw new RuntimeException('event gagal');
            }
        });
        try {
            $this->put('/password', $this->change($admin));
            $this->fail('Perubahan harus dibatalkan.');
        } catch (RuntimeException $error) {
            $this->assertSame('event gagal', $error->getMessage());
        }
        $this->assertDatabaseHas('sessions', ['id' => $other]);
        $this->assertSame($token, $admin->refresh()->getRememberToken());
        $this->assertNull($admin->two_factor_last_step);
        $this->assertTrue(Hash::check('password', $admin->password));
    }

    public function test_member_reset_token_cannot_change_admin_password_after_promotion(): void
    {
        $member = User::factory()->create();
        $token = Password::createToken($member);
        $member->forceFill(['role' => 'admin'])->save();
        $this->post('/reset-password', ['email' => $member->email, 'token' => $token,
            'password' => 'another-Strong1!', 'password_confirmation' => 'another-Strong1!'])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $member->refresh()->password));
    }

    /** Sesi memuat akun sebagai member, sedangkan baris basis data sudah dipromosikan menjadi admin. */
    private function promotedAfterLogin(): User
    {
        $session = User::factory()->create()->fresh();
        User::findOrFail($session->id)->forceFill(['role' => 'admin', 'two_factor_secret' => UserFactory::OTP_SECRET,
            'two_factor_confirmed_at' => now()])->save();
        $this->assertSame('member', $session->role);
        $this->actingAs($session);

        return $session;
    }

    private function securityEvents(string $event, int $userId): int
    {
        return DB::table('security_events')->where('event', $event)->where('user_id', $userId)->count();
    }

    public static function staleRoleBadCodes(): iterable
    {
        yield 'tanpa OTP' => [[]];
        yield 'OTP kosong' => [['otp' => '']];
        yield 'OTP salah' => [['otp' => '000000x']];
        yield 'OTP bukan teks' => [['otp' => ['123456']]];
    }

    #[DataProvider('staleRoleBadCodes')]
    public function test_stale_member_session_of_an_admin_records_the_failed_code_once(array $code): void
    {
        $user = $this->promotedAfterLogin();
        $this->put('/password', [...Arr::except($this->change($user), 'otp'), ...$code])->assertSessionHasErrors('otp');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertSame(1, $this->securityEvents('auth.two_factor_failed.account', $user->id));
        $this->assertSame(1, RateLimiter::attempts('2fa:user:'.$user->id));
        $this->assertSame(1, RateLimiter::attempts('2fa:ip:127.0.0.1'));
        $this->assertNull($user->fresh()->two_factor_last_step);
    }

    public function test_stale_member_session_of_an_admin_succeeds_with_a_correct_code(): void
    {
        $user = $this->promotedAfterLogin();
        $token = $user->fresh()->getRememberToken();
        [, $other] = $this->devices($user);
        $this->put('/password', $this->change($user))->assertSessionHasNoErrors()->assertSessionHas('status', 'password-updated');
        $this->assertTrue(Hash::check('another-Strong1!', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => $other]);
        $this->assertNotSame($token, $user->fresh()->getRememberToken());
        $this->assertSame(1, $this->securityEvents('auth.admin_password_changed', $user->id));
        $this->assertSame(0, RateLimiter::attempts('2fa:user:'.$user->id));
    }

    public static function sessionRoles(): iterable
    {
        yield 'sesi member usang' => [true];
        yield 'sesi admin' => [false];
    }

    #[DataProvider('sessionRoles')]
    public function test_code_limit_applies_to_admin_accounts_whatever_the_session_says(bool $stale): void
    {
        if ($stale) {
            $user = $this->promotedAfterLogin();
        } else {
            $this->actingAs($user = User::factory()->create(['role' => 'admin']));
        }
        $wrong = [...$this->change($user), 'otp' => '000000x'];
        for ($i = 0; $i < TwoFactorGate::MAX_PER_ACCOUNT; $i++) {
            $this->put('/password', $wrong)->assertSessionHasErrors('otp');
        }
        $this->assertSame(5, $this->securityEvents('auth.two_factor_failed.account', $user->id));
        $this->assertSame(0, $this->securityEvents('auth.two_factor_limited', $user->id));
        // Sesudah batas, kode yang benar pun ditolak. Penolakan tidak menambah hitungan gagal.
        $this->put('/password', $this->change($user))->assertSessionHasErrors('otp');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertSame(1, $this->securityEvents('auth.two_factor_limited', $user->id));
        $this->assertSame(5, $this->securityEvents('auth.two_factor_failed.account', $user->id));
        $this->assertSame(5, RateLimiter::attempts('2fa:user:'.$user->id));
    }

    public function test_wrong_password_on_a_promoted_account_is_not_counted_as_a_code_failure(): void
    {
        $user = $this->promotedAfterLogin();
        // Sandi berubah sesudah validasi permintaan: pemeriksaan di bawah kunci yang menolak.
        $input = $this->change($user);
        User::findOrFail($user->id)->forceFill(['password' => 'changed-Elsewhere1!'])->save();
        $this->put('/password', $input)->assertSessionHasErrors('current_password');
        $this->assertSame(0, RateLimiter::attempts('2fa:user:'.$user->id));
        $this->assertSame(0, $this->securityEvents('auth.two_factor_failed.account', $user->id));
    }

    public function test_member_is_not_blocked_by_the_code_limit_of_its_address(): void
    {
        for ($i = 0; $i < TwoFactorGate::MAX_PER_IP; $i++) {
            RateLimiter::hit('2fa:ip:127.0.0.1', 300);
        }
        $user = User::factory()->create();
        $this->actingAs($user)->put('/password', Arr::except($this->change($user), 'otp'))->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('another-Strong1!', $user->fresh()->password));
        $this->assertDatabaseCount('security_events', 0);
    }

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->put('/password', [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->put('/password', [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('updatePassword', 'current_password')
            ->assertRedirect('/profile');
    }
}
