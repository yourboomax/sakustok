<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAnnouncementsAndFinanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function publish(array $values = []): Announcement
    {
        return Announcement::create([...([
            'title' => 'Pemeliharaan malam', 'body' => 'Sistem berhenti pukul 23.00 WIB.',
            'level' => 'pemeliharaan', 'is_published' => true, 'published_at' => now()->subMinute(),
            'author_id' => $this->admin->id,
        ]), ...$values]);
    }

    public function test_admin_can_create_and_edit_announcements_with_audit_fields(): void
    {
        $this->actingAs($this->admin)->get('/admin/pengumuman')->assertOk()->assertSeeText('Belum ada pengumuman.');

        $this->actingAs($this->admin)->post('/admin/pengumuman', [
            'title' => 'Info deposit', 'body' => 'Kanal QRIS aktif.', 'level' => 'info', 'is_published' => '1',
        ])->assertRedirect()->assertSessionHas('notice', 'Pengumuman dibuat.');
        $announcement = Announcement::sole();
        $this->assertTrue($announcement->is_published);
        $this->assertNotNull($announcement->published_at);
        $this->assertSame($this->admin->id, $announcement->author_id);

        $this->actingAs($this->admin)->post('/admin/pengumuman/'.$announcement->id, [
            'title' => 'Info deposit (revisi)', 'body' => 'Kanal QRIS dan VA aktif.', 'level' => 'penting',
        ])->assertRedirect()->assertSessionHas('notice', 'Pengumuman diperbarui.');
        $announcement->refresh();
        $this->assertFalse($announcement->is_published);
        $this->assertNull($announcement->published_at);
        $this->assertSame('penting', $announcement->level);
    }

    public function test_wib_is_round_tripped_and_expires_at_the_exact_utc_boundary(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 16:59:59', 'UTC'));
        $this->actingAs($this->admin)->post('/admin/pengumuman', [
            'title' => 'Info deposit', 'body' => 'Kanal QRIS aktif.', 'level' => 'info', 'is_published' => '1',
            'active_until' => '2026-12-26T00:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-25 17:00:00', Announcement::visible()->sole()->active_until->toDateTimeString());
        $this->get('/admin/pengumuman')->assertSee('2026-12-26T00:00')->assertSee('Pengumuman');
        $this->travel(1)->second();
        $this->assertFalse(Announcement::visible()->exists());
    }

    public function test_announcement_validation_rejects_unknown_level(): void
    {
        $this->actingAs($this->admin)->post('/admin/pengumuman', [
            'title' => 'X', 'body' => 'Y', 'level' => 'darurat',
        ])->assertSessionHasErrors('level');
        $this->assertSame(0, Announcement::count());
    }

    public function test_only_published_unexpired_announcements_reach_members(): void
    {
        $member = User::factory()->create();
        $member->forceFill(['email_verified_at' => now()])->save();
        $visible = $this->publish();
        $this->publish(['title' => 'Draf tersembunyi', 'is_published' => false, 'published_at' => null]);
        $this->publish(['title' => 'Sudah kedaluwarsa', 'active_until' => now()->subHour()]);
        $this->publish(['title' => 'Terbit nanti', 'published_at' => now()->addDay()]);

        $html = $this->actingAs($member)->get('/dashboard')->assertOk()->getContent();
        $this->assertStringContainsString($visible->title, $html);
        $this->assertStringNotContainsString('Draf tersembunyi', $html);
        $this->assertStringNotContainsString('Sudah kedaluwarsa', $html);
        $this->assertStringNotContainsString('Terbit nanti', $html);
    }

    public function test_member_cannot_manage_announcements(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->get('/admin/pengumuman')->assertForbidden();
        $this->actingAs($member)->post('/admin/pengumuman', ['title' => 'X', 'body' => 'Y', 'level' => 'info'])->assertForbidden();
        $this->assertSame(0, Announcement::count());
    }

    public function test_admin_dashboard_shows_finance_kpi_only_for_successful_orders(): void
    {
        // Di Jakarta sudah 2 Januari. Di UTC masih 1 Januari.
        $this->travelTo(now('UTC')->setDate(2027, 1, 1)->setTime(17, 5));
        $member = User::factory()->create();
        $product = DB::table('products')->value('id');
        $rows = [
            ['2026-12-31 16:59:59', 'success', 50000, 49000], // Desember WIB
            ['2026-12-31 17:00:00', 'success', 15001, 12000], // Awal Januari WIB
            ['2027-01-01 16:59:59', 'success', 20000, 19000],
            ['2027-01-01 17:00:00', 'success', 30500, 28003], // Awal hari ini WIB
            ['2027-01-01 17:01:00', 'pending', 11000, 10000],
            ['2027-01-01 17:02:00', 'failed', 18000, 16000],
        ];
        foreach ($rows as $id => [$created, $status, $price, $cost]) {
            $order = DB::table('transactions')->insertGetId([
                'user_id' => $member->id, 'product_id' => $product, 'sku' => 'KPI',
                'trx_id' => 'KPI-'.$id, 'ref_id' => 'KPI-'.$id, 'destination' => 'TEST',
                'environment' => 'mock', 'mode' => 'production', 'status' => $status,
                'price' => $price, 'cost' => $cost, 'max_cost' => $price,
                'created_at' => '2026-12-30 10:00:00', 'finalized_at' => $status === 'pending' ? null : $created,
            ]);
            if ($status === 'success') {
                // Setiap pesanan production didebit saat dibuat.
                DB::table('balance_mutations')->insert([
                    'user_id' => $member->id, 'type' => 'purchase', 'amount' => -$price, 'balance_after' => 0,
                    'reference_type' => 'transaction', 'reference_id' => $order, 'created_at' => $created,
                ]);
                DB::table('audit_logs')->insert([
                    'action' => 'transaction.success_review', 'subject_type' => 'transaction', 'subject_id' => $order,
                    'after' => json_encode(['issues' => ['price' => 'unverified']]), 'created_at' => $created,
                ]);
            }
        }

        $this->actingAs($this->admin);
        foreach (['today' => [30500, 28003, 2497], 'month' => [65501, 59003, 6498]] as $period => [$sales, $cost, $profit]) {
            $page = $this->get('/admin?period='.$period)->assertOk()->assertSeeText('Laba sementara');
            $data = $page->viewData('finance');
            $this->assertSame([$sales, $cost, $profit, 0], [$data['revenue'], $data['estimatedCost'], $data['provisionalProfit'], $data['verifiedProfit']]);
            $page->assertSeeTextInOrder(array_map(fn ($n) => 'Rp'.number_format($n, 0, ',', '.'), [$sales, $cost, $profit]));
        }
    }

    public function test_dashboard_is_admin_only_validates_dates_and_never_updates_financial_state(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        $this->actingAs($this->admin);
        $this->get('/admin?period=invalid')->assertSessionHasErrors('period');
        $this->get('/admin?from=2027-02-30&until=2027-03-01')->assertSessionHasErrors('from');
        $this->get('/admin?from=2027-03-01&until=2027-02-01')->assertSessionHasErrors('until');
        $this->get('/admin?from=2027-01-01&until=2027-02-01')->assertSessionHasErrors('until');
        DB::table('settings')->where('key', 'trading_mode')->delete();
        $writes = [];
        DB::listen(function ($event) use (&$writes) {
            if (preg_match('/^\s*(update|delete|insert|replace)/i', $event->sql) && preg_match('/transactions|evidence|attempts|balance|audit_logs|approval|settings|deposits|reconciliations|webhook/i', $event->sql)) {
                $writes[] = $event->sql;
            }
        });
        $this->get('/admin?from=2027-01-01&until=2027-01-31')->assertOk()
            ->assertSeeText(['Hari ini', 'Kemarin', '7 hari terakhir', '30 hari terakhir', 'Bulan ini', 'Bulan lalu', 'Tidak tersedia']);
        $this->assertSame([], $writes);
    }

    public function test_financial_pages_share_a_rate_limit(): void
    {
        $this->actingAs($this->admin);
        foreach (range(1, 15) as $i) {
            $this->get('/admin')->assertOk();
            $this->get('/admin/rekonsiliasi')->assertOk();
        }
        $this->get('/admin')->assertTooManyRequests();
        $this->get('/admin/rekonsiliasi')->assertTooManyRequests();
        $this->travel(61)->seconds();
        $this->get('/admin')->assertOk();
    }

    public function test_cost_queue_page_is_bounded_before_any_report_query(): void
    {
        $this->actingAs($this->admin);
        $unions = 0;
        DB::listen(function ($query) use (&$unions) {
            $unions += str_contains($query->sql, 'union all') ? 1 : 0;
        });
        foreach (['1000000', '201', '0', '-1', 'abc'] as $page) {
            $this->get('/admin/rekonsiliasi?cost_page='.$page)->assertRedirect()->assertSessionHasErrors('cost_page');
        }
        $this->assertSame(0, $unions);
        $this->get('/admin/rekonsiliasi?cost_page=2')->assertOk()->assertDontSeeText('Ini halaman terakhir');
        $this->get('/admin/rekonsiliasi?cost_page=200')->assertOk()->assertSeeText('Ini halaman terakhir');
        $this->assertSame(2, $unions);
    }

    public function test_admin_transaction_filters_accept_dates_and_sandbox_and_export_csv(): void
    {
        $this->actingAs($this->admin)->get('/admin/transaksi?from=2026-12-01&until=2026-12-31&mode=sandbox')->assertOk()
            ->assertSeeText('Dari tanggal')->assertSeeText('Development');
        $this->actingAs($this->admin)->get('/admin/transaksi?from=2026-12-31&until=2026-12-01')->assertSessionHasErrors('until');

        $csv = $this->actingAs($this->admin)->get('/admin/transaksi/unduh?from=2026-12-01&until=2026-12-31')
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringStartsWith('tanggal,trx_id,ref_id,member,sku,tujuan,zona,harga,modal,status,sn', $csv->streamedContent());
    }

    public function test_member_cannot_export_admin_csv(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/transaksi/unduh')->assertForbidden();
    }
}
