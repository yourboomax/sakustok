<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CompanyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CompanyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_support_whatsapp_has_a_public_chat_link_and_can_be_changed_independently(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'admin']);
        $input = ['address' => null, 'hotline' => null, 'support_email' => null];
        $url = 'https://wa.me/6281234567890';
        $this->actingAs($admin)->get('/admin/company')->assertSee('WhatsApp Support');
        $this->post('/admin/company', $input + ['support_whatsapp' => '0812-3456-7890'])->assertSessionHas('notice');
        $this->assertDatabaseHas('settings', ['key' => 'support_whatsapp', 'value' => '6281234567890']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'company.updated', 'actor_id' => $admin->id]);
        $this->post('/admin/company', $input)->assertSessionHas('notice');
        $this->get('/deposit')->assertOk()->assertSee($url);
        auth()->logout();
        foreach (['/', '/kontak', '/tentang', '/harga'] as $page) {
            $response = $this->get($page)->assertOk()->assertSee('WhatsApp Support')->assertSee('081234567890')
                ->assertSee('href="'.$url.'" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"', false);
            if (in_array($page, ['/', '/kontak'], true)) {
                $this->assertSame(2, substr_count($response->getContent(), $url));
            }
        }
        $this->actingAs($admin)->post('/admin/company', $input + ['support_whatsapp' => 'https://example.org/6281234567890'])
            ->assertSessionHasErrors('support_whatsapp');
        $this->get('/kontak')->assertSee($url);
        $this->post('/admin/company', $input + ['support_whatsapp' => null])->assertSessionHas('notice');
        $this->get('/kontak')->assertDontSee($url);
        DB::table('settings')->insert(['key' => 'support_whatsapp', 'value' => '6281234567890?text=private']);
        $this->get('/kontak')->assertDontSee('wa.me/');
        Http::assertNothingSent();
    }

    public function test_public_help_shows_only_configured_channels_and_delivers_references_to_the_admin_inbox(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        foreach (['hotline' => '------', 'support_email' => '   ', 'address' => '  '] as $key => $value) {
            DB::table('settings')->insert(compact('key', 'value'));
        }
        foreach (['/', '/kontak'] as $url) {
            $this->get($url)->assertOk()->assertSee('Formulir kontak')->assertSee('referensi pesanan atau tagihan')
                ->assertDontSee(['Hotline', 'Balasan melalui email Anda', 'Email bantuan', 'Telepon bantuan', '------']);
        }
        $this->post('/kontak', ['name' => 'Uji', 'email' => 'uji@example.test',
            'message' => 'Periksa referensi DEP-UJI-01 dan SKS-UJI-02'])->assertRedirect('/kontak');
        $this->get('/kontak')->assertSee('Pesan Anda sudah diterima tim SakuStok.')->assertDontSee('DEP-UJI-01');
        $this->actingAs(User::factory()->create(['status' => 'frozen']))->get('/admin/company')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get('/admin/company')
            ->assertOk()->assertSee('DEP-UJI-01')->assertSee('SKS-UJI-02')->assertSee('uji@example.test');
        $input = ['address' => '', 'support_email' => 'help@example.test', 'hotline' => '------'];
        $this->post('/admin/company', $input)->assertSessionHasErrors('hotline');
        $this->post('/admin/company', [...$input, 'hotline' => '+1 202-555-0101'])->assertSessionHas('notice');
        $this->get('/kontak')->assertSee('Telepon bantuan')->assertSee('+1 202-555-0101')
            ->assertSee('Email bantuan')->assertSee('help@example.test')->assertSee('Formulir kontak');
        $this->post('/admin/company', [...$input, 'hotline' => null])->assertSessionHas('notice');
        $this->get('/')->assertDontSee('Telepon bantuan')->assertSee('Email bantuan');
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_contact_and_newsletter_validate_and_keep_personal_data_private(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        $this->post('/kontak', ['name' => str_repeat('a', 101), 'email' => 'salah', 'message' => 'pendek'])
            ->assertSessionHasErrors(['name', 'email', 'message']);
        $this->post('/newsletter', ['newsletter_email' => ['invalid']])->assertSessionHasErrors('newsletter_email');
        $this->assertDatabaseCount('contact_messages', 0);
        $this->assertDatabaseCount('newsletter_subscribers', 0);

        $this->post('/kontak', ['name' => 'Pribadi', 'email' => 'privat@example.test',
            'message' => '<b>Pesan privat</b>', 'handled_at' => now()])->assertSessionHas('contact_sent');
        $contact = DB::table('contact_messages')->sole();
        $this->assertNull($contact->handled_at);
        app(CompanyService::class)->subscribe('Surat@EXAMPLE.TEST');
        $this->post('/newsletter', ['newsletter_email' => 'surat@example.test'])->assertSessionHas('subscribed');
        $subscriber = DB::table('newsletter_subscribers')->sole();
        $this->assertSame('surat@example.test', $subscriber->email);
        $this->get('/kontak')->assertDontSee([$contact->email, $subscriber->email, 'Pesan privat']);

        $this->actingAs(User::factory()->create())->post('/admin/company/unsubscribe/'.$subscriber->id)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/company')->assertSee($contact->message)->assertDontSee($contact->message, false);
        $this->post('/admin/company/handled/'.$contact->id)->assertSessionHas('notice');
        $this->post('/admin/company/unsubscribe/'.$subscriber->id)->assertSessionHas('notice');
        $this->assertDatabaseCount('newsletter_subscribers', 0);
        $this->assertNotNull(DB::table('contact_messages')->sole()->handled_at);
        foreach (['handled', 'unsubscribe'] as $action) {
            $audit = DB::table('audit_logs')->where('actor_id', $admin->id)->where('action', 'company.'.$action)->sole();
            $this->assertStringNotContainsString('@example.test', json_encode($audit));
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_edit_revokes_publication_until_admin_reapproves_and_can_hide_again(): void
    {
        $member = User::factory()->create(['role' => 'member']);
        $admin = User::factory()->create(['role' => 'admin']);
        $input = ['display_name' => 'Konter <b>uji</b>', 'quote' => 'Ulasan <i>pertama</i>', 'published' => true, 'user_id' => $admin->id];
        $this->actingAs($member)->post('/testimoni', $input)->assertSessionHasErrors('consent');
        $this->assertDatabaseCount('testimonials', 0);
        $this->post('/testimoni', $input + ['consent' => '1'])->assertSessionHas('testimonial_sent');
        $review = DB::table('testimonials')->sole();
        $this->assertSame($member->id, $review->user_id);
        $this->assertFalse((bool) $review->published);
        $publish = '/admin/company/publish/'.$review->id;
        $this->post($publish)->assertForbidden();
        $this->actingAs($admin)->post($publish)->assertSessionHas('notice');
        $this->get('/testimoni')->assertSee($review->quote)->assertDontSee($review->quote, false);
        $company = app(CompanyService::class);
        $this->assertSame(['display_name', 'quote'], array_keys((array) $company->publicData()['testimonials']->sole()));
        $company->testimonial($member, ['display_name' => 'Nama baru', 'quote' => 'Ulasan setelah perubahan']);
        $this->assertSame($review->id, DB::table('testimonials')->sole()->id);
        $this->assertTrue($company->publicData()['testimonials']->isEmpty());
        $this->get('/testimoni')->assertDontSee(['Ulasan pertama', 'Ulasan setelah perubahan']);
        $this->post($publish)->assertSessionHas('notice');
        $this->get('/testimoni')->assertSee('Ulasan setelah perubahan');
        $this->post('/admin/company/hide/'.$review->id)->assertSessionHas('notice');
        $this->get('/testimoni')->assertDontSee('Ulasan setelah perubahan');
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'company.hide', 'subject_id' => $review->id]);
    }

    public function test_only_active_verified_members_can_submit_reviews(): void
    {
        $input = ['display_name' => 'Uji', 'quote' => 'Teks cukup panjang', 'consent' => '1'];
        $this->post('/testimoni', $input)->assertRedirect();
        $this->actingAs(User::factory()->unverified()->create())->post('/testimoni', $input)->assertRedirect(route('verification.notice'));
        foreach ([['role' => 'admin'], ['role' => 'member', 'status' => 'frozen']] as $fields) {
            $this->actingAs(User::factory()->create($fields))->post('/testimoni', $input)->assertForbidden();
        }
        $this->assertDatabaseCount('testimonials', 0);
    }
}
