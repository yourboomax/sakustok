<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Jobs\ProcessTransaction;
use App\Models\Deposit;
use App\Models\User;
use App\Services\AdminMemberService;
use App\Services\AdminOperations;
use App\Services\TransactionService;
use App\Services\TwoFactorService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FrozenMemberSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_frozen_session_keeps_history_and_security_without_operational_controls(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->seed();
        $this->activateDeposits();
        $member = User::factory()->create(['status' => 'frozen', 'role' => 'member']);
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($member);

        foreach (['/dashboard', '/riwayat', '/mutasi', '/deposit/riwayat', '/laporan', '/daftar-harga',
            '/integrasi', '/integrasi/webhook', '/profile', '/profile/dua-langkah'] as $url) {
            $this->get($url)->assertOk()->assertSee('Akun dibekukan. Panel dalam mode baca-saja.')
                ->assertSee('Hubungi dukungan untuk meninjau pembekuan')->assertSee(route('company.page', 'kontak'))
                ->assertDontSee('href="'.route('orders.create'), false)
                ->assertDontSee('href="'.route('deposits.create').'"', false)
                ->assertDontSee(route('integration.playground'))
                ->assertDontSee('action="'.route('credentials.store').'"', false);
        }
        foreach (['/beli', '/riwayat/1/beli-lagi', '/deposit', '/integrasi/playground'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/integrasi/playground', ['action' => 'balance'])->assertForbidden();
        $this->get('/testimoni')->assertOk()->assertDontSee('action="'.route('company.testimonial').'"', false);
        $this->patch('/profile', ['name' => 'Pengganti', 'email' => 'uji@example.org', 'whatsapp' => '081211111111'])
            ->assertForbidden();
        $this->delete('/profile', ['password' => 'password'])->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $member->id, 'email' => $member->email, 'name' => $member->name]);
        $this->put('/password', [
            'current_password' => 'password', 'password' => 'Sandi-Baru-1958', 'password_confirmation' => 'Sandi-Baru-1958',
        ])->assertSessionHas('status', 'password-updated');
        $this->assertTrue(Hash::check('Sandi-Baru-1958', $member->refresh()->password));
        $this->assertTrue($member->isFrozen());
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_frozen_member_still_needs_two_factor_and_can_complete_it(): void
    {
        Notification::fake();
        $member = User::factory()->create([
            'status' => 'frozen', 'role' => 'member',
            'two_factor_secret' => app(TwoFactorService::class)->base32Encode(random_bytes(20)),
            'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => [hash('sha256', 'RECOVERY')],
        ]);
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => 'RECOVERY'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($member);
        $this->assertTrue($member->refresh()->isFrozen());
        $this->assertSame([], $member->two_factor_recovery_codes);
        $this->get('/dashboard')->assertOk()->assertSee('mode baca-saja');
    }

    public function test_profile_freeze_blocks_manual_resend_and_new_business_actions_from_an_existing_session(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        $this->seed();
        $this->activateDeposits();
        $user = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($user->id, 1000, 50000);
        $input = ['ref_id' => 'ACTIVE-1', 'sku' => 'FF70', 'destination' => '123456', 'max_price' => 9500];
        $order = app(TransactionService::class)->create($user, $input);
        $due = now()->addHour()->toDateTimeString();
        $delivery = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $order->id, 'attempt' => 1, 'url' => 'https://example.invalid/mock',
            'next_retry_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => 1])
            ->assertRedirect('/dashboard');
        // Lewat cookie yang sama dan guard baru, seperti permintaan browser berikutnya.
        $cookie = config('session.cookie');
        $this->withCookie($cookie, $login->getCookie($cookie)->getValue());
        Auth::forgetGuards();
        $this->get('/dashboard')->assertOk();
        $this->assertAuthenticatedAs($user);
        app(AdminMemberService::class)->update($admin, $user, [
            'name' => $user->name, 'whatsapp' => '6281255500011', 'status' => 'frozen', 'reason' => 'Catatan internal simulasi',
        ]);
        Auth::forgetGuards();
        $this->get('/dashboard')->assertOk()->assertSee('mode baca-saja')->assertDontSee('Catatan internal simulasi');
        $this->get('/riwayat')->assertOk()->assertSee('ACTIVE-1')->assertDontSee(route('orders.repeat', $order->id));
        $this->get('/riwayat/'.$order->id)->assertOk()->assertSee('ACTIVE-1');
        $purchase = ['ref_id' => 'FRZ-2'] + $input;
        $deposit = ['method' => 'QRIS', 'amount' => 50000];
        $this->post('/order', $purchase)->assertSessionHasErrors('h2h');
        $this->post('/deposit', $deposit)->assertSessionHasErrors('h2h');
        $this->post('/favorit', ['sku' => 'FF70', 'save' => 1])->assertSessionHasErrors('h2h');
        $this->post('/integrasi/webhook/'.$delivery.'/kirim-ulang')->assertSessionHasErrors('h2h');
        $this->assertSame(40500, $wallet->amount($user->id));
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 2);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'webhook.manual_resend']);
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $delivery, 'next_retry_at' => $due]);
        $this->assertDatabaseCount('product_favorites', 0);
        Queue::assertPushed(ProcessTransaction::class, 1);
        Queue::assertNotPushed(DispatchMemberWebhook::class);

        app(AdminOperations::class)->member($admin, $user, ['action' => 'unfreeze', 'reason' => 'Tinjauan selesai']);
        Auth::forgetGuards();
        $this->get('/dashboard')->assertOk()->assertDontSee('mode baca-saja')->assertSee(route('orders.create'));
        $this->confirmDeposit($deposit)->assertRedirect(route('deposits.show', Deposit::sole()));
        $this->assertDatabaseHas('deposits', ['user_id' => $user->id, 'amount' => 50000, 'status' => 'paid']);
        $this->post('/order', $purchase)->assertRedirect(route('orders.history'));
        $this->post('/order', $purchase)->assertRedirect(route('orders.history'));
        $this->assertDatabaseCount('transactions', 2);
        $this->assertSame([50000, 40500, 90500, 81000], DB::table('balance_mutations')->orderBy('id')->pluck('balance_after')->all());
        $this->assertSame(81000, $wallet->amount($user->id));
        Queue::assertPushed(ProcessTransaction::class, 2);
        Http::assertNothingSent();
    }

    public function test_favorites_and_resend_controls_follow_status_and_only_work_when_active(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $user = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin']);
        $order = app(TransactionService::class)->create($user, [
            'ref_id' => 'WAIT-1', 'sku' => 'TEST-SUCCESS', 'destination' => '123456',
        ], 'sandbox');
        $delivery = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $order->id, 'attempt' => 1, 'url' => 'https://example.invalid/mock',
            'next_retry_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $resend = route('webhooks.resend', $delivery);
        $this->actingAs($user)->post('/favorit', ['sku' => 'FF70', 'save' => 1])->assertSessionHas('notice');
        $this->get('/daftar-harga?favorit=1')->assertOk()->assertSee('Hapus dari favorit');
        foreach (['/integrasi', '/integrasi/webhook'] as $url) {
            $this->get($url)->assertOk()->assertSee($resend);
        }

        $actions = app(AdminOperations::class);
        $actions->member($admin, $user, ['action' => 'freeze', 'reason' => 'Pemeriksaan akun']);
        $user->refresh();
        $this->get('/daftar-harga?favorit=1')->assertOk()
            ->assertSee('FF70')->assertDontSee(route('prices.favorite'))->assertDontSee('Hapus dari favorit');
        $this->get('/integrasi')->assertOk()->assertSee('WAIT-1')->assertDontSee($resend);
        $this->get('/integrasi/webhook')->assertOk()
            ->assertSee('WAIT-1')->assertDontSee($resend)->assertDontSee('majukan jadwal');
        $this->post('/favorit', ['sku' => 'FF70', 'save' => 0])->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('product_favorites', 1);
        $actions->member($admin, $user, ['action' => 'unfreeze', 'reason' => 'Pemeriksaan selesai']);
        $this->actingAs($user->refresh())->post('/favorit', ['sku' => 'FF70', 'save' => 0])->assertSessionHas('notice');
        $this->assertDatabaseCount('product_favorites', 0);
        $this->post($resend)->assertSessionHas('notice');
        Queue::assertPushed(DispatchMemberWebhook::class, 1);
        Http::assertNothingSent();
    }
}
