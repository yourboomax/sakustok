<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\User;
use App\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiKeyManagementUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_state_shows_sandbox_and_production_cards_with_production_warning(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Development')
            ->assertSee('Production')
            ->assertSee('Belum dibuat')
            ->assertSee('Belum ada kredensial Development.')
            ->assertSee('Belum ada kredensial Production.')
            ->assertSee('Perhatian Production:')
            ->assertSee('Buat API key Development', false)
            ->assertSee('Buat API key Production', false)
            ->assertSee('DEV-TIMEOUT')
            ->assertSee('Koneksi terputus, tetap pending')
            ->assertDontSee('data-sensitive', false)
            ->assertDontSee('x-data="copyField"', false);

        $this->assertNoInlineScriptsOrHandlers($response->getContent());
    }

    public function test_active_credentials_display_status_prefix_wib_timestamps_and_separate_revoke_modals(): void
    {
        $user = User::factory()->create();
        $service = app(CredentialService::class);
        $sandboxIssued = $service->issue($user, 'sandbox', [], 'https://example.com/sandbox-hook');
        $prodIssued = $service->issue($user, 'production', ['203.0.113.10', '198.51.100.20'], 'https://example.com/prod-hook');

        $usedAtUtc = Carbon::create(2026, 12, 20, 3, 15, 0, 'UTC');
        DB::table('api_credentials')->where('user_id', $user->id)->where('mode', 'production')
            ->update(['last_used_at' => $usedAtUtc]);

        $sandbox = ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail();
        $production = ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail();

        $response = $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertSee('Aktif')
            ->assertSee($sandbox->api_key_prefix.'••••••••')
            ->assertSee($production->api_key_prefix.'••••••••')
            ->assertSee('Belum pernah digunakan')
            ->assertSee('20 Dec 2026, 10:15 WIB')
            ->assertSee('https://example.com/sandbox-hook')
            ->assertSee('https://example.com/prod-hook')
            ->assertSee('203.0.113.10, 198.51.100.20')
            ->assertSee('Cabut API key Development')
            ->assertSee('Cabut API key Production')
            ->assertSee('action="'.route('credentials.destroy', ['mode' => 'sandbox']).'"', false)
            ->assertSee('action="'.route('credentials.destroy', ['mode' => 'production']).'"', false)
            ->assertSee('name="_method" value="DELETE"', false)
            ->assertSee('name="_token"', false)
            ->assertDontSee($sandboxIssued['key'])
            ->assertDontSee($sandboxIssued['secret'])
            ->assertDontSee($prodIssued['key'])
            ->assertDontSee($prodIssued['secret'])
            ->assertDontSee('data-sensitive', false);

        $this->assertNoInlineScriptsOrHandlers($response->getContent());
    }

    public function test_issued_credentials_render_csp_safe_copy_buttons_once_and_never_store_in_browser(): void
    {
        $user = User::factory()->create();

        $postResponse = $this->actingAs($user)
            ->post('/integrasi', ['password' => 'password', 'mode' => 'sandbox'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Simpan secret sekarang')
            ->assertSee('x-data="copyField"', false)
            ->assertSee('x-ref="value"', false)
            ->assertSee('aria-label="Salin API key"', false)
            ->assertSee('aria-label="Salin Secret"', false);

        $issued = $postResponse->viewData('issued');
        $html = $postResponse->getContent();
        $this->assertStringContainsString($issued['key'], $html);
        $this->assertStringContainsString($issued['secret'], $html);
        $this->assertStringNotContainsString('copyField(\'', $html);
        $this->assertNoInlineScriptsOrHandlers($html);

        $csp = $postResponse->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src 'self' 'unsafe-eval' https:\/\/challenges\.cloudflare\.com;/", $csp);

        // Reload tidak menampilkan secret atau tombol copy lagi.
        $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertDontSee('data-sensitive', false)
            ->assertDontSee('x-data="copyField"', false)
            ->assertDontSee($issued['key'])
            ->assertDontSee($issued['secret']);

        // Pastikan bundle sumber JS tidak menyimpan kredensial ke storage/cookie/console.
        $jsSource = file_get_contents(resource_path('js/app.js'));
        foreach (['localStorage', 'sessionStorage', 'document.cookie', 'console.log'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $jsSource);
        }
        $this->assertStringContainsString('navigator.clipboard', $jsSource);
    }

    public function test_revoked_credential_shows_revoked_badge_timestamp_reissue_note_and_hides_revoke_modal(): void
    {
        $user = User::factory()->create();
        $service = app(CredentialService::class);
        $oldIssued = $service->issue($user, 'sandbox', [], null);
        $revokedAtUtc = Carbon::create(2026, 12, 20, 4, 30, 0, 'UTC');
        $this->travelTo($revokedAtUtc);
        $service->revoke($user, 'sandbox', 'Rotasi terjadwal');

        $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertSee('Dicabut')
            ->assertSee('20 Dec 2026, 11:30 WIB')
            ->assertSee('Rotasi terjadwal')
            ->assertSee('API key lama tidak dapat dipulihkan')
            ->assertSee('Buat ulang API key Development', false)
            ->assertDontSee('Cabut API key Development')
            ->assertDontSee('action="'.route('credentials.destroy', ['mode' => 'sandbox']).'"', false)
            ->assertDontSee('x-data="copyField"', false)
            ->assertDontSee($oldIssued['key'])
            ->assertDontSee($oldIssued['secret']);

        // Reissue mengaktifkan kembali kredensial baru dan mereset status revocation.
        $newIssued = $this->actingAs($user)
            ->post('/integrasi', ['password' => 'password', 'mode' => 'sandbox'])
            ->assertOk()
            ->viewData('issued');

        $this->assertNotSame($oldIssued['key'], $newIssued['key']);

        $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertSee('Aktif')
            ->assertSee('Belum pernah digunakan')
            ->assertSee('Cabut API key Development')
            ->assertDontSee('Rotasi terjadwal')
            ->assertDontSee($oldIssued['key'])
            ->assertDontSee($newIssued['key']);
    }

    public function test_revoke_validation_error_reopens_only_matching_mode_modal_and_modes_stay_isolated(): void
    {
        $user = User::factory()->create();
        $service = app(CredentialService::class);
        $service->issue($user, 'sandbox', [], null);
        $service->issue($user, 'production', ['203.0.113.10'], null);

        $this->actingAs($user)->from('/integrasi')
            ->followingRedirects()
            ->delete('/integrasi/production', ['password' => 'salah'])
            ->assertOk()
            ->assertSee('Konfirmasi kata sandi akun Anda.')
            ->assertSee('Cabut API key Production?')
            ->assertSee('show: true', false);

        // Revoke sandbox tidak memengaruhi production.
        $this->actingAs($user)
            ->delete('/integrasi/sandbox', ['password' => 'password'])
            ->assertRedirect(route('credentials.index'))
            ->assertSessionHas('status', 'API key Development telah dicabut.');

        $this->assertTrue(ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail()->isRevoked());
        $this->assertTrue(ApiCredential::where('user_id', $user->id)->where('mode', 'production')->firstOrFail()->isActive());
    }

    public function test_frozen_account_sees_read_only_notice_and_can_still_access_revoke_modal(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        app(CredentialService::class)->issue($user, 'production', ['203.0.113.10'], null);
        $user->forceFill(['status' => 'frozen'])->save();

        $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertSee('Akun sedang dibatasi (read-only).')
            ->assertSee('Cabut API key Production')
            ->assertSee('action="'.route('credentials.destroy', ['mode' => 'production']).'"', false);
    }

    public function test_logs_and_webhook_deliveries_render_in_wib_and_timeout_does_not_revoke_key(): void
    {
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'sandbox', [], 'https://example.com/hook');
        $utcTime = Carbon::create(2026, 12, 20, 2, 5, 0, 'UTC');

        DB::table('api_logs')->insert([
            'user_id' => $user->id,
            'method' => 'GET',
            'path' => 'api/v1/balance',
            'ip' => '127.0.0.1',
            'status_code' => 200,
            'request' => json_encode(['mode' => 'sandbox', 'bytes' => 0]),
            'response' => json_encode(['code' => '00', 'trx_id' => null]),
            'duration_ms' => 12,
            'created_at' => $utcTime,
        ]);

        $this->actingAs($user)->get('/integrasi')
            ->assertOk()
            ->assertSee('DEV-TIMEOUT')
            ->assertSee('Koneksi terputus, tetap pending')
            ->assertSee('20 Dec 2026, 09:05 WIB')
            ->assertDontSee('Dicabut');

        $this->assertTrue(ApiCredential::where('user_id', $user->id)->where('mode', 'sandbox')->firstOrFail()->isActive());
    }

    private function assertNoInlineScriptsOrHandlers(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>|\son(click|submit|load|change|input)=/i', $html);
    }
}
