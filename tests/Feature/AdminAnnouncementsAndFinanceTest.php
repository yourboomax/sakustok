<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->actingAs($this->admin)->get('/admin')->assertOk()
            ->assertSeeText('Omzet Hari ini')->assertSeeText('Omzet Bulan ini')->assertSeeText('Laba');
    }

    public function test_admin_transaction_filters_accept_dates_and_sandbox_and_export_csv(): void
    {
        $this->actingAs($this->admin)->get('/admin/transaksi?from=2026-12-01&until=2026-12-31&mode=sandbox')->assertOk()
            ->assertSeeText('Dari tanggal')->assertSeeText('Sandbox');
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
