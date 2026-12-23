<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BotGuard;
use App\Services\FraudMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['security.bot_guard' => true]);
    }

    private function form(string $form, array $fields = []): array
    {
        return [BotGuard::TOKEN => app(BotGuard::class)->token($form), ...$fields];
    }

    private function register(array $overrides = []): array
    {
        return $this->form('register', ['name' => 'Reseller Baru', 'email' => 'baru@example.com', 'whatsapp' => '081234567890',
            'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1', ...$overrides]);
    }

    public function test_honeypot_fast_submit_and_forged_tokens_are_blocked_and_logged(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->post('/register', [...$this->register(), BotGuard::HONEYPOT => 'http://spam.example'])->assertSessionHasErrors('bot');
        $this->post('/register', $this->register())->assertSessionHasErrors('bot');
        $this->post('/register', [...$this->register(), BotGuard::TOKEN => 'palsu'])->assertSessionHasErrors('bot');
        $this->travel(5)->seconds();
        $this->post('/register', [...$this->register(), BotGuard::TOKEN => app(BotGuard::class)->token('login')])->assertSessionHasErrors('bot');
        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->assertSame(4, DB::table('security_events')->where('event', 'bot.blocked')->count());
        DB::table('security_events')->insert(['event' => 'bot.blocked', 'ip' => '127.0.0.1', 'http_status' => 422, 'created_at' => now()]);
        app(FraudMonitor::class)->scan();
        $this->assertDatabaseHas('fraud_alerts', ['rule' => 'bot', 'ip' => '127.0.0.1']);
    }

    public function test_human_paced_forms_pass_and_expired_forms_are_refused(): void
    {
        $fields = $this->register();
        $this->travel(4)->seconds();
        $this->post('/register', $fields)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticated();
        auth()->logout();
        $login = $this->form('login', ['email' => 'baru@example.com', 'password' => 'password']);
        $this->travel(3)->hours();
        $this->post('/login', $login)->assertSessionHasErrors('bot');
        $this->assertGuest();
    }

    public function test_turnstile_is_required_when_configured(): void
    {
        config(['security.turnstile.site_key' => 'site-test', 'security.turnstile.secret' => 'secret-test']);
        $this->get('/register')->assertOk()->assertSee('data-sitekey="site-test"', false)
            ->assertSee('https://challenges.cloudflare.com/turnstile/v0/api.js', false);
        Http::fake(['https://challenges.cloudflare.com/*' => Http::sequence()
            ->push(['success' => false])->push(['success' => true])]);
        $fields = $this->register();
        $this->travel(4)->seconds();
        $this->post('/register', [...$fields, 'cf-turnstile-response' => 'token-bot'])->assertSessionHasErrors('bot');
        $this->post('/register', [...$fields, 'cf-turnstile-response' => 'token-ok'])->assertRedirect();
        $this->assertAuthenticated();
        Http::assertSent(fn (Request $request) => $request['secret'] === 'secret-test' && $request['response'] === 'token-ok');
    }

    public function test_register_and_login_are_rate_limited_per_ip(): void
    {
        config(['security.bot_guard' => false]);
        foreach (range(1, 5) as $i) {
            $this->post('/register', $this->register(['email' => "a$i@example.com", 'whatsapp' => '08123456789'.$i]));
            auth()->logout();
        }
        $this->post('/register', $this->register(['email' => 'a6@example.com', 'whatsapp' => '081234567896']))->assertStatus(429);
        foreach (range(1, 20) as $i) {
            $this->post('/login', ['email' => "x$i@example.com", 'password' => 'salah']);
        }
        $this->post('/login', ['email' => 'x21@example.com', 'password' => 'salah'])->assertStatus(429);
    }

    public function test_password_reset_does_not_reveal_registered_emails_and_messages_are_indonesian(): void
    {
        config(['security.bot_guard' => false]);
        $unknown = $this->post('/forgot-password', ['email' => 'tidak-ada@example.com']);
        $unknown->assertSessionHasNoErrors()->assertSessionHas('status', 'Jika email terdaftar, periksa kotak masuk dan folder spam untuk tautan atur ulang kata sandi. Bila belum ada, tunggu sebentar lalu coba lagi.');
        $this->post('/login', ['email' => 'tidak-ada@example.com', 'password' => 'salah'])
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi tidak sesuai.']);
    }

    public function test_security_headers_and_csp_block_inline_scripts(): void
    {
        $response = $this->get('/login')->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString("'unsafe-inline' https://challenges", $csp);
        $this->assertMatchesRegularExpression("/script-src 'self' 'unsafe-eval' https:\/\/challenges\.cloudflare\.com;/", $csp);
        foreach (['/', '/login', '/register', '/forgot-password', '/kontak', '/produk', '/docs'] as $page) {
            $content = $this->get($page)->getContent();
            // application/ld+json adalah blok data schema.org yang tidak dieksekusi browser, jadi dikecualikan.
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)(?![^>]*application\/ld\+json)[^>]*>|\son(click|submit|load)=/i', $content, $page);
        }
    }

    public function test_json_ld_data_blocks_are_escaped_and_never_executable(): void
    {
        foreach (['/', '/faq', '/tentang'] as $page) {
            $content = $this->get($page)->getContent();
            preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $content, $matches);
            $this->assertNotEmpty($matches[1], $page);
            foreach ($matches[1] as $json) {
                $this->assertStringNotContainsString('<', $json);
                $this->assertIsArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
            }
        }
    }
}
