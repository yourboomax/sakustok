<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\Announcement;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogSyncService;
use App\Services\FraudMonitor;
use App\Services\ImportAllCatalogOffers;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\LiveOrderScenario;
use Tests\TestCase;
use Throwable;

/** Mutasi batch: audit atomik per potongan, pencabutan akses di tengah proses, dan antrean sync. */
class AdminBatchAtomicityTest extends TestCase
{
    use LiveOrderScenario, RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
        $this->actor = $this->admin();
    }

    /** Jalankan $then saat audit $action ke-$nth akan ditulis. */
    private function onAudit(string $action, int $nth, Closure $then): void
    {
        $seen = 0;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use ($action, $nth, $then, &$seen) {
            if (str_contains($sql, 'insert into') && str_contains($sql, 'audit_logs') && in_array($action, $bindings, true) && ++$seen === $nth) {
                $then();
            }
        });
    }

    private function fails(Closure $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $error) {
            return $error;
        }
        $this->fail('Tindakan harus gagal.');
    }

    /** 250 deposit bertanda tinjauan menghasilkan tiga potongan alert: 100, 100, 50. */
    private function signals(): void
    {
        $now = now();
        DB::table('deposits')->insert(array_map(fn ($i) => [
            'user_id' => $this->member->id, 'environment' => 'live', 'merchant_ref' => 'DEP-'.$i, 'method' => 'QRIS', 'amount' => 50000,
            'fee' => 0, 'status' => 'paid', 'needs_review' => true, 'expired_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ], range(1, 250)));
    }

    public function test_scan_stops_at_the_batch_after_access_is_revoked(): void
    {
        $this->signals();
        // Akses dicabut saat potongan pertama selesai diaudit. Potongan berikutnya membaca ulang akun.
        $revoked = false;
        DB::listen(function ($query) use (&$revoked) {
            if (! $revoked && str_contains($query->sql, 'audit_logs') && in_array('monitor.scan_batch', $query->bindings, true)) {
                $revoked = true;
                User::whereKey($this->actor->id)->update(['role' => 'member']);
            }
        });
        $this->fails(fn () => app(FraudMonitor::class)->scan($this->actor));
        $this->assertSame([100, 1, 0], [DB::table('fraud_alerts')->count(), $this->audits('monitor.scan_batch'), $this->audits('monitor.scan')]);
    }

    public function test_scan_batch_rolls_back_with_its_audit(): void
    {
        $this->signals();
        $this->onAudit('monitor.scan_batch', 2, fn () => throw new RuntimeException('Audit gagal'));
        $this->assertSame('Audit gagal', $this->fails(fn () => app(FraudMonitor::class)->scan($this->actor))->getMessage());
        // Potongan pertama tersimpan dan teraudit. Potongan kedua hilang seluruhnya.
        $this->assertSame([100, 1, 0], [DB::table('fraud_alerts')->count(), $this->audits('monitor.scan_batch'), $this->audits('monitor.scan')]);
        // Kunci pemindaian dilepas. Pemindaian berikutnya melengkapi tanpa duplikat.
        app(FraudMonitor::class)->scan($this->actor);
        $this->assertSame([250, 3, 1], [DB::table('fraud_alerts')->count(), $this->audits('monitor.scan_batch'), $this->audits('monitor.scan')]);
    }

    private function offers(int $count): void
    {
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'mock']);
        config(['h2h.driver' => 'mock', 'h2h.testing' => true]);
        $sync = DB::table('catalog_syncs')->insertGetId(['source' => 'mock', 'environment' => 'mock', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalog_offers')->insert(array_map(fn ($i) => [
            'catalog_sync_id' => $sync, 'source' => 'mock', 'environment' => 'mock', 'buyer_sku_code' => 'BATCH-'.$i,
            'product_name' => 'Produk '.$i, 'brand' => 'Mobile Legends', 'category' => 'Games', 'seller_name' => 'S', 'cost' => 10000,
            'available' => true, 'created_at' => now(), 'updated_at' => now(),
        ], range(1, $count)));
    }

    public static function interruptions(): iterable
    {
        yield 'akses dicabut' => [true];
        yield 'audit gagal' => [false];
    }

    #[DataProvider('interruptions')]
    public function test_import_keeps_only_audited_batches_when_interrupted(bool $revoke): void
    {
        $this->offers(250);
        if ($revoke) {
            $revoked = false;
            DB::listen(function ($query) use (&$revoked) {
                if (! $revoked && str_contains($query->sql, 'audit_logs') && in_array('catalog.import_batch', $query->bindings, true)) {
                    $revoked = true;
                    User::whereKey($this->actor->id)->update(['status' => 'frozen']);
                }
            });
        } else {
            $this->onAudit('catalog.import_batch', 2, fn () => throw new RuntimeException('Audit gagal'));
        }
        $this->fails(fn () => app(ImportAllCatalogOffers::class)->import($this->actor, 500));
        $this->assertSame([200, 1, 0], [Product::where('sku', 'like', 'BATCH-%')->count(), $this->audits('catalog.import_batch'), $this->audits('catalog.imported_all')]);
        $batch = json_decode(DB::table('audit_logs')->where('action', 'catalog.import_batch')->value('after'), true);
        $this->assertSame(200, $batch['created']);
    }

    public function test_catalog_sync_makes_no_supplier_request_without_its_start_audit(): void
    {
        config(['h2h.username' => 'buyer-a', 'h2h.catalog_driver' => 'digiflazz', 'h2h.catalog_key' => 'dummy']);
        Http::fake();
        $this->onAudit('catalog.sync_started', 1, fn () => throw new RuntimeException('Audit gagal'));
        $this->assertSame('Audit gagal', $this->fails(fn () => app(CatalogSyncService::class)->run($this->actor))->getMessage());
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('catalog_syncs')->count());
    }

    public function test_catalog_sync_result_rolls_back_with_its_audit(): void
    {
        $this->offers(0);
        $offers = DB::table('catalog_offers')->orderBy('id')->get();
        $products = Product::orderBy('id')->get()->toArray();
        $this->onAudit('catalog.synced', 1, fn () => throw new RuntimeException('Audit gagal'));
        $this->assertRefused('99', fn () => app(CatalogSyncService::class)->run($this->actor));
        // Kegagalan tetap tercatat. Tidak ada penawaran yang tersimpan sebagian.
        $this->assertEquals($offers, DB::table('catalog_offers')->orderBy('id')->get());
        $this->assertSame($products, Product::orderBy('id')->get()->toArray());
        $this->assertSame([1, 1], [$this->audits('catalog.sync_started'), $this->audits('catalog.failed')]);
        $this->assertSame('failed', DB::table('catalog_syncs')->orderByDesc('id')->value('status'));
    }

    public function test_announcement_and_its_audit_roll_back_together(): void
    {
        $this->onAudit('announcement.saved', 1, fn () => throw new RuntimeException('Audit gagal'));
        $count = Announcement::count();
        $this->actingAs($this->actor)->post(route('admin.announcements.save'), [
            'title' => 'Pemeliharaan', 'body' => 'Layanan berhenti sebentar.', 'level' => 'info', 'is_published' => '1',
        ])->assertStatus(500);
        $this->assertSame([$count, 0], [Announcement::count(), $this->audits('announcement.saved')]);
    }

    // ---------------------------------------------------------------- driver sync

    public function test_sync_driver_refuses_a_locked_check_job_loudly(): void
    {
        $this->supplier(fn ($request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->travel(16)->minutes();
        Queue::fake()->except([ProcessTransaction::class]);
        config(['queue.default' => 'sync']);
        $lock = Cache::lock(ProcessTransaction::lockKey($this->order->id), 90);
        $this->assertTrue($lock->get());
        // Driver sync tidak menjalankan ulang job yang dirilis, jadi pemanggil diberi tahu dan tidak ada POST.
        $this->assertRefused('29', fn () => ProcessTransaction::dispatchSync($this->order->id, $attempt->id));
        $this->assertCount(1, $this->posts);
        $this->assertMoney('pending', 0);
        $lock->release();
        ProcessTransaction::dispatchSync($this->order->id, $attempt->id);
        $this->assertCount(2, $this->posts);
        $this->assertSame($this->posts[0]['ref_id'], $this->posts[1]['ref_id']);
    }
}
