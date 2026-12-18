<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogService;
use App\Services\CatalogSyncService;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function development(): void
    {
        config(['h2h.catalog_driver' => 'digiflazz', 'h2h.username' => 'buyer-test', 'h2h.key' => 'key-test']);
    }

    private function offer(string $code = 'D1', int|string $cost = 12000): array
    {
        return [
            'buyer_sku_code' => $code, 'product_name' => 'Produk Pemasok', 'category' => 'Games',
            'brand' => 'Mobile Legends', 'seller_name' => 'Seller Khusus', 'price' => $cost,
            'buyer_product_status' => true, 'seller_product_status' => true, 'unlimited_stock' => false,
            'stock' => '4', 'desc' => 'kontak rahasia', 'wa' => '080000000',
        ];
    }

    public function test_only_admin_can_pull_and_map_and_mock_is_idempotent(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/katalog')->assertForbidden();
        $this->post('/admin/katalog/sinkronisasi')->assertForbidden();
        $this->post('/admin/katalog/1')->assertForbidden();
        $this->actingAs($this->admin)->post('/admin/katalog/sinkronisasi')->assertSessionHas('notice');
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->assertDatabaseCount('catalog_offers', 6);
        $this->assertDatabaseCount('products', 8);
        $this->assertDatabaseHas('catalog_syncs', ['received' => 6, 'mapped' => 4, 'repriced' => 0]);
        $this->get('/admin/katalog?status=new&category=Pulsa')->assertOk()->assertSee('DEMO-TSEL20')->assertDontSee('DEMO-TSEL10');
        $offer = DB::table('catalog_offers')->where('buyer_sku_code', 'DEMO-ML86-B')->first();
        $url = '/admin/katalog/'.$offer->id;
        $this->get($url)->assertOk()->assertSee('Hubungkan dengan SKU SakuStok');
        $input = ['version' => $offer->catalog_sync_id, 'target' => 'existing', 'existing_sku' => 'ML86', 'password' => 'password'];
        $this->post($url, [...$input, 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->post($url, $input)->assertSessionHas('notice');
        $this->post($url, $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseHas('supplier_products', ['buyer_sku_code' => 'DEMO-ML86-B', 'priority' => 101]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'catalog.imported']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'catalog.synced']);
        Http::assertNothingSent();
    }

    public function test_development_price_list_uses_official_signature_and_cannot_trigger_a_purchase(): void
    {
        $this->development();
        Http::fake(['https://api.digiflazz.com/v1/price-list' => Http::response(['data' => [$this->offer('D1', '12000')]])]);
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->actingAs($this->admin)->post('/admin/katalog/sinkronisasi')->assertSessionHasErrors('h2h');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.digiflazz.com/v1/price-list'
            && $request->data() === ['cmd' => 'prepaid', 'username' => 'buyer-test', 'sign' => md5('buyer-testkey-testpricelist')]);
        $this->assertDatabaseHas('catalog_offers', ['source' => 'digiflazz', 'environment' => 'mock', 'cost' => 12000]);
        $this->assertDatabaseHas('supplier_products', ['buyer_sku_code' => 'DEMO-ML86', 'is_active' => true]);
        $this->assertDatabaseMissing('products', ['sku' => 'D1']);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        $this->assertInstanceOf(MockDriver::class, app(SupplierDriver::class));
        $this->get('/admin/katalog')->assertOk()->assertSee('Seller Khusus')->assertDontSee('kontak rahasia')->assertDontSee('key-test');
        $this->get('/produk')->assertDontSee('Seller Khusus')->assertDontSee('Produk Pemasok');
    }

    public function test_reviewed_import_uses_database_cost_version_and_draft_then_syncs_margin_and_stock(): void
    {
        $this->development();
        Http::fake(['*' => Http::sequence()
            ->push(['data' => [$this->offer()]])
            ->push(['data' => [$this->offer('D1', 12500)]])
            ->push(['data' => [$this->offer('D1', 13000)]])
            ->push(['data' => [[...$this->offer(), 'stock' => 0]]])
            ->push(['data' => [$this->offer('D2')]])]);
        $sync = app(CatalogSyncService::class);
        $sync->run();
        $offer = DB::table('catalog_offers')->first();
        $url = '/admin/katalog/'.$offer->id;
        $input = ['version' => $offer->catalog_sync_id, 'target' => 'new', 'password' => 'password',
            'sku' => 'SKS100', 'name' => '100 Diamonds', 'brand' => 'Game', 'margin' => 750,
            'category_id' => Category::where('type', 'game')->value('id'), 'needs_zone' => 1,
            'cost' => 1, 'price' => 1, 'status' => 'active', 'locked' => 0];
        $this->actingAs($this->admin)->post($url, $input)->assertSessionHas('notice');
        $product = Product::where('sku', 'SKS100')->firstOrFail();
        $this->assertTrue($product->locked);
        $this->assertSame('inactive', $product->status);
        $this->assertSame(12750, $product->price->price);
        $this->assertDatabaseHas('supplier_products', ['supplier' => 'digiflazz', 'buyer_sku_code' => 'D1', 'cost' => 12000]);
        $this->get('/produk')->assertDontSee('100 Diamonds');
        $product->update(['locked' => false, 'status' => 'active']);
        $this->travel(6)->minutes();
        $this->assertSame(1, $sync->run()['repriced']);
        $this->assertSame(13250, $product->refresh()->price->price);
        $this->get('/produk')->assertSee('100 Diamonds')->assertDontSee('Seller Khusus')->assertDontSee('13.250');
        $product->update(['locked' => true]);
        $this->travel(6)->minutes();
        $sync->run();
        $this->assertSame(13250, $product->refresh()->price->price);
        $this->assertSame('inactive', collect(app(CatalogService::class)->products('production'))->firstWhere('sku', 'SKS100')['status']);
        $product->update(['locked' => false]);
        $this->travel(6)->minutes();
        $sync->run();
        $this->assertSame('inactive', $product->refresh()->status);
        $this->travel(6)->minutes();
        $sync->run();
        $this->assertDatabaseHas('catalog_offers', ['buyer_sku_code' => 'D1', 'available' => false]);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_invalid_responses_and_duplicate_codes_preserve_last_valid_snapshot(): void
    {
        $this->development();
        Http::fake(['*' => Http::sequence()->push(['data' => [$this->offer()]])
            ->push(['data' => ['rc' => '45', 'message' => 'never expose this']])
            ->push(['data' => []])->push(['data' => [$this->offer('D1', '12.5')]])
            ->push(['data' => [$this->offer(), $this->offer('d1')]])
            ->pushStatus(503)->pushFailedConnection()]);
        $this->artisan('h2h:sync')->assertSuccessful();
        $version = DB::table('catalog_offers')->value('catalog_sync_id');
        foreach (range(1, 6) as $attempt) {
            $this->travel(6)->minutes();
            $this->artisan('h2h:sync')->assertFailed();
            $this->assertDatabaseHas('catalog_offers', ['catalog_sync_id' => $version, 'cost' => 12000, 'available' => true]);
        }
        $this->assertSame(6, DB::table('catalog_syncs')->where('status', 'failed')->count());
        $this->assertStringNotContainsString('never expose this', DB::table('catalog_syncs')->get()->toJson());
    }

    public function test_busy_lock_missing_credentials_and_stale_versions_are_rejected(): void
    {
        $lock = Cache::lock('catalog:sync', 60);
        $this->assertTrue($lock->get());
        $this->artisan('h2h:sync')->assertFailed();
        $lock->release();
        $this->artisan('h2h:sync')->assertSuccessful();
        $offer = DB::table('catalog_offers')->where('buyer_sku_code', 'DEMO-ML86-B')->first();
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->actingAs($this->admin)->post('/admin/katalog/'.$offer->id, [
            'version' => $offer->catalog_sync_id, 'target' => 'existing', 'existing_sku' => 'ML86', 'password' => 'password',
        ])->assertSessionHasErrors('h2h');
        $this->assertDatabaseMissing('supplier_products', ['buyer_sku_code' => 'DEMO-ML86-B']);
        config(['h2h.catalog_driver' => 'digiflazz']);
        $this->artisan('h2h:sync')->assertFailed();
        Http::assertNothingSent();
    }
}
