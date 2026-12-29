<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\AdminAccounts;
use App\Services\AdminEntry;
use App\Services\AdminPasswordLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private const EMAIL = 'baru@example.test';

    private const PASSWORD = 'SandiAwalTim2026';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'h2h.admin_2fa_required' => true, 'h2h.admin_notifications' => true]);
        Queue::fake();
        Mail::fake();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function details(array $override = []): array
    {
        return $override + [
            'current_password' => 'password', 'name' => 'Rekan Operasional', 'email' => strtoupper(self::EMAIL),
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ];
    }

    public function test_create_directly_with_no_invitation_otp_or_secondary_approval(): void
    {
        User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->actingAs($this->admin)->get(route('admin.team.index'))->assertOk()
            ->assertSee('Buat akun admin')->assertSee('Sandi admin baru')->assertSee('Ulangi sandi admin baru')
            ->assertSee('autocomplete="new-password"', false)->assertSee('autocomplete="current-password"', false)
            ->assertDontSee('Kirim undangan')->assertDontSee('Undangan aktif')->assertDontSee('name="otp"', false)
            ->assertDontSee(AdminEntry::segment());
        $this->post(route('admin.team.store'), $this->details([
            'role' => 'member', 'status' => 'frozen', 'password_login' => true, 'two_factor_confirmed_at' => now(),
        ]))->assertSessionHasNoErrors()->assertRedirectToRoute('admin.team.index')->assertSessionHas('notice');
        $user = User::where('email', self::EMAIL)->sole();
        $this->assertAuthenticatedAs($this->admin);
        $this->assertTrue($user->isAdmin());
        $this->assertFalse($user->hasTwoFactor());
        $this->assertFalse(AdminPasswordLogin::allowed($user));
        $this->assertTrue(Hash::check(self::PASSWORD, $user->getAuthPassword()));
        $this->assertDatabaseHas('balances', ['user_id' => $user->id, 'amount' => 0]);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertDatabaseCount('admin_invitations', 0);
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseHas('admin_notifications', ['kind' => 'team.joined', 'source_id' => $user->id]);
        $this->assertDatabaseMissing('admin_notifications', ['kind' => 'team.requested']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.provisioned', 'actor_id' => $this->admin->id, 'subject_id' => $user->id]);
        $audit = DB::table('audit_logs')->get()->toJson();
        $this->assertStringNotContainsString(self::PASSWORD, $audit);
        $this->assertStringNotContainsString($user->getAuthPassword(), $audit);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->post('/logout');
        $this->post('/'.AdminEntry::segment(), ['email' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertSessionMissing(RequireAdminTwoFactor::SESSION_KEY)->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
    }

    public function test_old_issue_and_cancel_routes_are_removed_and_cannot_create_codes(): void
    {
        $this->assertFalse(Route::has('admin.team.issue'));
        $this->assertFalse(Route::has('admin.team.revoke'));
        $this->assertSame(url('/admin/pengguna'), route('admin.team.store'));
        foreach (['', '/1/kirim-kode', '/1/batalkan', '/1/setujui', '/1/beritahu'] as $path) {
            $this->actingAs($this->admin)->post('/admin/pengguna/undangan'.$path, $this->details())->assertNotFound();
        }
        $this->assertDatabaseCount('admin_invitations', 0);
        $this->assertDatabaseCount('users', 1);
        Mail::assertNothingSent();
    }

    public function test_existing_member_or_admin_is_never_promoted_or_overwritten_and_duplicate_posts_are_safe(): void
    {
        $member = User::factory()->create();
        $this->actingAs($this->admin);
        foreach ([$member, $this->admin] as $user) {
            $this->post(route('admin.team.store'), $this->details(['email' => strtoupper($user->email)]))->assertSessionHasErrors('email');
            $this->assertSame($user->getAuthPassword(), $user->fresh()->getAuthPassword());
        }
        $this->assertFalse($member->fresh()->isAdmin());
        $this->post(route('admin.team.store'), $this->details())->assertSessionHasNoErrors();
        $this->post(route('admin.team.store'), $this->details())->assertSessionHasErrors('email');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'admin.provisioned')->count());
        $this->assertDatabaseCount('users', 3);
    }

    public static function invalidDetails(): array
    {
        return [
            'email' => [['email' => 'salah'], 'email'],
            'name' => [['name' => '<tag>'], 'name'],
            'maker' => [['current_password' => 'salah'], 'current_password'],
            'confirmation' => [['password_confirmation' => 'Berbeda'], 'password'],
            'short' => [['password' => '1234Aa', 'password_confirmation' => '1234Aa'], 'password'],
            'letters only' => [['password' => 'SandiTanpaAngka', 'password_confirmation' => 'SandiTanpaAngka'], 'password'],
            'multibyte' => [['password' => str_repeat('é', 36).'1', 'password_confirmation' => str_repeat('é', 36).'1'], 'password'],
        ];
    }

    #[DataProvider('invalidDetails')]
    public function test_invalid_input_creates_no_accounts_and_never_flashes_secrets(array $override, string $field): void
    {
        $this->actingAs($this->admin)->post(route('admin.team.store'), $this->details($override))->assertSessionHasErrors($field)
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation')
            ->assertSessionMissing('_old_input.current_password');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'admin.provisioned']);
        $this->assertDatabaseCount('admin_invitations', 0);
        Mail::assertNothingSent();
    }

    public function test_old_session_member_and_unverified_admin_cannot_add_admins(): void
    {
        $url = route('admin.team.store');
        $this->post($url, $this->details())->assertNotFound();
        $this->actingAs(User::factory()->create())->post($url, $this->details())->assertForbidden();
        $this->actingAs($this->admin)->withSession([RequireAdminTwoFactor::SESSION_KEY => 'expired'])
            ->postJson($url, $this->details())->assertForbidden();
        $notReady = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->actingAs($notReady)->postJson($url, $this->details())->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    public function test_outer_rollback_keeps_the_account_and_its_notification_out_of_the_database(): void
    {
        $this->actingAs($this->admin)->get(route('admin.team.index'))->assertOk();
        DB::beginTransaction();
        try {
            app(AdminAccounts::class)->create($this->admin, $this->details());
            $this->assertDatabaseHas('users', ['email' => self::EMAIL]);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'admin.provisioned']);
        $this->assertDatabaseCount('admin_notifications', 0);
        Queue::assertNothingPushed();
    }
}
