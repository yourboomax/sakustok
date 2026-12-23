<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminAudit;
use App\Services\CatalogSyncService;
use App\Services\ImportAllCatalogOffers;
use App\Services\Suppliers\SupplierDriver;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyCategoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/katalog/kurasi';

    private Product $product;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->mock(SupplierDriver::class)->shouldReceive('pricelist')->andReturn([[
            'buyer_sku_code' => 'travel5', 'product_name' => '5 GB 30 hari', 'category' => 'eSIM',
            'brand' => 'Travel', 'seller_name' => 'Uji', 'price' => 12500,
            'buyer_product_status' => true, 'seller_product_status' => true, 'unlimited_stock' => true,
        ]]);
        app(CatalogSyncService::class)->run();
        app(ImportAllCatalogOffers::class)->import(null, 500);
        $this->product = Product::sole();
        $this->product->update([
            'category_id' => Category::create(['name' => 'eSIM', 'slug' => 'esim', 'type' => 'ppob'])->id,
            'status' => 'active', 'locked' => false, 'input_profile' => 'numeric',
        ]);
    }

    private function preview(): array
    {
        $response = $this->actingAs($this->admin)->get(self::URL)->assertOk()->assertSee('TRAVEL5')
            ->assertSee('5 GB 30 hari')->assertSee('eSIM')->assertSee('Rp13.000')->assertSee('Rp12.500');
        $row = $response->viewData('rows')->first();
        $this->assertNotEmpty($row->token);

        return ['offer_id' => $row->offer_id, 'token' => $row->token, 'sku' => 'TRAVEL5', 'reason' => 'Kategori asing diverifikasi dari daftar pemasok',
            'password' => 'password', 'verified' => '1'];
    }

    public function test_read_only_preview_then_single_audited_hold_preserves_history_and_pricing(): void
    {
        Queue::fake();
        $member = User::factory()->create();
        app(WalletService::class)->creditDeposit($member->id, 1, 20000);
        $order = app(TransactionService::class)->create($member, [
            'ref_id' => 'OLD', 'sku' => 'TRAVEL5', 'destination' => '08123456789',
        ]);
        $product = $this->product;
        $seller = $product->sellers->sole()->getAttributes();
        $price = $product->price->getAttributes();
        $this->actingAs($member)->get(self::URL)->assertForbidden();
        $this->post(self::URL.'/'.$product->id)->assertForbidden();
        $writes = [];
        DB::listen(function ($event) use (&$writes) {
            if (preg_match('/^\s*(insert|delete|update|replace|alter|create)\b/i', $event->sql)) {
                $writes[] = $event->sql;
            }
        });
        $data = $this->preview();
        $this->assertSame([], $writes);
        $url = self::URL.'/'.$product->id;
        $this->post($url, [...$data, 'password' => 'salah', 'verified' => '0', 'reason' => ' '])
            ->assertSessionHasErrors(['password', 'verified', 'reason']);
        $this->post($url, [...$data, 'sku' => 'LAIN'])->assertSessionHasErrors('h2h');
        $this->assertSame('active', $product->refresh()->status);
        $this->post($url, $data)->assertSessionHas('notice');
        $this->post($url, $data)->assertSessionHasErrors('h2h');
        $audit = DB::table('audit_logs')->where('action', 'product.category_held')->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame($product->id, $audit->subject_id);
        $this->assertSame($data['reason'], json_decode($audit->after, true)['reason']);
        $this->assertSame($product->category_id, json_decode($audit->before, true)['category_id']);
        app(CatalogSyncService::class)->run();
        $this->assertNull($product->refresh()->category_id);
        $this->assertSame('inactive', $product->status);
        $this->assertTrue($product->locked);
        $this->assertFalse($product->resume_on_sync);
        $this->assertSame($price, $product->price->getAttributes());
        $this->assertSame($seller, $product->sellers->sole()->getAttributes());
        $this->assertSame($order->fresh()->only(['sku', 'price', 'status']), ['sku' => 'TRAVEL5', 'price' => 13000, 'status' => 'pending']);
        $this->assertDatabaseCount('balance_mutations', 2);
        Http::assertNothingSent();
    }

    public function test_preview_does_not_initialize_a_missing_mode(): void
    {
        DB::table('settings')->where('key', 'trading_mode')->delete();
        $this->actingAs($this->admin)->get(self::URL)->assertOk()
            ->assertSee('Kategori pemasok perlu kurasi')->assertDontSee('name="token"', false);
        $this->assertDatabaseMissing('settings', ['key' => 'trading_mode']);
    }

    public function test_failed_audit_rolls_back_category_and_pause(): void
    {
        $data = $this->preview();
        DB::connection()->beforeExecuting(function ($query) {
            if (str_starts_with($query, 'insert') && str_contains($query, 'audit_logs')) {
                throw new \RuntimeException('Audit gagal');
            }
        });
        try {
            app(\App\Services\LegacyCategoryReview::class)->hold($this->admin, $this->product->id, $data);
            $this->fail('Koreksi tanpa audit diterima.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Audit gagal', $error->getMessage());
        }
        $this->assertSame('active', $this->product->refresh()->status);
        $this->assertFalse($this->product->locked);
        $this->assertNotNull($this->product->category_id);
    }

    public static function exclusions(): array
    {
        return array_map(fn ($case) => [$case], ['locked', 'disturbed', 'archived', 'mapped', 'manual', 'category',
            'sync', 'price', 'seller', 'name', 'token', 'different-environment', 'multiple']);
    }

    #[DataProvider('exclusions')]
    public function test_protected_or_changed_entries_cannot_be_corrected(string $case): void
    {
        $data = $this->preview();
        $p = $this->product;
        match ($case) {
            'locked' => $p->update(['locked' => true]),
            'disturbed' => $p->update(['status' => 'disturbed']),
            'archived' => $p->delete(),
            'mapped' => AdminAudit::record($this->admin, 'catalog.imported', 'product', $p->id, [], []),
            'manual' => AdminAudit::record($this->admin, 'seller.saved', 'supplier_product', $p->sellers->sole()->id, [], []),
            'category' => $p->category->update(['type' => 'data']),
            'sync' => app(CatalogSyncService::class)->run(),
            'price' => $p->price->update(['price' => 13300]),
            'seller' => $p->sellers->sole()->update(['cost' => 13500]),
            'name' => $p->update(['name' => 'Nama manual']),
            'token' => $data['token'] = str_repeat('a', 64),
            'different-environment' => $p->update(['environment' => 'live']),
            'multiple' => $p->sellers()->create(['supplier' => 'mock', 'buyer_sku_code' => 'ALT', 'cost' => 12000]),
        };
        $before = $p->refresh()->getAttributes();
        $this->post(self::URL.'/'.$p->id, $data)->assertSessionHasErrors('h2h');
        $this->assertSame($before, $p->refresh()->getAttributes());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.category_held']);
        if (! in_array($case, ['sync', 'price', 'token'], true)) {
            $this->get(self::URL)->assertOk()->assertDontSee('name="token"', false);
        }
    }
}
