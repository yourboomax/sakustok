<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminCatalog;
use App\Services\AdminReconciliationService;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create(['role' => 'member']);
    }

    private function order(): Transaction
    {
        app(WalletService::class)->creditDeposit($this->member->id, 1, 30000);

        return app(TransactionService::class)->create($this->member, ['sku' => 'FF70', 'ref_id' => 'ADMIN-1', 'destination' => '0012345']);
    }

    public function test_reporting_never_loses_an_order_finalized_between_aggregate_reads(): void
    {
        $this->freezeTime();
        $order = $this->order();
        $day = now('Asia/Jakarta')->toDateString();
        $changed = false;
        DB::listen(function ($event) use (&$changed, $order) {
            if (! $changed && str_contains($event->sql, 'transactions') && str_contains($event->sql, 'finalized_at')) {
                $changed = true;
                // Simulasikan penyelesaian tepat sesudah pembacaan nominal sukses.
                $order->update(['status' => 'success', 'finalized_at' => now()]);
            }
        });
        $service = app(AdminReconciliationService::class);
        $service->record($day, $this->admin, 9000);
        $this->assertTrue($changed);
        $this->assertDatabaseHas('reconciliations', [
            'day' => $day, 'unresolved' => 1, 'expected' => 0, 'reported' => 9000,
        ]);
        $service->record($day);
        $this->assertDatabaseHas('reconciliations', [
            'day' => $day, 'unresolved' => 0, 'expected' => 9000, 'reported' => 9000,
        ]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'reconciliation.reported')->count());
    }

    public function test_daily_report_uses_wib_boundaries_and_excludes_sandbox_and_other_environments(): void
    {
        $order = $this->order();
        $start = now('Asia/Jakarta')->startOfDay();
        $day = $start->toDateString();
        foreach ([
            [-1, 'production', 'mock'], [0, 'production', 'mock'], [86399, 'production', 'mock'],
            [86400, 'production', 'mock'], [0, 'sandbox', 'sandbox'], [0, 'production', 'testing'],
        ] as $i => [$offset, $mode, $environment]) {
            $order->replicate()->fill([
                'ref_id' => 'R-'.$i, 'trx_id' => 'T-'.$i, 'status' => 'success', 'mode' => $mode,
                'environment' => $environment, 'finalized_at' => $start->copy()->utc()->addSeconds($offset),
            ])->save();
        }
        $order->update(['created_at' => $start->copy()->utc()->subSecond()]);
        app(AdminReconciliationService::class)->record($day);
        $this->assertDatabaseHas('reconciliations', [
            'day' => $day, 'unresolved' => 0, 'expected' => 18000, 'reported' => null,
        ]);
    }

    public function test_all_screens_are_restricted_and_render_including_attempt_details(): void
    {
        $order = $this->order();
        app(TransactionProcessor::class)->process($order->id);
        $product = Product::where('sku', 'FF70')->firstOrFail();
        $this->get('/admin')->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'frozen']))->get('/admin')->assertForbidden();
        $this->actingAs(User::factory()->unverified()->create(['role' => 'admin']))->get('/admin')->assertRedirect(route('verification.notice'));
        foreach (['', '/member', '/member/'.$this->member->id, '/transaksi', '/transaksi/'.$order->id, '/deposit', '/produk', '/produk/baru', '/produk/'.$product->id, '/produk/'.$product->id.'/seller', '/produk/'.$product->id.'/arsip', '/produk/seller', '/produk/arsip', '/kategori', '/margin', '/monitoring/log', '/rekonsiliasi', '/pengaturan', '/company', '/audit'] as $path) {
            $this->actingAs($this->member)->get('/admin'.$path)->assertForbidden()->assertDontSee('@demo');
            $this->actingAs($this->admin)->get('/admin'.$path)->assertOk()->assertSee('Operasional');
        }
        $this->get('/admin/transaksi/'.$order->id)->assertSee('@demo');
        $this->post('/admin/saldo')->assertSessionHas('notice');
        $this->get('/admin')->assertSee('Rp1.234.567');
        Http::assertNothingSent();
    }

    public function test_balance_adjustments_require_password_reason_and_unique_request(): void
    {
        $url = '/admin/member/'.$this->member->id;
        $input = ['action' => 'adjust', 'amount' => 10000, 'reason' => 'Koreksi transfer', 'request_id' => (string) Str::uuid(), 'password' => 'password', 'otp' => $this->otp($this->admin)];
        $this->actingAs($this->member)->post($url, $input)->assertForbidden();
        $this->actingAs($this->admin)->post($url, [...$input, 'otp' => null])->assertSessionHasErrors('otp');
        $this->actingAs($this->admin)->post($url, [...$input, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post($url, [...$input, 'reason' => ' '])->assertSessionHasErrors('reason');
        // Hanya pengajuan: saldo belum berubah. Kirim ulang request_id yang sama tidak menggandakan.
        $this->post($url, $input)->assertSessionHas('notice');
        $this->post($url, $input)->assertSessionHas('notice');
        $this->assertDatabaseCount('approval_requests', 1);
        $this->assertDatabaseCount('balance_mutations', 0);
        // Pengajuan kedua untuk member yang sama ditolak selama pengajuan pertama menunggu.
        $this->travel(61)->seconds();
        $this->post($url, [...$input, 'request_id' => (string) Str::uuid(), 'amount' => -11000, 'otp' => $this->otp($this->admin)])->assertSessionHasErrors('h2h');
        // Pengaju tidak bisa menyetujui sendiri; admin lain menyetujui. Lewati jendela throttle sensitif.
        $this->travel(61)->seconds();
        $this->approvePendingAs($this->admin)->assertSessionHasErrors('h2h');
        $this->approvePendingAs(User::factory()->create(['role' => 'admin']))->assertSessionHas('notice');
        $this->assertDatabaseHas('balances', ['amount' => 10000]);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertSame(['approval.approved', 'approval.proposed', 'balance.adjusted'], DB::table('audit_logs')->orderBy('action')->pluck('action')->all());
        $this->actingAs($this->admin)->get('/admin/audit')->assertSee('Koreksi transfer')->assertDontSee('password');
    }

    #[TestWith(['+500'])]
    #[TestWith([' 500 '])]
    #[TestWith(['-1'])]
    #[TestWith([''])]
    #[TestWith(['abc'])]
    #[TestWith(['1.000'])]
    #[TestWith(['1e3'])]
    #[TestWith([true])]
    #[TestWith([10000001])]
    #[TestWith(['00010000001'])]
    #[TestWith(['000+500'])]
    public function test_invalid_default_margin_json_never_breaks_cli_import(mixed $margin): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'default_margin'], ['value' => '700']);
        $this->actingAs($this->admin)->postJson('/admin/pengaturan', [
            'min_deposit' => 30000, 'default_margin' => $margin, 'password' => 'password',
        ])->assertUnprocessable()->assertJsonValidationErrors('default_margin');
        $this->assertDatabaseHas('settings', ['key' => 'default_margin', 'value' => '700']);
        $this->assertDatabaseMissing('settings', ['key' => 'min_deposit', 'value' => '30000']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'settings.updated']);
    }

    #[TestWith([0])]
    #[TestWith(['0'])]
    #[TestWith(['500'])]
    #[TestWith(['0', 255])]
    #[TestWith(['0', 256])]
    #[TestWith(['10000000', 256])]
    public function test_valid_default_margin_json_round_trips_through_import(int|string $margin, int $width = 0): void
    {
        $this->withoutExceptionHandling();
        $input = $width ? str_pad((string) $margin, $width, '0', STR_PAD_LEFT) : $margin;
        $this->actingAs($this->admin)->postJson('/admin/pengaturan', [
            'min_deposit' => 30000, 'default_margin' => $input, 'password' => 'password',
        ])->assertSessionHas('notice');
        $this->assertSame((string) $margin, DB::table('settings')->where('key', 'default_margin')->value('value'));
        $this->assertDatabaseHas('settings', ['key' => 'min_deposit', 'value' => '30000']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->artisan('h2h:import-all')->assertSuccessful();
        $this->assertSame((int) $margin, Product::where('sku', 'DEMO-TSEL20')->firstOrFail()->price->min_margin);
    }

    public function test_freeze_and_settings_affect_member_operations(): void
    {
        $url = '/admin/member/'.$this->member->id;
        $input = ['action' => 'freeze', 'reason' => 'Investigasi laporan', 'password' => 'password'];
        $this->actingAs($this->admin)->post($url, $input)->assertSessionHas('notice');
        $this->assertTrue($this->member->refresh()->isFrozen());
        $this->post($url, [...$input, 'action' => 'unfreeze'])->assertSessionHas('notice');
        $this->assertFalse($this->member->refresh()->isFrozen());
        $this->post('/admin/pengaturan', ['min_deposit' => 30000, 'default_margin' => 800, 'password' => 'password', 'trading_mode' => 'live'])->assertSessionHas('notice');
        $this->assertDatabaseMissing('settings', ['key' => 'trading_mode', 'value' => 'live']);
        $this->activateDeposits();
        $this->actingAs($this->member)->post('/deposit', ['method' => 'QRIS', 'amount' => 20000])->assertSessionHasErrors('amount');
        $this->get('/faq')->assertSee('Minimal deposit Rp30.000')
            ->assertSee('Deposit belum tersedia.')->assertDontSee('Buka menu Deposit');
    }

    public function test_refund_repairs_only_missing_failed_entry_without_modifying_status(): void
    {
        $order = $this->order();
        $url = '/admin/transaksi/'.$order->id;
        // Refund satu admin sudah dihapus. Pengajuan untuk pesanan pending ditolak.
        $this->actingAs($this->admin)->post($url, ['action' => 'refund', 'reason' => 'Perbaikan mutasi lama', 'password' => 'password'])
            ->assertSessionHasErrors('action');
        $this->proposeTransactionAction($this->admin, $order->id, 'transaction.refund')->assertSessionHasErrors('h2h');
        $this->assertSame('pending', $order->refresh()->status);
        $this->post($url, ['action' => 'flag', 'reason' => 'Cek koneksi', 'request_id' => (string) Str::uuid()])->assertSessionHas('notice');
        $this->assertTrue($order->refresh()->needs_review);
        $order->update(['status' => 'failed']);
        $this->proposeTransactionAction($this->admin, $order->id, 'transaction.refund')->assertSessionHas('notice');
        $this->approvePendingAs(User::factory()->create(['role' => 'admin']))->assertSessionHas('notice');
        $this->proposeTransactionAction($this->admin, $order->id, 'transaction.refund')->assertSessionHasErrors('h2h');
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertSame(30000, Balance::firstOrFail()->amount);
        $this->assertDatabaseCount('balance_mutations', 3);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval.approved']);
    }

    public function test_catalog_creation_and_seller_constraints(): void
    {
        $this->actingAs($this->admin)->post('/admin/kategori', ['slug' => 'gim', 'type' => 'game', 'name' => 'Gim'])->assertSessionHas('notice');
        $input = ['category_id' => Category::where('slug', 'gim')->value('id'), 'brand' => 'Uji', 'name' => 'Paket 1', 'needs_zone' => 0, 'status' => 'inactive', 'min_margin' => 500, 'price' => 10500, 'locked' => 1];
        $this->post('/admin/produk', ['sku' => 'P001', ...$input])->assertSessionHas('notice');
        $product = Product::where('sku', 'P001')->firstOrFail();
        $path = '/admin/produk/'.$product->id;
        $this->post($path, [...$input, 'status' => 'active'])->assertSessionHasErrors('h2h');
        $seller = ['cost' => 10000, 'priority' => 1, 'seller_name' => 'Uji', 'is_active' => 1, 'is_blocked' => 0, 'password' => 'password'];
        $this->post($path.'/seller', [...$seller, 'buyer_sku_code' => 'UJI001'])->assertSessionHas('notice');
        $this->post($path, [...$input, 'status' => 'active', 'price' => 10499])->assertSessionHasErrors('h2h');
        $this->post($path, [...$input, 'status' => 'active'])->assertSessionHas('notice');
        $id = $product->sellers()->firstOrFail()->id;
        $this->post($path.'/seller/'.$id, [...$seller, 'is_blocked' => 1])->assertSessionHas('notice');
        $this->assertSame('inactive', $product->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'seller.saved']);
    }

    public function test_seller_priority_restoration_records_before_and_after_and_never_changes_margin(): void
    {
        $product = Product::where('sku', 'ML86')->firstOrFail();
        $first = $product->sellers()->firstOrFail();
        $first->update(['priority' => 1]);
        $second = $product->sellers()->create([
            'supplier' => 'mock', 'buyer_sku_code' => 'RESTORE-SECOND', 'seller_name' => 'Demo Cadangan',
            'cost' => 8000, 'priority' => 2, 'is_active' => false, 'is_blocked' => true,
        ]);
        $margin = $product->price->min_margin;
        $catalog = app(AdminCatalog::class);
        $catalog->seller($this->admin, $product, [
            'cost' => $first->cost, 'priority' => 3, 'seller_name' => 'Demo lokal', 'is_active' => 1, 'is_blocked' => 0,
        ], $first);
        $this->assertDatabaseHas('seller_order_logs', ['product_id' => $product->id, 'supplier_product_id' => $first->id]);
        $log = DB::table('seller_order_logs')->where('supplier_product_id', $first->id)->orderByDesc('id')->first();
        $this->assertSame([1, 2], array_values(json_decode($log->before, true)));
        $this->assertSame([3, 2], array_values(json_decode($log->after, true)));
        $this->assertSame(3, $first->fresh()->priority);
        $url = '/admin/produk/'.$product->id.'/seller/restore';
        $input = ['log' => $log->id, 'reason' => 'Pulihkan konfigurasi', 'request_id' => (string) Str::uuid(), 'password' => 'password'];
        $this->actingAs($this->admin)->post($url, [...$input, 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->get('/admin/produk/'.$product->id.'/seller')->assertOk()->assertSee('Pulihkan prioritas');
        $this->post($url, $input)->assertSessionHas('notice');
        $this->assertDatabaseHas('audit_logs', ['action' => 'seller.priority.restored', 'request_id' => $input['request_id']]);
        $this->post($url, $input)->assertSessionHasErrors('h2h');
        $this->assertSame(1, $first->fresh()->priority);
        $this->assertSame($first->cost, $first->fresh()->cost);
        $this->assertTrue($second->refresh()->is_blocked);
        $this->assertSame($margin, $product->price()->firstOrFail()->min_margin);
        $this->assertDatabaseHas('audit_logs', ['action' => 'seller.priority.restored']);
        $this->assertCount(2, DB::table('seller_order_logs')->where('supplier_product_id', $first->id)->get());
    }

    public function test_reconciliation_and_moderation(): void
    {
        $order = $this->order();
        app(TransactionProcessor::class)->process($order->id);
        $day = now('Asia/Jakarta')->toDateString();
        $this->actingAs($this->admin)->post('/admin/rekonsiliasi', ['day' => $day, 'reported' => 9001])->assertSessionHas('notice');
        app(AdminReconciliationService::class)->record($day);
        $this->assertDatabaseHas('reconciliations', ['day' => $day, 'expected' => 9000, 'reported' => 9001]);
        $this->get('/admin/rekonsiliasi')->assertOk()->assertSee('Selisih Rp-1');
        $this->post('/admin/company', ['address' => 'Alamat contoh', 'hotline' => null, 'support_email' => 'help@example.test'])->assertSessionHas('notice');
        $this->get('/kontak')->assertSee('help@example.test');
        $this->actingAs($this->member)->post('/testimoni', ['display_name' => 'Uji', 'quote' => 'Ulasan moderasi', 'consent' => '1']);
        $this->get('/testimoni')->assertDontSee('Ulasan moderasi');
        $this->actingAs($this->admin)->get('/admin/company')->assertOk()->assertSee('Ulasan moderasi');
        $this->post('/admin/company/publish/1')->assertSessionHas('notice');
        $this->get('/testimoni')->assertSee('Ulasan moderasi');
    }
}
