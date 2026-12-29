<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAdminPasswordSetup;
use Tests\TestCase;

class AdminInvitationTest extends TestCase
{
    use CreatesAdminPasswordSetup;
    use RefreshDatabase;

    private User $owner;

    private const EMAIL = 'tim@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
        Mail::fake();
        $this->owner = User::factory()->create(['role' => 'admin']);
    }

    private function redeem(string $code, array $override = [])
    {
        Auth::logout();

        return $this->post(route('admin-password.store'), $override + ['code' => $code, 'email' => self::EMAIL,
            'password' => 'SandiPanjang2026!', 'password_confirmation' => 'SandiPanjang2026!']);
    }

    public function test_first_visit_uses_the_uncached_registration_path_and_old_link_drops_all_parameters(): void
    {
        $this->sentSetup($this->owner, self::EMAIL);
        $url = url('/register/undangan-admin');
        $this->assertSame($url, route('admin-password.show'));
        $this->assertSame($url, route('admin-password.store'));
        $this->get('/undangan-admin?code=dummy&email=ignored')->assertRedirect($url)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertDontSee('name="_token"', false);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-LiteSpeed-Cache-Control', 'no-cache')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('action="'.$url.'"', false)
            ->assertSee('name="_token"', false)->assertDontSee('dummy')->assertDontSee('ignored');
        $this->assertDatabaseCount('admin_invitations', 1);
    }

    public function test_old_code_sets_a_password_once_without_signing_in_or_exposing_the_admin_entry(): void
    {
        $id = $this->sentSetup($this->owner, self::EMAIL)->id;
        $code = $this->codes[self::EMAIL];
        $this->actingAs($this->owner)->get(route('admin.team.index'))->assertOk()->assertSee('Belum membuat sandi')
            ->assertSee('Tetapkan sandi')->assertDontSee('Batalkan undangan')->assertDontSee($code)->assertDontSee(hash('sha256', $code));
        Auth::logout();
        $this->get(route('admin-password.show'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee(AdminEntry::segment());
        $this->redeem($code)->assertRedirect('/'.AdminEntry::segment());
        $this->assertGuest();
        $user = User::where('email', self::EMAIL)->sole();
        $this->assertTrue($user->isAdmin());
        $this->assertTrue(Hash::check('SandiPanjang2026!', $user->password));
        $this->assertFalse($user->hasTwoFactor());
        $this->assertDatabaseHas('balances', ['user_id' => $user->id, 'amount' => 0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.provisioned', 'subject_id' => $user->id]);
        $this->assertDatabaseHas('admin_invitations', ['id' => $id, 'code_hash' => null, 'seal' => null]);
        $this->assertStringNotContainsString($code, DB::table('audit_logs')->get()->toJson());
        $this->redeem($code)->assertSessionHasErrors('code');
        $this->assertDatabaseCount('users', 2);
        $this->actingAs($user)->get('/admin')->assertRedirect(route('two-factor.show'));
    }

    public function test_invalid_credentials_do_not_consume_code_or_leak_into_session(): void
    {
        $this->sentSetup($this->owner, self::EMAIL);
        $code = $this->codes[self::EMAIL];
        $this->redeem($code, ['password_confirmation' => 'Berbeda'])->assertSessionHasErrors('password');
        $this->redeem($code, ['password' => '123'])->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.code')->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->redeem($code, ['email' => 'orang@example.test'])->assertSessionHasErrors('code');
        $this->redeem(str_repeat('a', 40))->assertSessionHasErrors('code');
        $this->assertDatabaseCount('users', 1);
    }

    public static function invalidations(): array
    {
        return array_map(fn ($reason) => [$reason], ['expired', 'revoked', 'security', 'maker', 'tampered', 'member']);
    }

    #[DataProvider('invalidations')]
    public function test_unsafe_or_obsolete_invitation_is_rejected(string $reason): void
    {
        $id = $this->sentSetup($this->owner, self::EMAIL)->id;
        $code = $this->codes[self::EMAIL];
        match ($reason) {
            'expired' => $this->travel(24)->hours(),
            'revoked' => DB::table('admin_invitations')->where('id', $id)->update(['revoked_at' => now()]),
            'security' => $this->owner->update(['password' => 'new-password-again']),
            'maker' => $this->owner->forceFill(['status' => 'frozen'])->save(),
            'tampered' => DB::table('admin_invitations')->update(['name' => 'Perubahan tanpa izin']),
            'member' => User::factory()->create(['email' => self::EMAIL]),
            default => null,
        };
        $this->redeem($code)->assertSessionHasErrors('code');
        $this->assertDatabaseMissing('users', ['role' => 'admin', 'email' => self::EMAIL]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'admin.provisioned']);
    }

    public function test_previously_approved_code_remains_bound_to_its_original_checker(): void
    {
        $checker = User::factory()->create(['role' => 'admin']);
        $this->sentSetup($this->owner, self::EMAIL, $checker);
        $checker->forceFill(['status' => 'frozen'])->save();
        $this->redeem($this->codes[self::EMAIL])->assertSessionHasErrors('code');
    }

    public function test_last_expired_setup_closes_the_old_form_without_exposing_a_login_address(): void
    {
        $this->sentSetup($this->owner, self::EMAIL);
        $this->travel(24)->hours();
        $this->get(route('admin-password.show'))->assertStatus(410)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertDontSee('name="code"', false)->assertDontSee(AdminEntry::segment());
        Mail::assertNothingSent();
    }
}
