<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $overrides = []): array
    {
        return [
            'name' => 'Test User', 'email' => 'test@example.com', 'whatsapp' => '0812-3456-7890',
            'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1', ...$overrides,
        ];
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get('/register')->assertOk()->assertSee('Nomor WhatsApp')->assertSee('Ketentuan Layanan');
    }

    public function test_registration_discloses_whatsapp_collection_before_consent_and_links_the_privacy_notice(): void
    {
        $this->get('/register')->assertOk()->assertSeeInOrder(['Nomor WhatsApp', 'wajib dan hanya bisa dipakai untuk satu akun',
            'admin', 'verifikasi melalui email', 'Saya menyetujui', 'Kebijakan Privasi'])
            ->assertSee('aria-describedby="whatsapp-help"', false)->assertSee(route('company.page', 'privasi'));
        $this->get('/privasi')->assertOk()->assertSee('Nomor WhatsApp')->assertSee('628')
            ->assertSee('mencegah penggunaan nomor yang sama')->assertSee('riwayat audit')
            ->assertSee('profil')->assertSee('melalui email')->assertSee('OTP WhatsApp');
        $this->post('/register', $this->form(['whatsapp' => '']))->assertSessionHasErrors('whatsapp');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', $this->form());

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $user = User::firstOrFail();
        $this->assertSame('6281234567890', $user->whatsapp);
        $this->assertNotNull($user->terms_accepted_at);
    }

    public function test_registration_rejects_disposable_email_duplicate_phone_and_missing_terms(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->post('/register', $this->form(['email' => 'spam@mailinator.com']))->assertSessionHasErrors('email');
        $this->post('/register', $this->form(['terms' => null]))->assertSessionHasErrors('terms');
        $this->post('/register', $this->form(['whatsapp' => '12345']))->assertSessionHasErrors('whatsapp');
        $this->post('/register', $this->form(['name' => '<script>']))->assertSessionHasErrors('name');
        $this->assertGuest();
        $this->post('/register', $this->form())->assertRedirect();
        auth()->logout();
        $this->post('/register', $this->form(['email' => 'other@example.com', 'whatsapp' => '+62 812 3456 7890']))
            ->assertSessionHasErrors(['whatsapp' => 'Nomor WhatsApp ini sudah terdaftar.']);
        $this->assertSame(1, User::count());
    }
}
