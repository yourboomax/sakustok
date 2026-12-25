<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\AdminEntry;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_form_and_role_bound_credentials(): void
    {
        $path = '/'.AdminEntry::segment();
        $this->get('/login')->assertOk()->assertDontSee(AdminEntry::segment());
        $this->get($path)->assertOk()->assertSee('Masuk sebagai administrator')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee(AdminEntry::segment());
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'member']);
        foreach ([['/login', $admin], [$path, $member]] as [$url, $user]) {
            $this->post($url, ['email' => $user->email, 'password' => 'password', 'role' => $user->role])
                ->assertSessionHasErrors(['email' => trans('auth.failed')]);
            $this->assertGuest();
        }
        $this->withSession(['url.intended' => '/dashboard'])->post($path, [
            'email' => $admin->email, 'password' => 'password',
        ])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => $this->otp($admin)])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_private_entry_and_signed_in_pages_forbid_shared_caches(): void
    {
        $path = '/'.AdminEntry::segment();
        foreach (['/login', '/register', '/forgot-password', $path] as $url) {
            $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('X-LiteSpeed-Cache-Control', 'no-cache');
        }
        $member = User::factory()->create(['role' => 'member']);
        foreach (['/dashboard', '/'] as $url) {
            $this->actingAs($member)->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('X-LiteSpeed-Cache-Control', 'no-cache');
        }
    }

    public function test_guests_and_rotated_paths_are_hidden(): void
    {
        $old = '/'.AdminEntry::segment();
        config(['auth.entry_rotation' => bin2hex(random_bytes(16))]);
        foreach (['/admin', '/admin/monitoring', $old] as $path) {
            $this->get($path)->assertNotFound()->assertHeaderMissing('Location');
        }
        $this->post($old)->assertNotFound();
        $this->get('/'.AdminEntry::segment())->assertOk();
    }

    public function test_admin_requires_totp_or_single_use_recovery(): void
    {
        $service = app(TwoFactorService::class);
        $secret = $service->base32Encode(random_bytes(20));
        $admin = User::factory()->create([
            'role' => 'admin', 'two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => [hash('sha256', 'RECOVERY')],
        ]);
        foreach (['RECOVERY', $service->code($secret, intdiv(time(), 30))] as $code) {
            $this->post('/'.AdminEntry::segment(), ['email' => $admin->email, 'password' => 'password'])
                ->assertRedirect('/two-factor-challenge');
            $this->assertGuest();
            $this->get('/admin')->assertNotFound();
            if ($code !== 'RECOVERY') {
                $this->post('/two-factor-challenge', ['code' => 'RECOVERY'])->assertSessionHasErrors('code');
                $this->assertGuest();
            }
            $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/admin');
            $this->assertAuthenticatedAs($admin);
            $this->post('/logout');
        }
    }

    public function test_limits_and_public_reset_cannot_bypass_private_entry(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'admin']);
        $email = $user->email;
        $this->post('/forgot-password', compact('email'))->assertSessionHas('status');
        Notification::assertNothingSent();
        $this->post('/reset-password', [
            'token' => Password::createToken($user), 'email' => $email,
            'password' => 'changed123', 'password_confirmation' => 'changed123',
        ])->assertSessionHasErrors('email');
        $this->assertSame($user->password, $user->fresh()->password);
        $path = '/'.AdminEntry::segment();
        for ($i = 0; $i < 5; $i++) {
            $this->post($path, ['email' => $email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post($path, ['email' => $email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_private_command_across_restarts_and_caches(): void
    {
        // Laravel resolves drive-letter cache paths relative to the project on Windows.
        $relative = 'bootstrap/cache/entry-'.bin2hex(random_bytes(8));
        $dir = base_path($relative);
        mkdir($dir, 0700);
        $env = [
            'APP_CONFIG_CACHE' => $relative.'/config.php', 'APP_ROUTES_CACHE' => $relative.'/routes.php',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'ADMIN_ENTRY_ROTATION' => '',
        ];
        $run = function (string $command) use (&$env): string {
            $process = new Process([PHP_BINARY, 'artisan', $command], base_path(), $env);
            $this->assertSame(0, $process->run(), $command);

            return trim($process->getOutput());
        };
        try {
            $first = $run('admin:alamat');
            $this->assertTrue((bool) preg_match('~/[a-f0-9]{64}$~', $first));
            $run('config:cache');
            $run('route:cache');
            $this->assertTrue($first === $run('admin:alamat'));
            $env['ADMIN_ENTRY_ROTATION'] = bin2hex(random_bytes(16));
            $run('config:cache');
            $second = $run('admin:alamat');
            $this->assertTrue($first !== $second && $second === $run('admin:alamat'));
        } finally {
            foreach (glob($dir.'/*.php') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
