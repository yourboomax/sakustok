<?php

namespace Tests\Feature;

use App\Mail\AdminInvitationMail;
use App\Models\User;
use App\Services\AdminEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminInvitationTest extends TestCase
{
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

    private function confirmation(User $actor): array
    {
        return ['otp' => $this->otp($actor), 'current_password' => 'password'];
    }

    private function invite(): int
    {
        $this->actingAs($this->owner)->post(route('admin.team.store'), $this->confirmation($this->owner) + [
            'email' => strtoupper(self::EMAIL), 'name' => 'Rekan Operasional',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.team.index'));

        return DB::table('admin_invitations')->sole()->id;
    }

    private function code(): string
    {
        Mail::assertSent(AdminInvitationMail::class, 1);
        $mail = Mail::sent(AdminInvitationMail::class)->sole();
        $this->assertTrue($mail->hasTo(self::EMAIL));

        return $mail->code;
    }

    private function redeem(string $code, array $override = [])
    {
        Auth::logout();

        return $this->post(route('invitation.redeem'), $override + ['code' => $code, 'email' => self::EMAIL,
            'password' => 'SandiPanjang2026!', 'password_confirmation' => 'SandiPanjang2026!']);
    }

    public function test_first_visit_uses_the_uncached_registration_path_and_old_link_drops_all_parameters(): void
    {
        $url = url('/register/undangan-admin');
        $this->assertSame($url, route('invitation.show'));
        $this->assertSame($url, route('invitation.redeem'));
        $this->get('/undangan-admin?code=dummy&email=ignored')->assertRedirect($url)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertDontSee('name="_token"', false);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-LiteSpeed-Cache-Control', 'no-cache')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('action="'.$url.'"', false)
            ->assertSee('name="_token"', false)->assertDontSee('dummy')->assertDontSee('ignored');
        $this->assertDatabaseCount('admin_invitations', 0);
    }

    public function test_invite_roundtrip_confirms_email_without_signing_in_or_leaking_entry_and_requires_2fa(): void
    {
        $this->actingAs($this->owner)->get(route('admin.team.index'))->assertOk()->assertSee('Kirim undangan')->assertSee('Pengguna admin')
            ->assertSee('2FA aktif')->assertDontSee('Email belum diverifikasi');
        $id = $this->invite();
        $code = $this->code();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('admin_invitations', ['id' => $id, 'code_hash' => hash('sha256', $code)]);
        $mail = Mail::sent(AdminInvitationMail::class)->sole()->render();
        $this->assertStringContainsString($code, $mail);
        $this->assertStringContainsString(route('invitation.show'), $mail);
        $this->assertStringNotContainsString(AdminEntry::segment(), $mail);
        $this->actingAs($this->owner)->get(route('admin.team.index'))->assertOk()->assertSee('Menunggu aktivasi')
            ->assertSee('Batalkan undangan')->assertDontSee($code)->assertDontSee(hash('sha256', $code));
        Auth::logout();
        $this->get(route('invitation.show'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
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

    public function test_three_or_more_need_independent_approval_and_cannot_approve_twice(): void
    {
        $checker = User::factory()->create(['role' => 'admin']);
        $id = $this->invite();
        Mail::assertNothingSent();
        $this->actingAs($this->owner)->post(route('admin.team.approve', $id), $this->confirmation($this->owner))->assertSessionHasErrors('invitation');
        Mail::assertNothingSent();
        $this->actingAs($checker)->get(route('admin.team.index'))->assertOk()->assertSee('Setujui dan kirim undangan');
        $this->actingAs($checker)->post(route('admin.team.approve', $id), $this->confirmation($checker))->assertSessionHasNoErrors();
        $this->actingAs($checker)->post(route('admin.team.approve', $id), $this->confirmation($checker))->assertSessionHasErrors('invitation');
        $this->assertDatabaseHas('admin_invitations', ['maker_id' => $this->owner->id, 'approver_id' => $checker->id]);
        $this->redeem($this->code())->assertRedirect('/'.AdminEntry::segment());
        $this->assertDatabaseCount('users', 3);
    }

    public function test_new_email_only_and_privileged_actions_recheck_password_and_single_use_otp(): void
    {
        $member = User::factory()->create(['email' => self::EMAIL]);
        $this->get(route('admin.team.index'))->assertNotFound();
        $this->actingAs($member)->get(route('admin.team.index'))->assertForbidden();
        $this->actingAs($member)->post(route('admin.team.store'))->assertForbidden();
        $data = ['name' => 'Teman', 'email' => strtoupper(self::EMAIL)] + $this->confirmation($this->owner);
        $this->actingAs($this->owner);
        $this->post(route('admin.team.store'), $data)->assertSessionHasErrors('email');
        $data['email'] = 'admin2@example.test';
        $this->post(route('admin.team.store'), ['current_password' => 'keliru'] + $data)->assertSessionHasErrors('current_password');
        $this->post(route('admin.team.store'), ['otp' => 'abcdef'] + $data)->assertSessionHasErrors('otp');
        Mail::assertNothingSent();
        $this->assertDatabaseCount('admin_invitations', 0);
        $this->assertSame('member', $member->fresh()->role);
        $this->post(route('admin.team.store'), $data)->assertSessionHasNoErrors();
        $this->post(route('admin.team.revoke', DB::table('admin_invitations')->sole()->id), $data)->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas('security_events', ['event' => 'auth.two_factor_failed.provision']);
    }

    public function test_solo_admin_cannot_create_batch_and_invalid_inputs_stay_private(): void
    {
        $this->invite();
        $this->actingAs($this->owner)->post(route('admin.team.store'), ['email' => 'admin3@example.test', 'name' => 'Operator'] +
            $this->confirmation($this->owner))->assertSessionHasErrors('email');
        $code = $this->code();
        $this->redeem($code, ['password' => '123'])->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.code')->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->redeem($code, ['email' => 'orang@example.test'])->assertSessionHasErrors('code');
        $this->redeem(str_repeat('a', 40))->assertSessionHasErrors('code');
        $this->assertDatabaseCount('users', 1);
    }

    public static function invalidations(): array
    {
        return array_map(fn ($reason) => [$reason], ['expired', 'revoked', 'security', 'maker', 'tampered', 'member', 'added', 'checker']);
    }

    #[DataProvider('invalidations')]
    public function test_unsafe_or_obsolete_invitation_is_rejected(string $reason): void
    {
        if ($reason === 'checker') {
            $other = User::factory()->create(['role' => 'admin']);
        }
        $id = $this->invite();
        if (isset($other)) {
            $this->actingAs($other)->post(route('admin.team.approve', $id), $this->confirmation($other))->assertSessionHasNoErrors();
            $other->forceFill(['status' => 'frozen'])->save();
        }
        $code = $this->code();
        match ($reason) {
            'expired' => $this->travel(24)->hours(),
            'revoked' => $this->actingAs($this->owner)->post(route('admin.team.revoke', $id), $this->confirmation($this->owner))->assertSessionHasNoErrors(),
            'security' => $this->owner->update(['password' => 'new-password-again']),
            'maker' => $this->owner->forceFill(['status' => 'frozen'])->save(),
            'tampered' => DB::table('admin_invitations')->update(['name' => 'Perubahan tanpa izin']),
            'member' => User::factory()->create(['email' => self::EMAIL]),
            'added' => User::factory()->create(['role' => 'admin']),
            default => null,
        };
        $this->redeem($code)->assertSessionHasErrors('code');
        $this->assertDatabaseMissing('users', ['role' => 'admin', 'email' => self::EMAIL]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'admin.provisioned']);
    }

    public function test_delivery_failure_cancels_code_without_putting_secrets_in_logs(): void
    {
        config(['mail.default' => 'log']);
        $this->actingAs($this->owner)->post(route('admin.team.store'), $this->confirmation($this->owner) + [
            'email' => self::EMAIL, 'name' => 'Teman',
        ])->assertSessionHasErrors('invitation');
        Mail::assertNothingSent();
        $this->assertNotNull(DB::table('admin_invitations')->sole()->revoked_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.invitation.failed']);
        $this->assertDatabaseCount('users', 1);
    }
}
