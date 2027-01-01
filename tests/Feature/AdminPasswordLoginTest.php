<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\AdminAccounts;
use App\Services\AdminEntry;
use App\Services\AdminPasswordLogin;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesAdminPasswordSetup;
use Tests\TestCase;

class AdminPasswordLoginTest extends TestCase
{
    use CreatesAdminPasswordSetup;
    use RefreshDatabase;

    private User $maker;

    private const EMAIL = 'ops@example.test';

    private const PASSWORD = 'UjiAktivasiAdmin987';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'h2h.admin_2fa_required' => true, 'h2h.admin_notifications' => false]);
        Mail::fake();
        $this->maker = User::factory()->create(['role' => 'admin']);
    }

    private function invite(string $email = self::EMAIL, bool $allow = true): object
    {
        $row = $this->sentSetup($this->maker, $email);
        if ($allow) {
            app(AdminAccounts::class)->allowPasswordLogin($row->id, $this->maker->id, $email);
        }

        return $row;
    }

    private function activate(string $email = self::EMAIL): User
    {
        Auth::logout();
        $code = $this->codes[$email];
        $this->post(route('admin-password.store'), [
            'email' => $email, 'code' => $code, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect('/'.AdminEntry::segment());
        $this->assertGuest();
        $this->get('/'.AdminEntry::segment())->assertOk()->assertSee('value="'.$email.'"', false)
            ->assertDontSee($code)->assertDontSee(self::PASSWORD);

        return User::where('email', $email)->sole();
    }

    private function login(User $user): void
    {
        $this->post('/'.AdminEntry::segment(), ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertSessionHasNoErrors()->assertRedirect('/admin')->assertSessionMissing(RequireAdminTwoFactor::SESSION_KEY);
    }

    public function test_only_selected_invites_allow_email_and_password_even_with_live_deposits(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'deposits_activation'], ['value' => 'on']);
        $other = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->invite();
        $this->invite('two@example.test');
        $this->invite('default@example.test', false);
        $this->actingAs($this->maker)->get(route('admin.team.index'))->assertOk()->assertSee('Belum membuat sandi (3)');
        Mail::assertNothingSent();
        foreach ([self::EMAIL, 'two@example.test'] as $email) {
            $user = $this->activate($email);
            $this->assertTrue(AdminPasswordLogin::allowed($user));
            $this->login($user);
            $this->get('/admin')->assertOk();
            $this->get(route('admin.team.index'))->assertOk()->assertSee('Login email dan sandi');
            $this->assertFalse($user->hasTwoFactor());
            $this->post('/logout');
        }
        $ordinary = $this->activate('default@example.test');
        $this->login($ordinary);
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
        $this->assertFalse(AdminPasswordLogin::allowed($other));
        $this->assertFalse(AdminPasswordLogin::allowed($this->maker));
        $this->assertCount(0, app(AdminAccounts::class)->overview()['setups']);
        $this->post('/logout');
        $this->post('/'.AdminEntry::segment(), ['email' => $this->maker->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
    }

    public function test_login_requires_credentials_and_grants_no_otp_for_finance_or_team_changes(): void
    {
        $this->invite();
        $user = $this->activate();
        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->post('/'.AdminEntry::segment(), ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->login($user);
        $this->get('/admin')->assertOk();
        $member = User::factory()->create();
        $this->post(route('admin.members.update', $member), [
            'action' => 'adjust', 'amount' => 100, 'reason' => 'Koreksi uji',
            'request_id' => (string) Str::uuid(), 'password' => self::PASSWORD, 'otp' => '123456',
        ])->assertSessionHasErrors();
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->post(route('admin.team.store'), ['name' => 'Admin', 'email' => 'another@example.test',
            'current_password' => self::PASSWORD])->assertForbidden();
        $this->assertDatabaseCount('admin_invitations', 1);
        $this->post('/logout');
        Auth::login($user);
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_activating_two_factor_ends_password_only_login_even_after_a_reset(): void
    {
        $this->invite();
        $user = $this->activate();
        $this->login($user);
        $this->get(route('two-factor.show'))->assertOk()->assertDontSee('wajib memasang 2FA');
        $code = app(TwoFactorService::class)->code(session('2fa.setup'), intdiv(now()->timestamp, 30));
        $this->post(route('two-factor.confirm'), ['password' => self::PASSWORD, 'code' => $code])
            ->assertOk()->assertSessionMissing(AdminPasswordLogin::SESSION_KEY);
        $this->post('/logout');
        $this->post('/'.AdminEntry::segment(), ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertRedirect(route('two-factor.challenge'));
        $user->refresh()->forceFill(['two_factor_confirmed_at' => null, 'two_factor_secret' => null])->save();
        $this->assertFalse(AdminPasswordLogin::allowed($user));
        $this->login($user);
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
    }

    public function test_maker_can_set_password_directly_for_a_selected_account_once_and_the_old_code_stops_working(): void
    {
        $row = $this->invite();
        $payload = ['name' => 'Operator', 'email' => self::EMAIL, 'current_password' => 'password',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $other = User::factory()->create(['role' => 'admin']);
        $this->actingAs($other)->post(route('admin.team.store'), $payload)->assertSessionHasErrors('email');
        $this->assertTrue(AdminPasswordLogin::reserved($row));
        $this->actingAs($this->maker)->post(route('admin.team.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirectToRoute('admin.team.index');
        $this->assertFalse(AdminPasswordLogin::reserved($row));
        $user = User::where('email', self::EMAIL)->sole();
        $this->assertTrue(AdminPasswordLogin::allowed($user));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.provisioned', 'actor_id' => $this->maker->id, 'subject_id' => $user->id]);
        $this->post('/logout');
        $this->post(route('admin-password.store'), ['code' => $this->codes[self::EMAIL]] + $payload)->assertSessionHasErrors('code');
        $this->login($user);
        $this->get('/admin')->assertOk();
        $this->get(route('admin.team.index'))->assertDontSee('Belum membuat sandi')->assertDontSee('Buat akun admin');
        Mail::assertNothingSent();
    }

    public function test_password_only_session_expires_on_password_change_and_cannot_be_copied(): void
    {
        $this->invite();
        $user = $this->activate();
        $this->login($user);
        $this->get('/admin')->assertOk();
        $value = DB::table('settings')->where('key', 'admin.password.user.'.$user->id)->value('value');
        $other = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        DB::table('settings')->insert(['key' => 'admin.password.user.'.$other->id, 'value' => $value]);
        $this->assertFalse(AdminPasswordLogin::allowed($other));
        $user->update(['password' => 'GantiSandiUji321']);
        Auth::setUser($user->fresh());
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
        $user->forceFill(['status' => 'frozen'])->save();
        $this->assertFalse(AdminPasswordLogin::allowed($user));
        $user->forceFill(['status' => 'active', 'email' => 'other@example.test'])->save();
        $this->assertFalse(AdminPasswordLogin::allowed($user));
    }

    public function test_expired_code_never_works_but_original_maker_can_still_set_the_first_password_for_selected_admin(): void
    {
        $this->invite();
        $this->travel(25)->hours();
        $payload = ['name' => 'Operator', 'email' => self::EMAIL, 'current_password' => 'password',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->get(route('admin-password.show'))->assertStatus(410);
        $this->post(route('admin-password.store'), ['code' => $this->codes[self::EMAIL]] + $payload)->assertSessionHasErrors('code');
        $this->actingAs($this->maker)->get(route('admin.team.index'))->assertOk()->assertSee('Kode email kedaluwarsa')
            ->assertSee('Login tanpa 2FA setelah sandi dibuat');
        $this->post(route('admin.team.store'), $payload)->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->login(User::where('email', self::EMAIL)->sole());
        $this->get('/admin')->assertOk();
    }

    public function test_allowance_cannot_move_to_a_different_account_or_expired_invitation(): void
    {
        $row = $this->invite();
        $service = app(AdminAccounts::class);
        $service->allowPasswordLogin($row->id, $this->maker->id, self::EMAIL);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'admin.invitation.password_login')->count());
        Mail::assertNothingSent();
        foreach ([[$this->maker->id, 'wrong@example.test'], [99, self::EMAIL]] as [$id, $email]) {
            try {
                $service->allowPasswordLogin($row->id, $id, $email);
                $this->fail('Pengajuan tidak sesuai');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('invitation', $e->errors());
            }
        }
        $this->travel(25)->hours();
        $this->expectException(ValidationException::class);
        $service->allowPasswordLogin($row->id, $this->maker->id, self::EMAIL);
    }
}
