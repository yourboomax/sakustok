<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminDepositExportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = [
        'tanggal', 'merchant_ref', 'gateway_ref', 'member', 'email', 'metode', 'nominal', 'biaya',
        'status', 'perlu_tinjauan', 'batas_waktu', 'dibayar',
    ];

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create(['name' => 'Dewi Ayu', 'email' => 'dewi@example.com']);
        $this->withoutVite();
    }

    private function deposit(string $reference, string $utc, array $attributes = []): void
    {
        $this->makeDeposit($attributes + [
            'merchant_ref' => $reference, 'user_id' => $this->member->id,
            'created_at' => $utc, 'expired_at' => '2026-12-20 18:00:00',
        ]);
    }

    private function csv(array $filters = []): array
    {
        $response = $this->get(route('admin.deposits.export', $filters))->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $response->assertDownload('deposit-admin-'.now('Asia/Jakarta')->format('Ymd-His').'.csv');
        $file = fopen('php://temp', 'w+');
        fwrite($file, $response->streamedContent());
        rewind($file);
        $this->assertSame(self::HEADER, fgetcsv($file, null, ',', '"', ''));
        $rows = [];
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($file);

        return $rows;
    }

    public function test_list_and_export_use_inclusive_wib_creation_dates_and_allow_one_sided_ranges(): void
    {
        $this->freezeSecond();
        $this->actingAs($this->admin);
        $this->deposit('SEBELUM', '2026-12-19 16:59:59');
        $this->deposit('AWAL', '2026-12-19 17:00:00');
        $this->deposit('AKHIR', '2026-12-20 16:59:59');
        $this->deposit('SESUDAH', '2026-12-20 17:00:00');
        $range = ['from' => '2026-12-20', 'until' => '2026-12-20'];
        foreach ([
            [$range, ['AKHIR', 'AWAL']],
            [['from' => $range['from']], ['SESUDAH', 'AKHIR', 'AWAL']],
            [['until' => $range['until']], ['AKHIR', 'AWAL', 'SEBELUM']],
            [['until' => '2026-12-18'], []],
        ] as [$filters, $expected]) {
            $page = $this->get(route('admin.deposits.index', $filters))->assertOk()
                ->assertSeeText(['Dari tanggal', 'Sampai tanggal', 'Unduh CSV']);
            $this->assertSame($expected, $page->viewData('deposits')->pluck('merchant_ref')->all());
            $this->assertSame($expected, array_column($this->csv($filters), 1));
        }
        $this->assertSame(['2026-12-20 23:59:59', '2026-12-20 00:00:00'], array_column($this->csv($range), 0));
    }

    public function test_download_link_keeps_search_status_review_and_dates_but_not_pagination_or_unknown_parameters(): void
    {
        $this->freezeSecond();
        $this->actingAs($this->admin);
        $filters = ['q' => 'CARI', 'status' => 'paid', 'from' => '2026-12-20', 'until' => '2026-12-21', 'review' => '1'];
        $paid = ['status' => 'paid', 'needs_review' => true, 'paid_at' => '2026-12-21 18:00:00', 'fee' => 1250];
        $utc = '2026-12-20 17:00:00';
        $this->deposit('CARI-1', $utc, $paid);
        $this->deposit('GATEWAY', $utc, ['gateway_ref' => 'CARI'] + $paid);
        $this->deposit('LAIN', $utc, $paid);
        $this->deposit('CARI-TANPA-TINJAUAN', $utc, ['needs_review' => false] + $paid);
        $this->deposit('CARI-GAGAL', $utc, ['status' => 'failed'] + $paid);
        $this->deposit('CARI-LAMA', '2026-12-19 16:59:59', $paid);
        $page = $this->get(route('admin.deposits.index', $filters + ['page' => 1, 'lain' => 'abaikan']))->assertOk()
            ->assertSee(route('admin.deposits.export', $filters))->assertSeeText('21/12/2026 00:00 WIB');
        $this->assertSame(['GATEWAY', 'CARI-1'], $page->viewData('deposits')->pluck('merchant_ref')->all());
        $rows = $this->csv($filters);
        $this->assertSame(['GATEWAY', 'CARI-1'], array_column($rows, 1));
        $this->assertSame([
            '2026-12-21 00:00:00', 'GATEWAY', 'CARI', 'Dewi Ayu', 'dewi@example.com', 'QRIS', '50000', '1250',
            'paid', 'Ya', '2026-12-21 01:00:00', '2026-12-22 01:00:00',
        ], $rows[0]);
        $this->assertSame('', $rows[1][2]);
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    public function test_csv_quotes_text_and_neutralizes_formulas_including_leading_whitespace(): void
    {
        $this->freezeSecond();
        $this->actingAs($this->admin);
        $this->member->update(['name' => " \t=SUM(1,2)", 'email' => '+member@example.com']);
        $reference = "REF, \"bagian\"\nbaris berikut";
        $this->deposit($reference, '2026-12-19 17:00:00', [
            'gateway_ref' => '-1+2', 'method' => '@FORMULA', 'invoice_mac' => 'rahasia',
            'checkout_url' => 'https://example.test/bayar/rahasia',
        ]);
        $this->deposit('=1+1', '2026-12-19 17:00:01');
        $rows = $this->csv();
        $this->assertCount(2, $rows);
        $this->assertSame("'=1+1", $rows[0][1]);
        $this->assertSame([
            '2026-12-20 00:00:00', $reference, "'-1+2", "' \t=SUM(1,2)", "'+member@example.com",
            "'@FORMULA", '50000', '0', 'unpaid', 'Tidak', '2026-12-21 01:00:00', '',
        ], $rows[1]);
    }

    public function test_csv_exports_all_matching_pages_in_descending_order_across_batches(): void
    {
        $this->freezeSecond();
        $this->actingAs($this->admin);
        foreach (array_chunk(range(1, 501), 50) as $ids) {
            DB::table('deposits')->insert(array_map(fn ($i) => [
                'user_id' => $this->member->id, 'merchant_ref' => 'DEP-'.$i, 'method' => 'QRIS', 'environment' => 'mock',
                'amount' => 10000, 'status' => 'expired', 'expired_at' => now(), 'created_at' => now()->subHour(),
            ], $ids));
        }
        $this->deposit('LAIN', '2026-12-20 17:00:00');
        $filters = ['status' => 'expired', 'page' => 2];
        $page = $this->get(route('admin.deposits.index', $filters))->assertOk()->viewData('deposits');
        $this->assertCount(20, $page);
        $this->assertSame(501, $page->total());
        $this->assertSame(array_map(fn ($i) => 'DEP-'.$i, range(501, 1)), array_column($this->csv($filters), 1));
    }

    public function test_list_and_export_reject_reversed_or_invalid_dates_and_invalid_status(): void
    {
        $this->actingAs($this->admin);
        foreach (['/admin/deposit', '/admin/deposit/unduh'] as $path) {
            $this->get($path.'?from=2026-12-21&until=2026-12-20')->assertSessionHasErrors('until');
            $this->get($path.'?from=2026-02-30&until=invalid&status=success')->assertSessionHasErrors(['from', 'until', 'status']);
        }
    }

    public function test_only_verified_active_admins_can_export_and_the_limit_is_ten_per_minute(): void
    {
        $this->freezeSecond();
        $url = '/admin/deposit/unduh';
        $this->get($url)->assertNotFound();
        $this->actingAs($this->member)->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'frozen']))->get($url)->assertForbidden();
        $this->actingAs(User::factory()->unverified()->create(['role' => 'admin']))->get($url)->assertRedirect(route('verification.notice'));
        $this->actingAs($this->admin);
        for ($i = 0; $i < 10; $i++) {
            $this->get($url)->assertOk();
        }
        $this->get($url.'?status=paid')->assertTooManyRequests();
        $this->get('/admin/deposit')->assertOk();
        $this->get('/admin/transaksi/unduh')->assertOk();
        $this->travel(61)->seconds();
        $this->get($url)->assertOk();
    }
}
