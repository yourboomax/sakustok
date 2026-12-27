<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MemberOrderTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->user = User::factory()->create();
        $this->user->forceFill(['email_verified_at' => now()])->save();
        app(WalletService::class)->creditDeposit($this->user->id, 1, 100000);
    }

    private function order(string $ref = 'INV-TRACK-1'): Transaction
    {
        return app(TransactionService::class)->create($this->user, [
            'ref_id' => $ref, 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ], 'production', 'panel');
    }

    private function orderFor(User $user, string $ref): Transaction
    {
        app(WalletService::class)->creditDeposit($user->id, 2, 100000);

        return app(TransactionService::class)->create($user, [
            'ref_id' => $ref, 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ], 'production', 'panel');
    }

    public function test_owner_sees_order_detail_without_supplier_secrets(): void
    {
        $order = $this->order();
        $html = $this->actingAs($this->user)->get('/riwayat/'.$order->id)->assertOk()->getContent();
        $this->assertStringContainsString($order->ref_id, $html);
        $this->assertStringContainsString('Detail transaksi', $html);
        foreach ($order->attempts as $attempt) {
            $this->assertStringNotContainsString($attempt->supplier_ref_id, $html);
        }
    }

    public function test_other_members_cannot_open_or_poll_someone_elses_order(): void
    {
        $order = $this->order();
        $other = User::factory()->create();

        $this->actingAs($other)->get('/riwayat/'.$order->id)->assertNotFound();
        $this->actingAs($other)->get('/riwayat/status?ids='.$order->id)->assertOk()->assertExactJson(['orders' => []]);
        $this->actingAs($other)->get('/riwayat/999999')->assertNotFound();
    }

    public function test_status_poll_returns_only_own_orders_and_validates_ids(): void
    {
        $order = $this->order();
        $foreign = User::factory()->create();
        $otherOrder = $this->orderFor($foreign, 'INV-OTHER');

        $response = $this->actingAs($this->user)->get('/riwayat/status?ids='.$order->id.','.$otherOrder->id.',abc')
            ->assertOk()->json('orders');
        $this->assertSame([$order->id], array_column($response, 'id'));
        $this->assertContains($response[0]['label'], ['Diproses', 'Berhasil', 'Gagal']);
        $this->assertSame($order->refresh()->status, $response[0]['status']);

        $this->actingAs($this->user)->get('/riwayat/status')->assertOk()->assertExactJson(['orders' => []]);
        $this->actingAs($this->user)->get('/riwayat/status?ids='.implode(',', range(1, 30)))->assertOk();
    }

    public function test_only_pending_detail_polls_and_returns_member_fields(): void
    {
        $order = $this->order();
        $order->refresh()->update(['status' => 'pending', 'sn' => null, 'finalized_at' => null]);
        $this->actingAs($this->user)->get('/riwayat/'.$order->id)->assertOk()
            ->assertSee('x-data="orderStatus"', false)->assertSee('data-order="'.$order->id.'"', false)
            ->assertSee('data-polling hidden', false)->assertSee('Belum final');
        $this->getJson('/riwayat/status?ids='.$order->id)->assertJsonPath('orders.0.finalized_at', null);

        foreach (['success', 'failed'] as $status) {
            $order->update(['status' => $status, 'sn' => $status === 'success' ? '12345' : null,
                'message' => 'Pesan <aman>', 'finalized_at' => now()]);
            $this->getJson('/riwayat/status?ids='.$order->id)->assertOk()
                ->assertJsonPath('orders.0.message', 'Pesan <aman>')->assertJsonPath('orders.0.sn', $order->sn)
                ->assertJsonPath('orders.0.finalized_at', $order->finalized_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB')
                ->assertJsonMissingPath('orders.0.cost');
            $this->get('/riwayat/'.$order->id)->assertOk()->assertSee('Pesan <aman>')
                ->assertDontSee('orderStatus')->assertDontSee('data-order')->assertDontSee('diperiksa otomatis');
        }
    }

    public function test_history_lists_pending_rows_for_polling(): void
    {
        $order = $this->order();
        $order = Transaction::findOrFail($order->id);
        $order->update(['status' => 'pending', 'sn' => null]);
        $this->assertSame('pending', $order->refresh()->status);
        $html = $this->actingAs($this->user)->get('/riwayat')->assertOk()->getContent();
        $this->assertStringContainsString('data-order="'.$order->id.'"', $html);
        $this->assertStringContainsString('x-data="orderStatus"', $html);
        $this->assertStringContainsString('data-serial hidden', $html);
        $this->assertStringContainsString('data-repeat hidden', $html);
        $this->assertStringContainsString(route('orders.repeat', $order->id).'#nominal', $html);
        $this->assertStringContainsString('/riwayat/'.$order->id, $html);

        // Tanpa pesanan pending, polling tidak dipasang.
        $order->update(['status' => 'failed']);
        $failed = $this->actingAs($this->user)->get('/riwayat')->getContent();
        $this->assertStringNotContainsString('x-data="orderStatus"', $failed);
        $this->assertStringNotContainsString('Beli lagi', $failed);
    }

    public function test_resend_requeues_only_own_undelivered_webhook(): void
    {
        $order = $this->order();
        app(CredentialService::class)->issue($this->user, 'production', [], 'https://example.org/hook');
        $id = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $order->id, 'url' => 'https://example.org/hook', 'event_id' => 'evt-1',
            'attempt' => 1, 'next_retry_at' => now()->addHours(6), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $other = User::factory()->create();
        $this->actingAs($other)->post('/integrasi/webhook/'.$id.'/kirim-ulang')->assertSessionHasErrors('webhook');
        $this->assertNull(DB::table('webhook_deliveries')->where('id', $id)->value('claim_token'));

        Queue::fake();
        $this->actingAs($this->user)->post('/integrasi/webhook/'.$id.'/kirim-ulang')->assertRedirect()
            ->assertSessionHas('notice', 'Pengiriman callback dijadwalkan ulang.');
        Queue::assertPushed(DispatchMemberWebhook::class, fn ($job) => true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'webhook.manual_resend', 'subject_id' => $id]);

        // Percobaan yang sudah berhasil dikirim tidak bisa dikirim ulang.
        DB::table('webhook_deliveries')->where('id', $id)->update(['delivered_at' => now(), 'next_retry_at' => null]);
        $this->actingAs($this->user)->post('/integrasi/webhook/'.$id.'/kirim-ulang')->assertSessionHasErrors('webhook');
    }

    public function test_resend_refuses_webhook_whose_post_already_started(): void
    {
        $order = $this->order();
        $id = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $order->id, 'url' => 'https://example.org/hook', 'event_id' => 'evt-2',
            'attempt' => 1, 'next_retry_at' => now(), 'claim_token' => 'claim-1', 'post_started_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->user)->post('/integrasi/webhook/'.$id.'/kirim-ulang')->assertSessionHasErrors('webhook');
        $this->assertSame('claim-1', DB::table('webhook_deliveries')->where('id', $id)->value('claim_token'));
    }
}
