<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_pages_footer_and_navigation(): void
    {
        foreach (['/', '/tentang', '/faq', '/produk', '/testimoni', '/kontak', '/ketentuan', '/privasi'] as $url) {
            $this->get($url)->assertOk()->assertSee('Dokumentasi API')->assertSee('Hubungi kami')->assertSee('Kabar produk dan pembaruan API')
                ->assertDontSee('ikon-lanjut')->assertDontSee('→')->assertDontSee('↗')->assertDontSee('vip-reseller.co.id')
                ->assertDontSee('Panel member', false)->assertDontSee('Kontak Admin');
        }
    }

    public function test_contact_newsletter_and_moderation(): void
    {
        $this->post('/kontak', ['name' => 'Uji', 'email' => 'uji@example.test', 'message' => 'Periksa pesanan saya'])->assertSessionHas('contact_sent');
        $this->assertDatabaseCount('contact_messages', 1);
        $this->post('/newsletter', ['newsletter_email' => 'uji@example.test'])->assertSessionHas('subscribed');
        $this->post('/newsletter', ['newsletter_email' => 'Uji@example.test'])->assertSessionHas('subscribed');
        $this->assertDatabaseCount('newsletter_subscribers', 1);
        $this->actingAs(User::factory()->create()->refresh())->post('/testimoni', ['display_name' => 'Konter Uji', 'quote' => 'Pesanan simulasi selesai', 'consent' => '1'])->assertSessionHas('testimonial_sent');
        $this->get('/')->assertDontSee('Pesanan simulasi selesai')->assertDontSee('Periksa pesanan saya');
    }
}
