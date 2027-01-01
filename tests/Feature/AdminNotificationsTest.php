<?php

namespace Tests\Feature;

use App\Jobs\SendAdminNotice;
use App\Mail\AdminNoticeMail;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminEntry;
use App\Services\AdminNotifications;
use App\Services\MemberSupport;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['h2h.admin_notifications' => true]);
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create(['role' => 'member']);
    }

    public function test_only_current_verified_admin_gets_no_store_feed_and_role_is_checked_again_before_mail(): void
    {
        $url = route('admin.notifications.index');
        $this->getJson($url)->assertNotFound();
        $this->actingAs($this->member)->getJson($url)->assertForbidden();
        $this->actingAs($this->member)->postJson(route('admin.notifications.read'), ['through' => 1])->assertForbidden();
        $this->actingAs($this->member)->put(route('admin.notifications.email'))->assertForbidden();
        $pending = User::factory()->create(['role' => 'admin', 'two_factor_confirmed_at' => null]);
        $this->actingAs($pending)->getJson($url)->assertForbidden();
        $pending->forceFill(['status' => 'frozen'])->save();
        User::factory()->unverified()->create(['role' => 'admin']);
        event(new Verified($this->member));
        $this->actingAs($this->admin)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('unread', 1)->assertJsonPath('items.0.title', 'Member terverifikasi')
            ->assertDontSee($this->member->email)->assertDontSee(AdminEntry::segment());
        Queue::assertPushed(SendAdminNotice::class, 1);
        $job = Queue::pushed(SendAdminNotice::class)->sole();
        $this->assertSame('webhooks', $job->queue);
        $this->assertStringNotContainsString($this->admin->email, serialize($job));
        $this->admin->forceFill(['status' => 'frozen'])->save();
        $job->handle();
        Mail::assertNothingSent();
    }

    public function test_read_watermark_is_independent_never_rewinds_and_does_not_hide_new_events(): void
    {
        $other = User::factory()->create(['role' => 'admin']);
        AdminNotifications::publish('team.joined', $other->id);
        $url = route('admin.notifications.index');
        $read = route('admin.notifications.read');
        $first = $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('unread', 1)->json('latest');
        AdminNotifications::publish('order.new', 802, 56000);
        $second = $this->postJson($read, ['through' => $first])->assertOk()->assertJsonPath('unread', 1)
            ->assertJsonPath('items.0.url', '/admin/transaksi/802')->assertJsonPath('items.0.value', 'Rp56.000')->json('latest');
        $this->postJson($read, ['through' => $second + 1])->assertUnprocessable();
        $this->postJson($read, ['through' => $second])->assertOk()->assertJsonPath('unread', 0);
        $this->postJson($read, ['through' => $first])->assertOk()->assertJsonPath('seen', $second);
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('unread', 2);
    }

    public function test_mail_preferences_are_individual_and_checked_before_sending_without_disabling_dashboard(): void
    {
        $other = User::factory()->create(['role' => 'admin']);
        $url = route('admin.notifications.email');
        $this->actingAs($other)->put($url, ['groups' => ['all']])->assertSessionHasErrors('groups.0');
        $this->actingAs($other)->put($url, ['groups' => ['orders'], 'user_id' => $this->admin->id])->assertRedirectToRoute('admin.team.index');
        AdminNotifications::publish('deposit.paid', 501, 250000);
        Queue::assertPushed(SendAdminNotice::class, 1);
        $job = Queue::pushed(SendAdminNotice::class)->sole();
        $this->assertSame($this->admin->id, $job->adminId);
        $this->actingAs($this->admin)->put($url, [])->assertSessionHasNoErrors();
        $job->handle();
        Mail::assertNothingSent();
        $this->assertSame([], AdminNotifications::preferences($this->admin->id));
        $this->assertSame(['orders'], AdminNotifications::preferences($other->id));
        $this->assertSame(1, AdminNotifications::feed($this->admin)['unread']);
        $this->assertSame(1, AdminNotifications::feed($other)['unread']);
    }

    public function test_member_ticket_and_replies_do_not_disclose_content_or_notify_twice(): void
    {
        $support = app(MemberSupport::class);
        $input = ['request_id' => (string) Str::uuid(), 'subject' => 'Detail sensitif',
            'topic' => 'other', 'body' => 'Rincian pribadi pelanggan'];
        $ticket = $support->open($this->member, $input);
        $support->open($this->member, $input);
        $support->reply($this->admin, true, $ticket->id, ['request_id' => (string) Str::uuid(), 'body' => 'Baik, mohon tunggu.']);
        $support->reply($this->member, false, $ticket->id, ['request_id' => (string) Str::uuid(), 'body' => 'Baik, terima kasih.']);
        Queue::assertPushed(SendAdminNotice::class, 2);
        Queue::pushed(SendAdminNotice::class)->each(fn ($job) => $job->handle());
        Mail::assertSent(AdminNoticeMail::class, 2);
        foreach (Mail::sent(AdminNoticeMail::class) as $mail) {
            $this->assertTrue($mail->hasTo($this->admin->email));
            $this->assertSame('/admin/tiket/'.$ticket->id, $mail->item['url']);
            $body = $mail->render();
            foreach ([$input['subject'], $input['body'], $this->member->email, AdminEntry::segment()] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
        $this->actingAs($this->admin)->getJson(route('admin.notifications.index'))->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.title', 'Balasan member')->assertJsonPath('items.1.title', 'Tiket bantuan baru')
            ->assertDontSee($input['body'])->assertDontSee($input['subject']);
    }

    public function test_delivery_only_after_commit_and_rollback_creates_no_notice(): void
    {
        DB::beginTransaction();
        try {
            AdminNotifications::publish('approval.new', 123);
            $this->assertDatabaseCount('admin_notifications', 0);
            Queue::assertNothingPushed();
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('admin_notifications', 0);
        Queue::assertNothingPushed();
        DB::transaction(function () {
            AdminNotifications::publish('approval.new', 123);
            AdminNotifications::publish('approval.new', 123);
            $this->assertDatabaseCount('admin_notifications', 0);
        });
        $this->assertDatabaseCount('admin_notifications', 1);
        Queue::assertPushed(SendAdminNotice::class, 1);
    }

    public function test_simulations_are_excluded_and_live_payments_are_notified_once_with_net_credit(): void
    {
        $data = ['user_id' => $this->member->id, 'merchant_ref' => 'SIM'.Str::ulid()];
        $mock = $this->makeDeposit($data);
        $mock->update(['status' => 'paid']);
        $this->assertDatabaseCount('admin_notifications', 0);
        $bill = $this->makeDeposit(['environment' => 'live', 'merchant_ref' => 'DEP'.Str::ulid(), 'amount' => 49900] + $data);
        $bill->update(['status' => 'paid']);
        $bill->update(['needs_review' => true]);
        $bill->update(['needs_review' => false]);
        $bill->update(['needs_review' => true]);
        $this->assertDatabaseCount('admin_notifications', 3);
        $this->assertDatabaseHas('admin_notifications', ['kind' => 'deposit.paid', 'source_id' => $bill->id, 'amount' => 49900]);
        Queue::assertPushed(SendAdminNotice::class, 2);
        $this->actingAs($this->admin)->getJson(route('admin.notifications.index'))->assertJsonPath('items.0.title', 'Deposit perlu ditinjau')
            ->assertJsonPath('items.1.value', 'Rp49.900')->assertDontSee($bill->merchant_ref)
            ->assertJsonPath('items.1.url', '/admin/deposit?deposit_id='.$bill->id);
        $this->get('/admin/deposit?deposit_id='.$bill->id)->assertOk()->assertSee($bill->merchant_ref)->assertDontSee($mock->merchant_ref);
    }

    public function test_order_activity_is_live_only_and_does_not_carry_the_destination(): void
    {
        $this->seed();
        app(WalletService::class)->creditDeposit($this->member->id, 124, 50000);
        $order = app(TransactionService::class)->create($this->member, [
            'sku' => 'ML86', 'ref_id' => 'REF-private', 'destination' => '123456780', 'zone' => '1001',
        ]);
        $this->assertDatabaseCount('admin_notifications', 0);
        $row = $order->getAttributes();
        unset($row['id']);
        $row['trx_id'] = 'SKS'.Str::ulid();
        $live = Transaction::create(['environment' => 'live', 'ref_id' => 'REF-live'] + $row);
        $live->update(['needs_review' => true]);
        AdminNotifications::order($live, 'success');
        $this->actingAs($this->admin)->getJson(route('admin.notifications.index'))->assertJsonCount(3, 'items')
            ->assertJsonPath('items.0.title', 'Pesanan berhasil')->assertJsonPath('items.1.title', 'Pesanan perlu ditinjau')
            ->assertJsonPath('items.2.title', 'Pesanan baru')->assertDontSee($live->destination)->assertDontSee($live->ref_id);
        Queue::assertPushed(SendAdminNotice::class, 2);
    }

    public function test_both_dashboard_and_bell_have_bounded_results_and_a_shared_feed(): void
    {
        for ($id = 1; $id <= 110; $id++) {
            AdminNotifications::publish('order.success', $id, 10000);
        }
        Queue::assertNothingPushed();
        $this->actingAs($this->admin)->get(route('admin.index'))->assertOk()->assertSee('Notifikasi admin')
            ->assertSee('Aktivitas terbaru')->assertSee('Tandai semua dibaca');
        $this->getJson(route('admin.notifications.index'))->assertJsonCount(12, 'items')
            ->assertJsonPath('unread', 100)->assertJsonPath('items.0.reference', '#110');
    }
}
