<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\Suppliers\MockDriver;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DevelopmentCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_live_installation_gets_only_the_documented_skus_and_never_sells_them(): void
    {
        Queue::fake();
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false]);
        $this->seed();
        $this->seed();
        $this->assertEqualsCanonicalizing(array_keys(MockDriver::PRODUCTS), Product::pluck('sku')->all());
        $this->assertSame(['sandbox'], Product::distinct()->pluck('environment')->all());

        $member = User::factory()->create();
        $keys = app(CredentialService::class)->issue($member, 'sandbox', [], null);
        $this->assertStringStartsWith('sks_dev_', $keys['key']);
        $call = function (string $path, ?array $body = null) use ($keys) {
            $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
            $time = (string) now()->timestamp;

            return $this->call($body === null ? 'GET' : 'POST', '/api/v1'.$path, [], [], [], [
                'HTTP_X_API_KEY' => $keys['key'], 'HTTP_X_TIMESTAMP' => $time,
                'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $keys['secret']), 'CONTENT_TYPE' => 'application/json',
            ], $raw);
        };
        $products = $call('/products')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(array_keys(MockDriver::PRODUCTS), array_column($products, 'sku'));
        $this->assertSame(['active'], array_values(array_unique(array_column($products, 'status'))));
        $call('/transactions', ['ref_id' => 'FIRST-1', 'sku' => 'DEV-SUCCESS', 'destination' => '0012345'])
            ->assertOk()->assertJsonPath('code', '00')->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseCount('balance_mutations', 0);

        foreach (['/', '/produk', '/katalog', '/sitemap.xml'] as $page) {
            $this->get($page)->assertOk()->assertDontSee('DEV-');
        }
        $this->actingAs($member)->get('/daftar-harga')->assertOk()->assertDontSee('DEV-');
    }

    public function test_development_orders_finish_without_a_queue_worker(): void
    {
        Http::preventStrayRequests();
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'queue.default' => 'database']);
        $this->seed();
        $member = User::factory()->create();
        $orders = app(TransactionService::class);
        foreach (['SUCCESS' => 'success', 'FAILED' => 'failed', 'PENDING' => 'pending', 'TIMEOUT' => 'pending'] as $sku => $status) {
            $created = $orders->create($member, ['ref_id' => $sku, 'sku' => 'DEV-'.$sku, 'destination' => '0012345'], 'sandbox');
            $this->assertSame('pending', $created->status);
            $this->assertSame($status, $orders->find($member, $sku, 'sandbox')->status, $sku);
        }
        $this->assertStringStartsWith('DEV-', $orders->find($member, 'SUCCESS', 'sandbox')->sn);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        // Pesanan Development tidak boleh terbaca sebagai bukti bahwa worker transaksi nyata berjalan.
        $this->assertNull(cache('operations.handler.transactions'));
    }

    public function test_old_codes_are_renamed_in_place_and_can_be_rolled_back(): void
    {
        $this->seed();
        $migration = require database_path('migrations/2026_12_27_000012_rename_development_products.php');
        $snapshot = fn () => [
            DB::table('products')->where('environment', 'sandbox')->orderBy('id')->get(['id', 'sku', 'name', 'brand'])->map(fn ($row) => array_values((array) $row))->all(),
            DB::table('supplier_products')->where('supplier', 'sandbox')->orderBy('id')->pluck('buyer_sku_code')->all(),
            DB::table('categories')->where('slug', 'sandbox')->value('name'),
        ];
        $current = $snapshot();
        $others = DB::table('products')->where('environment', '!=', 'sandbox')->orderBy('id')->get()->all();

        $migration->down();
        [$products, $codes, $category] = $snapshot();
        $this->assertSame(array_column($current[0], 0), array_column($products, 0));
        $this->assertSame(['TEST-SUCCESS', 'TEST-FAILED', 'TEST-PENDING', 'TEST-TIMEOUT'], array_column($products, 1));
        $this->assertSame([array_column($products, 1), 'Sandbox'], [$codes, $category]);

        $migration->up();
        $migration->up();
        $this->assertSame($current, $snapshot());
        $this->assertEquals($others, DB::table('products')->where('environment', '!=', 'sandbox')->orderBy('id')->get()->all());
    }

    public function test_an_installation_without_these_products_keeps_its_catalog(): void
    {
        (require database_path('migrations/2026_12_27_000012_rename_development_products.php'))->up();
        $this->assertDatabaseCount('products', 0);
    }
}
