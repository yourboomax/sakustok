<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Category;
use App\Models\MemberTicket;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemberInsightsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->owner = User::factory()->create();
        $this->other = User::factory()->create();
    }

    private function order(User $buyer, string $sku, string $ref, bool $process = false): Transaction
    {
        $order = app(TransactionService::class)->create($buyer, [
            'sku' => $sku, 'destination' => '081234567890', 'ref_id' => $ref,
        ]);
        if ($process) {
            app(TransactionProcessor::class)->process($order->id);
            $this->assertSame('success', $order->refresh()->status);
        }

        return $order;
    }

    public function test_navigation_is_private_and_uses_only_supported_product_groups(): void
    {
        $pages = [
            '/monitoring/game', '/monitoring/ppob', '/peringkat/game', '/peringkat/ppob',
            '/update-layanan/game', '/update-layanan/ppob', '/pusat-informasi', '/profile/aktivitas',
            '/integrasi/contoh-callback', '/profile/akses-login',
        ];
        foreach ($pages as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->actingAs($this->owner);
        $dashboard = $this->get('/dashboard')->assertOk()->assertSee('Edit Profile')->assertSee('Pengaturan API');
        foreach ($pages as $url) {
            $dashboard->assertSee($url);
            $response = $this->get($url)->assertOk();
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'), $url);
        }
        $this->get('/monitoring/unknown')->assertNotFound();
        $this->get('/peringkat/unknown')->assertNotFound();
        $this->get('/update-layanan/unknown')->assertNotFound();
        $this->get('/riwayat?grup=unknown')->assertSessionHasErrors('grup');
        $this->get('/daftar-harga?grup=unknown')->assertSessionHasErrors('grup');
    }

    public function test_category_icons_and_shortcuts_follow_the_curated_service_and_do_not_mix_pulsa_products(): void
    {
        $item = Product::where('sku', 'TSEL10')->firstOrFail();
        foreach ([
            ['pulsa-transfer', 'pulsa', 'transfer', 'transfer'],
            ['pulsa-internasional', 'pulsa', 'internasional', 'internasional'],
            ['paket-sms', 'pulsa', 'sms', 'sms'],
            ['dompet-digital', 'ppob', 'emoney', 'dompet'],
        ] as [$slug, $type, $section, $icon]) {
            $category = Category::create(['name' => $slug, 'slug' => $slug, 'type' => $type]);
            $item->update(['category_id' => $category->id]);
            $image = 'images/sakustok/services/'.$icon.'.svg';
            $this->assertFileExists(public_path($image));
            $this->get('/katalog')->assertOk()->assertSee($image)->assertDontSee('produk siap jual');
            $link = route('orders.create', ['layanan' => $type, 'jenis' => $section]);
            $this->actingAs($this->owner)->get('/dashboard')->assertOk()->assertSee($image)->assertSee($link);
            $this->get($link)->assertOk()->assertViewHas('initialSection', $section)
                ->assertViewHas('brands', fn ($brands) => array_column($brands, 'brand') === [$item->brand]);
            $this->get('/beli?layanan=pulsa&jenis=pulsa')->assertOk()->assertViewHas('brands', []);
        }
    }

    public function test_personal_ranking_pending_monitor_and_history_exports_respect_group_and_owner(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->owner->id, 1, 100000);
        $wallet->creditDeposit($this->other->id, 2, 100000);
        $this->order($this->owner, 'FF70', 'OWN-GAME-OK', true);
        $this->order($this->owner, 'TSEL10', 'OWN-PHONE-OK', true);
        $this->order($this->owner, 'FF70', 'OWN-GAME-WAIT');
        $this->order($this->owner, 'TSEL10', 'OWN-PHONE-WAIT');
        $this->order($this->other, 'FF70', 'OTHER-GAME-OK', true);
        $this->order($this->other, 'FF70', 'OTHER-GAME-WAIT');
        $this->actingAs($this->owner->refresh());
        foreach (['game' => ['FF70', 'TSEL10', 'GAME', 'PHONE'], 'ppob' => ['TSEL10', 'FF70', 'PHONE', 'GAME']] as $group => [$sku, $excluded, $included, $other]) {
            $this->get('/peringkat/'.$group)->assertOk()->assertSeeText($sku)->assertDontSeeText($excluded)
                ->assertSeeText('1 pesanan')->assertViewHas('items', fn ($items) => count($items) === 1 && (int) $items[0]->total === 1);
            $this->get('/monitoring/'.$group)->assertOk()->assertSeeText('OWN-'.$included.'-WAIT')
                ->assertDontSeeText(['OWN-'.$other, 'OTHER-GAME', 'OWN-'.$included.'-OK'])
                ->assertViewHas('counts', fn ($counts) => (int) $counts['success'] === 1 && (int) $counts['pending'] === 1);
            $this->get('/riwayat?grup='.$group)->assertOk()->assertSee('OWN-'.$included.'-OK')
                ->assertSee('OWN-'.$included.'-WAIT')->assertDontSee(['OTHER-GAME', 'OWN-'.$other]);
            $csv = $this->get('/riwayat/unduh?grup='.$group)->assertOk()->streamedContent();
            $this->assertStringContainsString('OWN-'.$included.'-WAIT', $csv);
            $this->assertStringNotContainsString('OWN-'.$other, $csv);
            $this->assertStringNotContainsString('OTHER-GAME', $csv);
            $this->get('/daftar-harga?grup='.$group)->assertOk()->assertSeeText($sku)->assertDontSeeText($excluded);
        }
    }

    public function test_updates_show_only_relevant_public_prices_and_information_hides_drafts(): void
    {
        DB::table('catalog_changes')->insert([
            'product_id' => Product::where('sku', 'ML86')->sole()->id,
            'previous_price' => 20000, 'price' => 19570, 'special_price' => 19380,
            'previous_status' => 'inactive', 'status' => 'active', 'created_at' => now(),
        ]);
        $this->actingAs($this->owner)->get('/update-layanan/game')->assertOk()->assertSeeText('ML86')
            ->assertSeeText(['Rp19.570', 'Rp19.380', 'Aktif kembali'])->assertDontSee(['DEMO-ML86', 'Rp19.000']);
        $this->get('/update-layanan/ppob')->assertOk()->assertDontSeeText('ML86');
        foreach (['WartaToko' => [true, now()->subHour()], 'DrafToko' => [false, now()->subDay()], 'JadwalToko' => [true, now()->addDay()]] as $name => [$published, $date]) {
            Announcement::create(['title' => $name, 'body' => 'Informasi', 'is_published' => $published, 'published_at' => $date]);
        }
        $this->get('/pusat-informasi')->assertOk()->assertSeeText('WartaToko')->assertDontSee(['DrafToko', 'JadwalToko']);
    }

    public function test_bell_is_private_and_shows_only_current_news_and_my_payment_and_ticket_states(): void
    {
        $this->getJson('/notifikasi')->assertUnauthorized();
        $news = Announcement::create(['title' => 'Jadwal pemeliharaan', 'body' => 'Detail rahasia pengumuman', 'is_published' => true, 'published_at' => now()->subHour()]);
        Announcement::create(['title' => 'Belum tayang', 'body' => 'Draf', 'is_published' => true, 'published_at' => now()->addHour()]);
        Announcement::create(['title' => 'Sudah berakhir', 'body' => 'Lama', 'is_published' => true, 'published_at' => now()->subDay(), 'active_until' => now()->subMinute()]);
        $bill = $this->makeDeposit(['user_id' => $this->owner->id, 'merchant_ref' => 'DP-PRIVATE-1', 'needs_review' => true, 'status' => 'paid']);
        $this->makeDeposit(['user_id' => $this->other->id, 'merchant_ref' => 'DP-PRIVATE-2']);
        foreach ([$this->other, $this->owner] as $owner) {
            $ticket = MemberTicket::create(['user_id' => $owner->id, 'subject' => 'Detail rahasia tiket', 'topic' => 'deposit',
                'status' => 'answered', 'request_id' => (string) Str::uuid()]);
        }
        $this->actingAs($this->owner->refresh())->get('/dashboard')->assertOk()->assertSee('aria-label="Notifikasi"', false);
        $response = $this->getJson('/notifikasi')->assertOk()->assertJsonCount(3, 'items')
            ->assertJsonFragment(['url' => route('member.information').'#info-'.$news->id, 'title' => $news->title])
            ->assertJsonFragment(['url' => route('deposits.show', $bill), 'title' => 'Deposit dalam tinjauan admin'])
            ->assertJsonFragment(['url' => route('tickets.show', $ticket), 'title' => 'Ada balasan dari admin'])
            ->assertDontSee(['Detail rahasia', 'DP-PRIVATE', 'merchant_fee', 'Belum tayang', 'Sudah berakhir']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->get('/pusat-informasi')->assertOk()->assertSee('id="info-'.$news->id.'"', false);
    }

    public function test_dashboard_bell_updates_order_status_without_private_inputs_or_another_members_orders(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->owner->id, 123, 100000);
        $wallet->creditDeposit($this->other->id, 124, 100000);
        $mine = $this->order($this->owner, 'FF70', 'PRIVATE-ORDER');
        $this->order($this->other, 'FF70', 'OTHER-ORDER', true);
        $this->actingAs($this->owner->refresh())->get('/dashboard')->assertOk()->assertSee('Ada notifikasi baru');
        $this->getJson('/notifikasi')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Pesanan sedang diproses')
            ->assertJsonPath('items.0.url', route('orders.show', $mine));
        app(TransactionProcessor::class)->process($mine->id);
        $this->getJson('/notifikasi')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Pesanan berhasil')
            ->assertDontSee(['PRIVATE-ORDER', 'OTHER-ORDER', '081234567890', 'destination', 'ref_id']);
    }

    public function test_access_page_displays_only_the_current_users_unexpired_devices_without_session_secrets(): void
    {
        $this->actingAs($this->owner)->get(route('member.sessions'))->assertOk()
            ->assertSee('Perangkat ini')->assertSee('Daftar perangkat lain tidak tersedia');
        $currentId = session()->getId();
        config(['session.driver' => 'database', 'session.lifetime' => 30]);
        foreach ([
            ['secret-other-browser', $this->owner->id, '203.0.113.11', 3],
            ['secret-expired-device', $this->owner->id, '203.0.113.12', 31],
            ['secret-different-user', $this->other->id, '203.0.113.13', 4],
            [$currentId, $this->owner->id, '203.0.113.14', 0],
        ] as [$id, $user, $ip, $minutes]) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $user, 'ip_address' => $ip,
                'user_agent' => 'Mozilla/5.0 (Android) Chrome/132.0 private-agent',
                'payload' => 'confidential-session-data', 'last_activity' => now()->subMinutes($minutes)->timestamp,
            ]);
        }
        $this->withCookie(config('session.cookie'), $currentId)->get(route('member.sessions'))->assertOk()
            ->assertSee('Chrome · Android')->assertSee('203.0.113.11')
            ->assertDontSee('203.0.113.12')->assertDontSee('203.0.113.13')->assertDontSee('203.0.113.14')
            ->assertDontSee('private-agent')->assertDontSee('secret-other-browser')
            ->assertDontSee($currentId)->assertDontSee('confidential-session-data');
    }

    public function test_activity_is_scoped_to_the_account_and_excludes_internal_events(): void
    {
        foreach ([[$this->owner, 'login.success', '192.0.2.1'], [$this->other, 'login.success', '192.0.2.2'], [$this->owner, 'bot.blocked', '192.0.2.3']] as [$user, $event, $ip]) {
            DB::table('security_events')->insert(['event' => $event, 'ip' => $ip, 'user_id' => $user->id, 'created_at' => now()]);
        }
        $this->actingAs($this->owner)->get('/profile/aktivitas')->assertOk()
            ->assertSeeText(['Berhasil masuk', '192.0.2.1'])->assertDontSee(['192.0.2.2', '192.0.2.3']);
    }

    public function test_store_name_is_optional_and_only_completed_orders_offer_a_customer_receipt(): void
    {
        app(WalletService::class)->creditDeposit($this->owner->id, 42, 100000);
        $order = $this->order($this->owner, 'FF70', 'PRIVATE-STORE-REF');
        $path = route('orders.show', $order->id);
        $fields = ['name' => 'Pemilik Toko', 'email' => $this->owner->email, 'whatsapp' => '081223445566'];
        $this->actingAs($this->owner->refresh());
        $this->get(route('profile.edit'))->assertSee('Ganti Nama & Toko')->assertSee('Nama toko (opsional)');
        $this->patch('/profile', [...$fields, 'store_name' => '<script>toko</script>'])->assertSessionHasErrors('store_name');
        $this->patch('/profile', [...$fields, 'store_name' => 'Toko Dian & Putra'])->assertSessionHasNoErrors();
        $this->patch('/profile', $fields)->assertSessionHasNoErrors();
        $this->assertSame('Toko Dian & Putra', $this->owner->refresh()->store_name);
        $this->get($path)->assertOk()->assertDontSee('Cetak struk')->assertDontSee('customer-receipt');

        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame('success', $order->refresh()->status);
        $html = $this->get($path)->assertOk()->assertSee('Cetak struk')->assertSee('Toko Dian & Putra')->getContent();
        $this->assertSame(1, preg_match('~<article class="customer-receipt"[^>]*>(.*?)</article>~s', $html, $match));
        $this->assertStringContainsString($order->trx_id, $match[1]);
        $this->assertStringContainsString($order->destination, $match[1]);
        foreach ([$order->ref_id, 'Rp'.number_format($order->price, 0, ',', '.'), 'Spesial', 'Basic', 'pemasok'] as $private) {
            $this->assertStringNotContainsString($private, $match[1]);
        }
        DB::table('transactions')->where('id', $order->id)->update(['needs_review' => true]);
        $this->get($path)->assertDontSee('Cetak struk')->assertDontSee('customer-receipt');
        $this->patch('/profile', [...$fields, 'store_name' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->owner->refresh()->store_name);
        $this->actingAs($this->other)->get($path)->assertNotFound();
    }

    public function test_callback_tester_is_local_and_cannot_change_wallet_or_level(): void
    {
        $this->actingAs($this->owner);
        foreach (['success', 'failed'] as $status) {
            $this->post('/integrasi/contoh-callback', ['action' => $status])->assertOk()->assertSee('DEV-'.strtoupper($status));
        }
        $this->post('/integrasi/contoh-callback', ['action' => 'pending'])->assertUnprocessable();
        $this->post('/integrasi/contoh-callback', ['action' => 'success', 'url' => 'https://example.test/'])->assertUnprocessable();
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertSame('basic', $this->owner->refresh()->h2h_level);
        $this->owner->forceFill(['status' => 'frozen'])->save();
        $this->post('/integrasi/contoh-callback', ['action' => 'success'])->assertForbidden();
        Http::assertNothingSent();
    }
}
