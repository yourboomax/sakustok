<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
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
