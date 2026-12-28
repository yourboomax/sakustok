<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Seo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberGuidesTest extends TestCase
{
    use RefreshDatabase;

    public function test_guides_preserve_member_navigation_and_public_pages_remain_public(): void
    {
        $this->withoutVite();
        foreach (['ketentuan', 'faq', 'kontak', 'cara-kerja', 'status', 'api', 'api/social'] as $path) {
            $this->get('/panduan/'.$path)->assertRedirectToRoute('login');
            $this->get('/'.preg_replace('~^api~', 'docs', $path))->assertOk()->assertSee('portal-home')->assertDontSee('Menu reseller');
        }
        foreach (['member', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get('/panduan/printer')->assertOk()->assertSee(route('member.guide', 'ketentuan'))
                ->assertDontSee(route('company.page', 'ketentuan'))->assertDontSee(route('company.page', 'faq'));
            foreach (['ketentuan', 'faq', 'kontak', 'cara-kerja', 'status', 'api', ...array_map(fn ($topic) => 'api/'.$topic, array_keys(Seo::DOC_TOPICS))] as $path) {
                $response = $this->get('/panduan/'.$path)->assertOk()->assertSee('Menu reseller')->assertDontSee('portal-home')
                    ->assertSee('noindex,nofollow')->assertDontSee(route('docs.topic', 'social'))
                    ->assertDontSee('href="'.route('docs').'"', false);
                $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
                if ($path === 'ketentuan') {
                    $response->assertSee('Akun dan akses')->assertSee('id="deposit"', false)
                        ->assertSee('aria-current="page" >Persyaratan Layanan', false);
                }
            }
            $this->get('/panduan/api/tidak-ada')->assertNotFound();
            $this->get('/panduan/produk')->assertNotFound();
        }
    }

    public function test_contact_confirmation_stays_inside_the_panel(): void
    {
        $this->actingAs(User::factory()->create())->post(route('member.contact'), [
            'name' => 'Member', 'email' => 'member@example.test', 'message' => 'Mohon periksa tagihan saya.',
        ])->assertRedirectToRoute('member.guide', 'kontak')->assertSessionHas('contact_sent');
        $this->assertDatabaseCount('contact_messages', 1);
    }
}
