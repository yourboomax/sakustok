<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Mail\AdminInvitationMail;
use App\Models\User;
use App\Services\AdminEntry;
use App\Services\AdminInvitations;
use App\Services\IntegrityKey;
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
        $this->actingAs($this->owner)->post(route('admin.team.store'), [
            'current_password' => 'password', 'email' => strtoupper(self::EMAIL), 'name' => 'Rekan Operasional',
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
        $this->assertStringContainsString('Aktifkan akun dan buat kata sandi', $mail);
        $this->assertStringContainsString('minimal 14 karakter', $mail);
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

    public function test_existing_team_issues_directly_and_no_longer_accepts_approval_or_notification_posts(): void
    {
        User::factory()->create(['role' => 'admin']);
        $id = $this->invite();
        $this->assertDatabaseHas('admin_invitations', ['id' => $id, 'approver_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $id, 'action' => 'admin.invitation.issued']);
        $this->get(route('admin.team.index'))->assertOk()->assertSee('Email kode aktivasi dikirim')
            ->assertDontSee('Perlu persetujuan')->assertDontSee('Setujui dan kirim');
        foreach (['setujui', 'beri-kabar'] as $path) {
            $this->post("/admin/pengguna/undangan/{$id}/{$path}")->assertNotFound();
        }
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
        $this->post(route('admin.team.store'), ['current_password' => null] + $data)->assertSessionHasErrors('current_password');
        Mail::assertNothingSent();
        $this->assertDatabaseCount('admin_invitations', 0);
        $this->assertSame('member', $member->fresh()->role);
        $this->post(route('admin.team.store'), ['otp' => 'diabaikan'] + $data)->assertSessionHasNoErrors();
        $this->assertNull($this->owner->fresh()->two_factor_last_step);
        $this->owner->forceFill(['two_factor_last_step' => intdiv(now()->timestamp, 30)])->save();
        $this->post(route('admin.team.revoke', DB::table('admin_invitations')->sole()->id), $data)->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas('security_events', ['event' => 'auth.two_factor_failed.provision']);
    }

    public function test_multiple_invites_are_independent_and_both_recipients_can_set_passwords(): void
    {
        $this->invite();
        $code = $this->code();
        $this->post(route('admin.team.store'), ['email' => 'admin3@example.test', 'name' => 'Operator', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        Mail::assertSent(AdminInvitationMail::class, 2);
        $second = Mail::sent(AdminInvitationMail::class)->first(fn ($mail) => $mail->hasTo('admin3@example.test'))->code;
        $this->assertNotSame($code, $second);
        $this->redeem($code, ['email' => 'admin3@example.test'])->assertSessionHasErrors('code');
        $this->redeem($second, ['email' => 'admin3@example.test'])->assertSessionHasNoErrors();
        $this->redeem($code)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('users', 3);
        $this->assertSame(2, DB::table('admin_invitations')->whereNotNull('used_at')->count());
    }

    public function test_invalid_credentials_do_not_consume_code_or_leak_into_session(): void
    {
        $this->invite();
        $code = $this->code();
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
        $id = $this->invite();
        $code = $this->code();
        match ($reason) {
            'expired' => $this->travel(24)->hours(),
            'revoked' => $this->actingAs($this->owner)->post(route('admin.team.revoke', $id), $this->confirmation($this->owner))->assertSessionHasNoErrors(),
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

    public function test_second_admin_without_authenticator_does_not_block_direct_codes(): void
    {
        User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        config(['h2h.admin_notifications' => false]);
        $this->actingAs($this->owner)->get(route('admin.team.index'))->assertOk()->assertDontSee('name="otp"', false);
        foreach (['one@example.test', 'two@example.test'] as $email) {
            $data = ['name' => 'Operator', 'email' => $email, 'current_password' => 'password'];
            $this->post(route('admin.team.store'), $data)->assertSessionHasNoErrors();
            $this->post(route('admin.team.store'), $data)->assertSessionHasErrors('email');
            Mail::assertSent(AdminInvitationMail::class, fn ($mail) => $mail->hasTo($email));
        }
        Mail::assertSent(AdminInvitationMail::class, 2);
        $this->assertDatabaseCount('users', 2);
        $this->assertSame(2, DB::table('admin_invitations')->whereNotNull('code_hash')->count());
    }

    private function legacy(?User $checker = null): int
    {
        $owner = $this->owner->fresh();
        $expires = now()->addHour()->toDateTimeString();
        $approved = $checker ? now()->toDateTimeString() : null;
        $hash = $checker ? hash('sha256', str_repeat('A', 40)) : null;
        $id = DB::table('admin_invitations')->insertGetId([
            'email' => self::EMAIL, 'name' => 'Operator', 'maker_id' => $owner->id, 'created_at' => now(),
            'expires_at' => $expires, 'approved_at' => $approved, 'approver_id' => $checker?->id, 'code_hash' => $hash,
        ]);
        $proof = [[$owner->email, RequireAdminTwoFactor::proof($owner)]];
        if ($checker) {
            $proof[] = [$checker->email, RequireAdminTwoFactor::proof($checker)];
        }
        $seal = IntegrityKey::mac('admin.invitation.v1', [$id, 'Operator', self::EMAIL, $owner->id, $checker?->id, $approved, $expires, $hash, $proof]);
        DB::table('admin_invitations')->where('id', $id)->update(['seal' => $seal]);
        \App\Services\AdminAudit::record($owner, 'admin.invitation.requested', 'admin_invitation', $id, [], []);

        return $id;
    }

    public function test_previously_approved_code_remains_bound_to_its_original_checker(): void
    {
        $checker = User::factory()->create(['role' => 'admin']);
        $this->legacy($checker);
        $checker->forceFill(['status' => 'frozen'])->save();
        $this->redeem(str_repeat('A', 40))->assertSessionHasErrors('code');
    }

    public function test_legacy_invitation_requires_maker_and_password_and_can_only_issue_once(): void
    {
        $other = User::factory()->create(['role' => 'admin']);
        $id = $this->legacy();
        $url = route('admin.team.issue', $id);
        $data = ['current_password' => 'password', 'email' => 'other@example.test'];
        $this->actingAs($other)->post($url, $data)->assertSessionHasErrors('invitation');
        $this->actingAs($this->owner)->post($url, ['current_password' => 'salah'])->assertSessionHasErrors('current_password');
        Mail::assertNothingSent();
        $this->get(route('admin.team.index'))->assertSee('Kirim kode aktivasi')->assertSee($url);
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, $data)->assertSessionHasErrors('invitation');
        $this->get(route('admin.team.index'))->assertDontSee($url)->assertSee('Email kode aktivasi dikirim');
        $this->redeem($this->code())->assertSessionHasNoErrors();
    }

    public function test_migration_matches_sealed_maker_and_recipient_and_never_reissues_a_code(): void
    {
        $other = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $id = $this->legacy();
        $service = app(AdminInvitations::class);
        foreach ([[$other->id, self::EMAIL], [$this->owner->id, 'other@example.test']] as [$maker, $recipient]) {
            try {
                $service->migratePending($id, $maker, $recipient);
                $this->fail('Salah tujuan');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('invitation', $e->errors());
            }
        }
        Mail::assertNothingSent();
        $service->migratePending($id, $this->owner->id, self::EMAIL);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.invitation.migrated', 'actor_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.invitation.activation_sent']);
        try {
            $service->migratePending($id, $this->owner->id, self::EMAIL);
            $this->fail('Kode ganda');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('invitation', $e->errors());
        }
        $this->redeem($this->code())->assertRedirect('/'.AdminEntry::segment());
    }

    public function test_tampered_pending_invitation_cannot_be_converted(): void
    {
        $id = $this->legacy();
        DB::table('admin_invitations')->where('id', $id)->update(['name' => 'Berubah']);
        $this->actingAs($this->owner)->post(route('admin.team.issue', $id), ['current_password' => 'password'])
            ->assertSessionHasErrors('invitation');
        Mail::assertNothingSent();
    }

    public function test_activation_code_is_not_sent_if_outer_transaction_rolls_back(): void
    {
        User::factory()->create(['role' => 'admin']);
        DB::beginTransaction();
        try {
            $this->invite();
        } finally {
            DB::rollBack();
        }
        Mail::assertNothingSent();
        $this->assertDatabaseCount('admin_invitations', 0);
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
