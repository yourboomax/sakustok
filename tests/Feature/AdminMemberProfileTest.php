<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminMemberService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AdminMemberProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    private array $input = [
        'name' => 'Dewi   Ayu', 'email' => 'Dewi@Example.com', 'whatsapp' => '0812-3456-7890', 'status' => 'active',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->create(['role' => 'admin', 'password' => 'admin-confirmation']);
        $this->member = User::factory()->create(['whatsapp' => '6285555555555'])->refresh();
    }

    public function test_only_active_admin_can_open_forms_or_change_members_and_admins_are_not_targets(): void
    {
        $edit = route('admin.members.edit', $this->member);
        foreach ([$this->member, User::factory()->create(['role' => 'admin', 'status' => 'frozen'])] as $actor) {
            $this->actingAs($actor)->get('/admin/member/baru')->assertForbidden();
            $this->post('/admin/member', $this->input)->assertForbidden();
            $this->get($edit)->assertForbidden();
            $this->post($edit, ['password' => 'password'])->assertForbidden();
        }
        $this->actingAs($this->admin)->get(route('admin.members.edit', $this->admin))->assertNotFound();
        $this->post(route('admin.members.profile', $this->admin), [])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'dewi@example.com']);
        $this->assertDatabaseCount('audit_logs', 0);
        Notification::assertNothingSent();
    }

    public function test_creation_sends_normal_links_without_exposing_secrets_or_assigning_balance(): void
    {
        $this->actingAs($this->admin)->get('/admin/member')->assertOk()->assertSee(route('admin.members.create'));
        $this->get('/admin/member/baru')->assertOk()->assertSee('Buat member')
            ->assertDontSee('type="password"', false)->assertDontSee('name="role"', false);
        $response = $this->post('/admin/member', $this->input)->assertSessionHasNoErrors();
        $member = User::whereEmail('dewi@example.com')->sole();
        $response->assertRedirect(route('admin.members.show', $member))->assertSessionHas('notice');
        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame('member', $member->role);
        $this->assertNull($member->terms_accepted_at);
        $this->assertFalse($member->hasVerifiedEmail());
        $this->assertFalse(Hash::check('admin-confirmation', $member->password));
        $this->assertDatabaseMissing('balances', ['user_id' => $member->id]);
        $this->assertDatabaseMissing('balance_mutations', ['user_id' => $member->id]);
        $expected = ['name' => 'Dewi Ayu', 'email' => 'dewi@example.com', 'whatsapp' => '6281234567890', 'status' => 'active'];
        $this->assertSame($expected, $member->only(array_keys($expected)));
        $audit = DB::table('audit_logs')->where('action', 'member.created')->sole();
        $this->assertEquals($this->admin->id, $audit->actor_id);
        $this->assertEquals($member->id, $audit->subject_id);
        $this->assertSame([], json_decode($audit->before, true));
        $this->assertEquals($expected, json_decode($audit->after, true));
        Notification::assertSentToTimes($member, ResetPassword::class, 1);
        Notification::assertSentToTimes($member, VerifyEmail::class, 1);
        Notification::assertCount(2);
        $reset = Notification::sent($member, ResetPassword::class)->sole();
        $verification = Notification::sent($member, VerifyEmail::class)->sole()->toMail($member);
        $this->assertSame('Atur kata sandi akun Anda', $reset->toMail($member)->subject);
        $this->assertSame('Verifikasi alamat email', $verification->subject);
        $this->assertStringContainsString('atur kata sandi terlebih dahulu', $verification->render()->toHtml());
        foreach (['/admin/member', '/admin/member/'.$member->id, '/admin/member/'.$member->id.'/edit', '/admin/audit'] as $url) {
            $this->get($url)->assertOk()->assertDontSee($member->password, false)->assertDontSee($this->admin->password, false)
                ->assertDontSee('admin-confirmation')->assertDontSee($reset->token)->assertDontSee('signature=');
        }

        // Member menetapkan sandi sendiri sebelum membuka tautan verifikasi.
        $this->post('/logout');
        $password = 'sandi-baru-member';
        $this->post('/reset-password', [
            'email' => $member->email, 'token' => $reset->token, 'password' => $password, 'password_confirmation' => $password,
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
        $this->post('/login', ['email' => $member->email, 'password' => $password])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($member);
        $this->assertFalse($member->refresh()->hasVerifiedEmail());
        $this->get($verification->actionUrl)->assertRedirect();
        $this->assertTrue($member->refresh()->hasVerifiedEmail());
    }

    public function test_creation_normalizes_unique_email_and_phone_and_rejects_invalid_identity_or_privileges(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/member', ['email' => strtoupper($this->member->email), 'whatsapp' => '+62 855-5555-5555'] + $this->input)
            ->assertSessionHasErrors(['email', 'whatsapp']);
        $this->post('/admin/member', ['email' => 'rusak', 'whatsapp' => '123', 'name' => '1', 'status' => 'admin'])
            ->assertSessionHasErrors(['email', 'whatsapp', 'name', 'status']);
        $this->post('/admin/member', ['email' => 'dewi@mailinator.com'] + $this->input)->assertSessionHasErrors('email');
        $this->post('/admin/member', ['role' => 'admin', 'email_verified_at' => now(), 'amount' => 5000, 'password' => 'rahasia'] + $this->input)
            ->assertSessionHasErrors(['role', 'email_verified_at', 'amount', 'password']);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('audit_logs', 0);
        Notification::assertNothingSent();
    }

    public function test_edits_confirm_admin_password_preserve_sensitive_attributes_and_audit_before_and_after(): void
    {
        $edit = route('admin.members.edit', $this->member);
        $this->actingAs($this->admin)->get(route('admin.members.show', $this->member))->assertOk()->assertSee($edit);
        $this->get($edit)->assertOk()->assertSee($this->member->email)->assertDontSee('name="email"', false);
        $before = $this->member->only(['name', 'email', 'whatsapp', 'status']);
        $unchanged = $this->member->only(['password', 'role', 'email_verified_at', 'email']);
        $input = [
            'name' => 'Ayu Baru', 'whatsapp' => '+62 812 3456 7890', 'status' => 'frozen',
            'password' => 'admin-confirmation', 'reason' => 'Permintaan member',
        ];
        $this->from($edit)->post($edit, ['password' => 'sandi-salah'] + $input)
            ->assertSessionHasErrors('password')->assertSessionMissing('_old_input.password');
        $this->get($edit)->assertOk()->assertDontSee('sandi-salah');
        $this->post($edit, ['reason' => ''] + $input)->assertSessionHasErrors('reason');
        $this->post($edit, ['role' => 'admin', 'email' => 'lain@example.com', 'balance' => 10000] + $input)
            ->assertSessionHasErrors(['role', 'email', 'balance']);
        $this->assertSame($before, $this->member->refresh()->only(array_keys($before)));
        $this->assertDatabaseCount('audit_logs', 0);
        $this->post($edit, $input)->assertSessionHasNoErrors()->assertRedirect(route('admin.members.show', $this->member));
        $this->assertEquals($unchanged, $this->member->refresh()->only(array_keys($unchanged)));
        $after = ['name' => 'Ayu Baru', 'whatsapp' => '6281234567890', 'status' => 'frozen'] + $before;
        $this->assertEquals($after, $this->member->only(array_keys($after)));
        $audit = DB::table('audit_logs')->where('action', 'member.updated')->sole();
        $this->assertEquals($this->admin->id, $audit->actor_id);
        $this->assertEquals($this->member->id, $audit->subject_id);
        $this->assertEquals($before, json_decode($audit->before, true));
        $this->assertEquals($after + ['reason' => $input['reason']], json_decode($audit->after, true));
        $this->post($edit, ['name' => 'Ayu Lestari', 'reason' => null] + $input)->assertSessionHasNoErrors();
        $this->assertSame('Ayu Lestari', $this->member->refresh()->name);
        $this->assertDatabaseCount('balance_mutations', 0);
        Notification::assertNothingSent();
    }

    public function test_member_filters_and_separate_adjustment_still_work(): void
    {
        $this->actingAs($this->admin)->post('/admin/member', ['status' => 'frozen'] + $this->input)->assertSessionHasNoErrors();
        $member = User::whereEmail('dewi@example.com')->sole();
        $this->get('/admin/member?q=dewi&status=frozen')->assertOk()->assertSee($member->email)->assertDontSee($this->member->email);
        $this->get('/admin/member?q=dewi&status=active')->assertOk()->assertDontSee($member->email);
        $this->get('/admin/member?status=active')->assertOk()->assertSee($this->member->email)->assertDontSee($this->admin->email);
        $this->assertDatabaseMissing('balances', ['user_id' => $member->id]);
        $this->post(route('admin.members.update', $member), [
            'action' => 'adjust', 'request_id' => (string) Str::uuid(), 'password' => 'admin-confirmation', 'otp' => $this->otp($this->admin),
            'amount' => 10000, 'reason' => 'Koreksi transfer',
        ])->assertSessionHasNoErrors();
        // Saldo baru berubah setelah admin kedua menyetujui.
        $this->assertDatabaseMissing('balances', ['user_id' => $member->id]);
        $this->approvePendingAs(User::factory()->create(['role' => 'admin']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('balances', ['user_id' => $member->id, 'amount' => 10000]);
        $this->assertDatabaseHas('balance_mutations', ['user_id' => $member->id, 'balance_after' => 10000]);
    }

    public function test_edit_rejects_duplicate_phone_and_malformed_input_and_keeps_the_form_usable(): void
    {
        User::factory()->create(['whatsapp' => '6281234567890']);
        $edit = route('admin.members.edit', $this->member);
        $input = ['name' => 'Ayu Baru', 'whatsapp' => '081234567890', 'status' => 'active', 'password' => 'admin-confirmation'];
        $this->actingAs($this->admin)->from($edit)->post($edit, $input)->assertSessionHasErrors('whatsapp');
        $this->post($edit, ['status' => ['active'], 'reason' => ['uji'], 'whatsapp' => ['invalid']] + $input)
            ->assertSessionHasErrors(['status', 'reason', 'whatsapp']);
        $this->get($edit)->assertOk()->assertDontSee('admin-confirmation');
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertSame('6285555555555', $this->member->refresh()->whatsapp);
    }

    public function test_audit_failure_rolls_back_creation_and_edit_before_any_mail(): void
    {
        $failure = new RuntimeException('Pencatatan audit gagal');
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use ($failure) {
            if (str_starts_with($sql, 'insert into '.$connection->getQueryGrammar()->wrapTable('audit_logs').' ')) {
                throw $failure;
            }
        });
        $service = app(AdminMemberService::class);
        foreach ([
            fn () => $service->create($this->admin, $this->input),
            fn () => $service->update($this->admin, $this->member, $this->input),
        ] as $save) {
            try {
                $save();
                $this->fail('Perubahan tanpa audit harus dibatalkan.');
            } catch (RuntimeException $error) {
                $this->assertSame($failure, $error);
            }
        }
        $this->assertSame('6285555555555', $this->member->refresh()->whatsapp);
        $this->assertDatabaseCount('users', 2);
        Notification::assertNothingSent();
    }

    public function test_unsent_reset_is_reported_without_losing_member_or_verification(): void
    {
        Password::shouldReceive('sendResetLink')->once()->andReturn(Password::RESET_THROTTLED);
        $this->actingAs($this->admin)->post('/admin/member', $this->input)
            ->assertSessionHas('notice', fn ($message) => str_contains($message, 'pengiriman email belum lengkap'));
        $member = User::whereEmail('dewi@example.com')->sole();
        Notification::assertSentTo($member, VerifyEmail::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'member.created', 'subject_id' => $member->id]);
    }
}
