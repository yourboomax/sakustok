<?php

namespace Tests\Feature;

use App\Models\MemberTicket;
use App\Models\User;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MemberSupportTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->member = User::factory()->create(['role' => 'member', 'store_name' => 'TokoUji']);
        $this->other = User::factory()->create(['role' => 'member']);
        $this->admin = User::factory()->create(['role' => 'admin']);
        app(WalletService::class)->creditDeposit($this->member->id, 987, 60000);
    }

    private function message(): array
    {
        return ['request_id' => (string) Str::uuid(), 'body' => 'Ini rincian kendala saya. <script>alert(1)</script>'];
    }

    public function test_website_brief_is_a_private_idempotent_request_with_an_audited_admin_conversation(): void
    {
        $this->get('/pembuatan-website')->assertRedirectToRoute('login');
        $this->get('/bantuan')->assertRedirectToRoute('login');
        $this->actingAs($this->member)->get('/pembuatan-website')->assertOk()->assertSee('TokoUji');
        $input = $this->message() + ['subject' => 'TokoUji', 'domain' => 'toko.example', 'package' => 'integration'];
        $this->post('/pembuatan-website', ['domain' => 'http://127.0.0.1/'] + $input)->assertSessionHasErrors('domain');
        $this->post('/pembuatan-website', $input)->assertRedirect();
        $ticket = MemberTicket::firstOrFail();
        $url = route('tickets.show', $ticket->id);
        $this->post('/pembuatan-website', $input)->assertRedirect($url);
        $this->assertDatabaseCount('member_tickets', 1);
        $this->assertDatabaseCount('ticket_replies', 1);
        $this->assertSame('website', $ticket->topic);
        $this->get('/bantuan?topic=website')->assertOk()->assertSee('TokoUji');
        $this->get($url)->assertOk()->assertSee('toko.example')->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/pembuatan-website')->assertSee($ticket->reference());

        $adminUrl = route('admin.tickets.show', $ticket->id);
        $this->actingAs($this->other)->get('/bantuan')->assertOk()->assertDontSee($ticket->reference());
        $this->get($url)->assertNotFound();
        $this->post($url, $this->message())->assertNotFound();
        $this->patch($url.'/selesai')->assertNotFound();
        $this->post($adminUrl, $this->message())->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.tickets.index', ['status' => 'open']))->assertOk()->assertSee($ticket->reference());
        $this->get($adminUrl)->assertOk()->assertSee('toko.example');
        $this->get(route('admin.index'))->assertOk()->assertViewHas('waitingTickets', 1);
        $reply = ['body' => 'Jadwal konsultasi sudah siap.'] + $this->message();
        $this->post($adminUrl, $reply)->assertRedirect($adminUrl);
        $this->post($adminUrl, $reply)->assertRedirect($adminUrl);
        $this->assertSame('answered', $ticket->refresh()->status);
        $this->get(route('admin.index'))->assertOk()->assertViewHas('waitingTickets', 0);
        $this->assertDatabaseCount('ticket_replies', 2);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $this->admin->id, 'action' => 'ticket.replied', 'subject_id' => $ticket->id]);
        $this->actingAs($this->member)->get('/dashboard')->assertOk()->assertSee('1 tiket sudah dijawab admin');
        $this->get($url)->assertOk()->assertSee('Jadwal konsultasi sudah siap.')->assertDontSee($this->admin->email);
        $this->post($url, $this->message())->assertRedirect($url);
        $this->assertSame('open', $ticket->refresh()->status);
        $this->actingAs($this->admin)->patch($adminUrl.'/selesai')->assertRedirect($adminUrl);
        $this->assertSame('closed', $ticket->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $this->admin->id, 'action' => 'ticket.closed']);
        $this->actingAs($this->member)->post($url, $this->message())->assertSessionHasErrors('h2h');
        $this->assertSame(60000, app(WalletService::class)->amount($this->member->id));
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('deposits', 0);
        Http::assertNothingSent();
    }

    public function test_support_links_are_scoped_and_cannot_start_a_refund_or_change_an_order(): void
    {
        $order = app(TransactionService::class)->create($this->member, [
            'sku' => 'FF70', 'destination' => '12345999', 'ref_id' => 'TICKET-ORDER',
        ]);
        $deposit = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'MY-DP']);
        $balance = app(WalletService::class)->amount($this->member->id);
        $this->actingAs($this->member)->get('/riwayat/'.$order->id)->assertOk()->assertSee('Laporkan kendala');
        $this->get('/deposit/riwayat')->assertOk()->assertSee('Bantuan');
        foreach (['order' => [$order->id, $order->trx_id], 'deposit' => [$deposit->id, 'MY-DP']] as $topic => [$id, $reference]) {
            $data = ['topic' => $topic, 'reference' => $id, 'subject' => 'Periksa status'] + $this->message();
            $url = route('tickets.create', ['topic' => $topic, 'reference' => $id]);
            $this->actingAs($this->other)->get($url)->assertNotFound();
            $this->post(route('tickets.store'), $data)->assertNotFound();
            $this->actingAs($this->member)->get($url)->assertOk()->assertSee($reference);
            $this->post(route('tickets.store'), $data)->assertRedirect();
            $this->post(route('tickets.store'), $this->message() + $data)->assertSessionHasErrors('h2h');
            $ticket = MemberTicket::where('topic', $topic)->firstOrFail();
            $this->get($url)->assertRedirectToRoute('tickets.show', $ticket->id);
            $this->get(route('tickets.show', $ticket->id))->assertOk()->assertSee($reference)->assertDontSee('12345999');
            $this->patch(route('tickets.close', $ticket->id))->assertRedirect();
        }
        $this->assertDatabaseCount('member_tickets', 2);
        $this->assertSame($balance, app(WalletService::class)->amount($this->member->id));
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame('unpaid', $deposit->refresh()->status);
        $this->assertDatabaseMissing('balance_mutations', ['type' => 'refund']);
    }

    public function test_private_credentials_cannot_be_sent_in_tickets(): void
    {
        $this->actingAs($this->member);
        $payload = ['topic' => 'api', 'subject' => 'Bantuan API'] + $this->message();
        foreach (['sks_prod_'.str_repeat('a', 48), 'OTP: 123456', 'PIN=123456', 'PIN saya 123456',
            str_repeat('2a', 32)] as $secret) {
            $this->post('/bantuan', ['body' => 'Catatan '.$secret] + $payload)
                ->assertSessionHasErrors('body')->assertSessionMissing('_old_input.body');
        }
        $this->assertDatabaseCount('member_tickets', 0);
        $this->assertDatabaseCount('ticket_replies', 0);
    }

    public function test_stale_frozen_sessions_cannot_open_tickets(): void
    {
        $this->actingAs($this->member);
        $payload = ['topic' => 'api', 'subject' => 'Bantuan API'] + $this->message();
        DB::table('users')->where('id', $this->member->id)->update(['status' => 'frozen']);
        $this->post('/bantuan', $payload)->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('member_tickets', 0);
        $this->assertDatabaseCount('ticket_replies', 0);
    }
}
