<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\AdminEntry;
use App\Services\TwoFactorGate;
use App\Services\TwoFactorService;
use App\Support\DepositActivation;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Gemini N-05: 2FA admin wajib, sekali pakai, dibatasi, tercatat, dan dapat dipulihkan dengan aman. */
class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function code(int $offset = 0, string $secret = UserFactory::OTP_SECRET): string
    {
        return app(TwoFactorService::class)->code($secret, intdiv(now()->getTimestamp(), 30) + $offset);
    }

    private function events(string $event, ?User $user = null): int
    {
        return DB::table('security_events')->where('event', $event)->when($user, fn ($query) => $query->where('user_id', $user->id))->count();
    }

    private function login(User $user, array $extra = []): TestResponse
    {
        return $this->post('/'.AdminEntry::segment(), ['email' => $user->email, 'password' => 'password', ...$extra]);
    }

    /** Sesi login biasa tanpa pembantu actingAs, yang menandai sesi sebagai lolos 2FA. */
    private function sessionWithoutCode(User $user): void
    {
        Auth::guard('web')->login($user);
    }

    // ---------------------------------------------------------------- cakupan route

    public function test_every_admin_route_carries_the_two_factor_middleware(): void
    {
        $this->get('/'); // Kernel HTTP mendaftarkan alias middleware.
        $count = 0;
        foreach (Route::getRoutes() as $route) {
            $middleware = Route::gatherRouteMiddleware($route);
            $admin = str_starts_with((string) $route->getName(), 'admin.') || str_starts_with($route->uri(), 'admin')
                || array_filter($middleware, fn ($name) => is_string($name) && str_contains($name, 'Authorize:admin'));
            if (! $admin) {
                continue;
            }
            $count++;
            $this->assertContains(RequireAdminTwoFactor::class, $middleware, $route->uri());
        }
        $this->assertGreaterThan(50, $count);
        $this->assertTrue(Gate::forUser($this->admin)->allows('admin'));
    }

    public function test_admin_without_two_factor_reaches_nothing_but_the_setup_page(): void
    {
        $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->sessionWithoutCode($admin);
        foreach ([['GET', '/dashboard'], ['GET', '/integrasi'], ['GET', '/profile'], ['PATCH', '/profile'], ['PUT', '/password']] as [$method, $uri]) {
            $this->call($method, $uri)->assertRedirect(route('two-factor.show'));
        }
        $visited = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'admin.') || $route->parameterNames()) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                Cache::flush(); // Pembatas laju per menit bukan yang diuji di sini.
                $this->call($method, '/'.$route->uri())->assertRedirect(route('two-factor.show'));
                $visited++;
            }
        }
        $this->assertGreaterThan(30, $visited);
        $this->getJson('/admin')->assertForbidden();
        $this->assertSame(0, DB::table('audit_logs')->where('actor_id', $admin->id)->count());
        $this->get(route('two-factor.show'))->assertOk()->assertSee('Kunci rahasia');
    }

    public function test_owner_can_postpone_two_factor_only_while_orders_and_deposits_are_closed(): void
    {
        config(['h2h.admin_2fa_required' => false, 'h2h.driver' => 'digiflazz', 'h2h.testing' => false,
            'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key', 'h2h.callback_secret' => null]);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->login($admin)->assertRedirect('/admin');
        foreach (['/admin', '/admin/produk', '/admin/pengaturan', '/admin/persetujuan', '/dashboard'] as $uri) {
            $this->get($uri)->assertOk();
        }
        $this->get(route('two-factor.show'))->assertOk()->assertSee('Kunci rahasia')->assertDontSee('wajib memasang 2FA');

        // Saldo dan sandi admin tetap meminta kode, sedangkan akun ini belum punya.
        $member = User::factory()->create();
        $this->post(route('admin.members.update', $member), ['action' => 'adjust', 'amount' => 100, 'reason' => 'Koreksi uji',
            'request_id' => (string) Str::uuid(), 'password' => 'password', 'otp' => '000000'])->assertSessionHasErrors();
        $this->put('/password', ['current_password' => 'password', 'password' => 'Sandi-Baru-2026', 'password_confirmation' => 'Sandi-Baru-2026',
            'otp' => '000000'])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('approval_requests')->count());
        $this->assertSame([1, 1], [$this->events('auth.two_factor_failed.proposal', $admin), $this->events('auth.two_factor_failed.account', $admin)]);

        // Setiap keadaan ini mengunci panel lagi tanpa menunggu sakelarnya diubah.
        $locked = fn () => $this->get('/admin')->assertRedirect(route('two-factor.show'));
        config(['h2h.callback_secret' => 'test-only']);
        $locked();
        config(['h2h.callback_secret' => null]);
        $this->get('/admin')->assertOk();
        DB::table('settings')->updateOrInsert(['key' => DepositActivation::SETTING], ['value' => DepositActivation::ON]);
        $locked();
        DB::table('settings')->where('key', DepositActivation::SETTING)->delete();
        foreach ([true, null, 'false', 0] as $value) {
            config(['h2h.admin_2fa_required' => $value]);
            $locked();
        }

        // Admin yang sudah memasang 2FA tetap harus melewati kodenya.
        config(['h2h.admin_2fa_required' => false]);
        $this->sessionWithoutCode($this->admin);
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_explicit_postponement_allows_panel_with_live_orders_but_does_not_grant_an_otp_proof(): void
    {
        config(['h2h.admin_2fa_required' => 'before_deposits', 'h2h.driver' => 'digiflazz', 'h2h.testing' => false,
            'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key', 'h2h.callback_secret' => 'test-only', 'h2h.tripay.live' => false]);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $this->assertTrue(\App\Services\TradingMode::transportReady());
        $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->login($admin)->assertRedirect('/admin');
        $this->withSession(['2fa.setup' => UserFactory::OTP_SECRET])->get(route('two-factor.show'))
            ->assertRedirect('/admin')->assertSessionMissing('2fa.setup')->assertSessionMissing(RequireAdminTwoFactor::SESSION_KEY);
        $this->get('/admin')->assertOk();
        $this->get('/profile')->assertOk()->assertDontSee('Aktifkan 2FA')->assertDontSee('Keamanan 2FA');
        $this->post(route('two-factor.confirm'), ['password' => 'password', 'code' => $this->code()])->assertForbidden();
        $this->assertFalse($admin->refresh()->hasTwoFactor());
        $member = User::factory()->create();
        $this->post(route('admin.members.update', $member), ['action' => 'adjust', 'amount' => 100, 'reason' => 'Koreksi uji',
            'request_id' => (string) Str::uuid(), 'password' => 'password', 'otp' => '000000'])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('approval_requests')->count());

        config(['h2h.tripay.live' => true]);
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
        config(['h2h.tripay.live' => false]);
        DB::table('settings')->updateOrInsert(['key' => DepositActivation::SETTING], ['value' => DepositActivation::ON]);
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
        DB::table('settings')->where('key', DepositActivation::SETTING)->delete();
        $this->sessionWithoutCode($this->admin);
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->sessionWithoutCode($member);
        $this->get(route('two-factor.show'))->assertOk()->assertSee('Kunci rahasia');
        $this->get('/admin')->assertForbidden();
    }

    public function test_admin_cannot_confirm_a_legacy_or_another_accounts_pending_secret(): void
    {
        $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->login($admin)->assertRedirect('/admin');
        foreach ([null, $this->admin->id] as $owner) {
            $session = ['2fa.setup' => UserFactory::OTP_SECRET, '2fa.setup_admin' => $owner];
            $this->withSession($session)->post(route('two-factor.confirm'), ['password' => 'password', 'code' => $this->code()])
                ->assertSessionHasErrors('code');
            $this->withSession($session)->get(route('two-factor.show'))->assertOk()->assertDontSee(UserFactory::OTP_SECRET);
            $this->assertSame($admin->id, session('2fa.setup_admin'));
            $this->assertFalse($admin->refresh()->hasTwoFactor());
        }
    }

    public function test_first_admin_does_not_require_trading_and_subsequent_admin_needs_a_fresh_code(): void
    {
        $this->admin->forceFill(['role' => 'member'])->save();
        DB::table('settings')->where('key', 'trading_mode')->delete();
        $create = fn ($email) => $this->artisan('sakustok:admin:create')
            ->expectsQuestion('Nama admin', 'Penguji')
            ->expectsQuestion('Email admin', $email)
            ->expectsQuestion('Kata sandi admin baru (14–72 byte)', 'test-only-password')
            ->expectsQuestion('Ulangi kata sandi', 'test-only-password')
            ->expectsConfirmation('Anda sudah memverifikasi kepemilikan email dan menyetujui pembuatan admin?', 'yes');
        $create('first@example.test')->assertSuccessful();
        $first = User::where('role', 'admin')->sole();
        $this->assertFalse($first->hasTwoFactor());
        $first->forceFill(['two_factor_secret' => UserFactory::OTP_SECRET, 'two_factor_confirmed_at' => now()])->save();
        $add = fn ($email) => $create($email)->expectsQuestion('Email admin pemberi izin', $first->email)
            ->expectsQuestion('Kode autentikator admin', $this->code());
        $add('second@example.test')->assertSuccessful();
        $create('third@example.test')->expectsQuestion('Email admin pemberi izin', $first->email)->assertFailed();
        $this->assertNull(DB::table('audit_logs')->where('action', 'admin.provisioned')->oldest('id')->value('actor_id'));
        $this->assertDatabaseMissing('users', ['email' => 'third@example.test']);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'admin.provisioned')->count());
    }

    private function provision(string $approver, ?int $actor = null)
    {
        return $this->artisan('sakustok:admin:create', $actor ? ['--actor' => $actor] : [])
            ->expectsQuestion('Nama admin', 'Penguji')
            ->expectsQuestion('Email admin', 'next@example.test')
            ->expectsQuestion('Kata sandi admin baru (14–72 byte)', 'test-only-password')
            ->expectsQuestion('Ulangi kata sandi', 'test-only-password')
            ->expectsConfirmation('Anda sudah memverifikasi kepemilikan email dan menyetujui pembuatan admin?', 'yes')
            ->expectsQuestion('Email admin pemberi izin', $approver);
    }

    public function test_provision_normalizes_and_validates_independent_approvers(): void
    {
        $maker = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create();
        $frozen = User::factory()->create(['role' => 'admin', 'status' => 'frozen']);
        $unenrolled = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        foreach (['unknown@example.test', 'invalid', $member->email, $frozen->email, $unenrolled->email, 'next@example.test'] as $address) {
            $this->provision($address, $maker->id)
                ->expectsOutput('Gunakan email admin pemberi izin yang berbeda, aktif, terverifikasi dan memakai 2FA.')->assertFailed();
        }
        $this->provision($maker->email, $maker->id)->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'next@example.test']);
        $this->provision(strtoupper($this->admin->email), $maker->id)
            ->expectsQuestion('Kode autentikator pengaju', $this->code())
            ->expectsQuestion('Kode autentikator admin', 'invalid-otp')->assertFailed();
        $this->assertNull($maker->refresh()->two_factor_last_step);
        $this->provision('  '.strtoupper($this->admin->email).'  ', $maker->id)
            ->expectsQuestion('Kode autentikator pengaju', $this->code())
            ->expectsQuestion('Kode autentikator admin', $this->code())->assertSuccessful();
        $row = DB::table('audit_logs')->where('action', 'admin.provisioned')->sole();
        $data = json_decode($row->after, true);
        $this->assertSame([$maker->id, $this->admin->id, $this->admin->id], [$data['maker_id'], $data['approver_id'], $row->actor_id]);
        $this->assertSame(getmypid(), $data['process']['pid']);
        $this->assertArrayNotHasKey('operator', $data);
        $this->assertNotNull($maker->refresh()->two_factor_last_step);
        $this->assertNotNull($this->admin->refresh()->two_factor_last_step);
        $this->assertSame(1, $this->events('auth.two_factor_failed.provision', $this->admin));
        $this->assertStringNotContainsString('test-only-password', $row->after);
    }

    public function test_admin_email_change_needs_current_password_and_totp(): void
    {
        $this->actingAs($this->admin);
        $input = ['name' => 'Admin', 'email' => 'other@example.test', 'whatsapp' => '081234567897'];
        $this->patch('/profile', $input)->assertSessionHasErrors('current_password');
        $input['current_password'] = 'password';
        $this->patch('/profile', $input)->assertSessionHasErrors('otp');
        $this->assertNotSame($input['email'], $this->admin->refresh()->email);
        $this->patch('/profile', $input + ['otp' => $this->code()])->assertSessionHas('status', 'profile-updated');
        $this->assertSame($input['email'], $this->admin->refresh()->email);
        $this->assertFalse($this->admin->hasVerifiedEmail());
    }

    public function test_password_needs_a_fresh_step_and_recovery_does_not_disable_admin_two_factor(): void
    {
        $this->actingAs($this->admin);
        $input = ['current_password' => 'password', 'password' => 'another-Strong1!', 'password_confirmation' => 'another-Strong1!'];
        $this->put('/password', $input)->assertSessionHasErrors('otp');
        $this->admin->forceFill(['two_factor_recovery_codes' => [hash('sha256', 'RECOVERY')]])->save();
        $this->delete(route('two-factor.destroy'), ['password' => 'password', 'code' => 'RECOVERY'])->assertSessionHasErrors('code');
        $this->assertTrue($this->admin->refresh()->hasTwoFactor());
        $this->put('/password', $input + ['otp' => $this->code()])->assertSessionHas('status', 'password-updated');
    }

    public function test_session_that_never_passed_a_code_is_logged_out(): void
    {
        // Misalnya sesi dari cookie "ingat saya", atau sesi yang dibuat sebelum 2FA wajib.
        $this->sessionWithoutCode($this->admin);
        $this->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
        // Bukti sesi terikat ke akun dan aktivasi 2FA ini, bukan nilai apa pun yang terisi.
        $this->sessionWithoutCode($this->admin);
        $this->withSession([RequireAdminTwoFactor::SESSION_KEY => true])->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_member_pages_do_not_require_two_factor(): void
    {
        $this->sessionWithoutCode(User::factory()->create(['role' => 'member']));
        $this->get('/dashboard')->assertOk();
        $this->get('/admin')->assertForbidden();
    }

    // ---------------------------------------------------------------- aktivasi

    public function test_new_admin_sets_up_two_factor_and_only_then_opens_the_panel(): void
    {
        $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin']);
        $this->login($admin)->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
        $this->get(route('two-factor.show'))->assertOk();
        $secret = session('2fa.setup');
        $setup = fn (array $input) => $this->post(route('two-factor.confirm'), $input);
        // Kata sandi wajib: sesi yang dibajak tidak dapat memasang autentikator lain.
        $setup(['code' => $this->code(0, $secret)])->assertSessionHasErrors('password');
        $setup(['code' => $this->code(0, $secret), 'password' => 'salah'])->assertSessionHasErrors('password');
        $setup(['code' => '000000', 'password' => 'password'])->assertSessionHasErrors('code');
        $this->assertFalse($admin->refresh()->hasTwoFactor());

        $code = $this->code(0, $secret);
        $response = $setup(['code' => $code, 'password' => 'password'])->assertOk()->assertSessionMissing('recovery_codes');
        $codes = $response->viewData('codes');
        $response->assertSee($codes[0]);
        $this->get(route('two-factor.show'))->assertDontSee($codes[0]);
        $this->assertCount(8, $codes);
        Auth::forgetGuards(); // Permintaan berikutnya memuat ulang akun, seperti di produksi.
        $this->get('/admin')->assertOk();
        // Kode pemulihan disimpan sebagai hash saja.
        $this->assertSame(array_map(fn ($item) => hash('sha256', $item), $codes), $admin->refresh()->two_factor_recovery_codes);
        $this->assertSame([1, 1], [$this->events('auth.two_factor_enabled', $admin),
            DB::table('audit_logs')->where('action', 'account.two_factor_enabled')->where('actor_id', $admin->id)->count()]);

        // Kode aktivasi langsung terpakai.
        $this->post('/logout');
        $this->login($admin)->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    // ---------------------------------------------------------------- kode sekali pakai

    public function test_login_code_cannot_be_replayed_for_another_login_or_an_approval(): void
    {
        $this->freezeTime();
        $code = $this->code();
        $this->login($this->admin)->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/admin');
        $this->get('/admin')->assertOk();
        $this->assertSame(intdiv(now()->getTimestamp(), 30), (int) $this->admin->refresh()->two_factor_last_step);

        // Pengajuan memakai kode yang sama.
        $member = User::factory()->create();
        $this->post(route('admin.members.update', $member), ['action' => 'adjust', 'amount' => 100, 'reason' => 'Koreksi uji',
            'request_id' => (string) Str::uuid(), 'password' => 'password', 'otp' => $code])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('approval_requests')->count());
        $this->assertSame(1, $this->events('auth.two_factor_failed.proposal', $this->admin));

        // Masuk kedua dengan kode yang sama, lalu dengan langkah sebelumnya yang masih dalam toleransi.
        $this->post('/logout');
        foreach ([$code, $this->code(-1)] as $old) {
            $this->login($this->admin)->assertRedirect('/two-factor-challenge');
            $this->post('/two-factor-challenge', ['code' => $old])->assertSessionHasErrors('code');
            $this->assertGuest();
        }
        $this->assertSame(2, $this->events('auth.two_factor_failed.login', $this->admin));
        $this->travel(30)->seconds();
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/admin');
    }

    public function test_wrong_codes_are_limited_per_account_and_recorded(): void
    {
        $this->login($this->admin);
        for ($i = 0; $i < TwoFactorGate::MAX_PER_ACCOUNT; $i++) {
            $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        }
        // Kode yang benar pun ditolak sampai jeda selesai.
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame([5, 1], [$this->events('auth.two_factor_failed.login', $this->admin), $this->events('auth.two_factor_limited', $this->admin)]);
        // Admin lain dari IP yang sama belum terhalang oleh batas per akun.
        app(TwoFactorGate::class)->ensureNotLimited(User::factory()->create(['role' => 'admin'])->id);
        $this->travel(301)->seconds();
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/admin');
    }

    public function test_wrong_codes_are_limited_per_ip_across_accounts(): void
    {
        $gate = app(TwoFactorGate::class);
        $others = User::factory()->count(5)->create();
        for ($i = 0; $i < TwoFactorGate::MAX_PER_IP; $i++) {
            $gate->failed($others[$i % 5]->id, 'login');
        }
        $this->login($this->admin);
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame(1, $this->events('auth.two_factor_limited', $this->admin));
    }

    // ---------------------------------------------------------------- pemulihan

    public function test_recovery_code_logs_in_once_and_never_approves(): void
    {
        $codes = app(TwoFactorService::class)->recoveryCodes(2);
        $this->admin->forceFill(['two_factor_recovery_codes' => array_map(fn ($code) => hash('sha256', $code), $codes)])->save();
        $this->login($this->admin);
        $this->post('/two-factor-challenge', ['code' => $codes[0]])->assertRedirect('/admin');
        $this->assertCount(1, $this->admin->refresh()->two_factor_recovery_codes);
        $this->assertSame(1, $this->events('auth.two_factor_recovery_used', $this->admin));
        // Kode pemulihan tidak dapat menggantikan kode autentikator untuk tindakan finansial.
        $member = User::factory()->create();
        $this->post(route('admin.members.update', $member), ['action' => 'adjust', 'amount' => 100, 'reason' => 'Koreksi uji',
            'request_id' => (string) Str::uuid(), 'password' => 'password', 'otp' => substr($codes[1], 0, 10)])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('approval_requests')->count());
        $this->post('/logout');
        $this->login($this->admin);
        $this->post('/two-factor-challenge', ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_admin_disables_two_factor_only_with_a_code_and_loses_the_panel(): void
    {
        $this->actingAs($this->admin);
        $this->delete(route('two-factor.destroy'), ['password' => 'password'])->assertSessionHasErrors('code');
        $this->delete(route('two-factor.destroy'), ['password' => 'password', 'code' => '000000'])->assertSessionHasErrors('code');
        $this->assertTrue($this->admin->refresh()->hasTwoFactor());
        $this->delete(route('two-factor.destroy'), ['password' => 'password', 'code' => $this->code()])->assertSessionHasNoErrors();
        $this->assertFalse($this->admin->refresh()->hasTwoFactor());
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'account.two_factor_disabled')->count());
    }

    public function test_admin_reenrollment_in_the_same_second_invalidates_the_old_proof(): void
    {
        $this->freezeSecond();
        $this->admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->actingAs($this->admin);
        $oldProof = RequireAdminTwoFactor::proof($this->admin);
        $this->delete(route('two-factor.destroy'), ['password' => 'password', 'code' => $this->code()])->assertSessionHasNoErrors();
        $this->assertFalse($this->admin->refresh()->hasTwoFactor());
        $this->get(route('two-factor.show'))->assertOk();
        $this->post(route('two-factor.confirm'), ['password' => 'password', 'code' => $this->code(0, session('2fa.setup'))])->assertOk();
        $this->assertNotSame($oldProof, RequireAdminTwoFactor::proof($this->admin->refresh()));
        $this->withSession([RequireAdminTwoFactor::SESSION_KEY => $oldProof])->get('/admin')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_lost_authenticator_is_reset_only_with_another_admins_code(): void
    {
        $approver = User::factory()->create(['role' => 'admin']);
        $ask = 'Kode autentikator admin yang menyetujui';
        $command = fn (string $by, string $reason = 'Ponsel admin hilang') => $this->artisan('admin:2fa-reset', [
            'email' => $this->admin->email, '--approver' => $by, '--reason' => $reason]);
        // Diri sendiri, tanpa penyetuju, tanpa alasan, member, atau kode salah.
        $member = User::factory()->create();
        foreach ([[$this->admin->email], [''], [$member->email], [$approver->email, 'x']] as $arguments) {
            $command(...$arguments)->assertFailed();
        }
        $command($approver->email)->expectsQuestion($ask, '000000')->assertFailed();
        $this->assertTrue($this->admin->refresh()->hasTwoFactor());
        $this->assertSame(1, $this->events('auth.two_factor_failed.reset', $approver));

        $command($approver->email)->expectsQuestion($ask, $this->code())->assertSuccessful();
        $this->assertFalse($this->admin->refresh()->hasTwoFactor());
        $audit = DB::table('audit_logs')->where('action', 'account.two_factor_reset')->sole();
        $this->assertSame([$approver->id, $this->admin->id], [(int) $audit->actor_id, (int) $audit->subject_id]);
        $this->assertSame(1, $this->events('auth.two_factor_reset', $this->admin));
        // Bukan jalan pintas: panel tetap terkunci sampai autentikator baru dipasang.
        $this->sessionWithoutCode($this->admin);
        $this->get('/admin')->assertRedirect(route('two-factor.show'));
    }
}
