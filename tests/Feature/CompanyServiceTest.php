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
