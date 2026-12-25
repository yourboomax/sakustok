<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminBulkCatalog;
use App\Services\AdminCatalog;
use App\Services\AdminOperations;
use App\Services\CatalogService;
use App\Services\CatalogSyncService;
use App\Services\ImportAllCatalogOffers;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    // Windows tidak memakai bit izin POSIX; chmod di sana hanya mengubah atribut baca-saja.
    private function assertEnvFileIsPrivate(string $path): void
    {
        $this->assertFileExists($path);
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        $this->assertSame('600', substr(sprintf('%o', fileperms($path)), -3));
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

    public function test_unknown_offers_wait_for_explicit_curation_even_when_slug_or_brand_matches(): void
    {
        $legacy = Category::create(['slug' => 'esim', 'name' => 'eSIM', 'type' => 'ppob']);
        Category::create(['slug' => 'internet', 'name' => 'Internet', 'type' => 'ppob']);
        $offers = [];
        foreach (['eSIM', 'Virtual Data Plan', 'AXIS', 'by.U', 'Games Plus', 'Internet', 'PPOB', 'Pulsa', ' Games '] as $i => $label) {
            $offers[] = [...$this->offer("REG-$i"), 'category' => $label, 'product_name' => '86 Diamonds'];
        }
        $offers[] = [...$this->offer('REG-9'), 'category' => 'Data', 'brand' => 'e-SIM'];
        $offers[] = [...$this->offer('REG-10'), 'category' => 'PPOB', 'product_name' => 'Travel eSIM 5 GB'];
        $driver = $this->mock(SupplierDriver::class);
        $driver->shouldReceive('pricelist')->twice()->andReturn($offers,
            array_map(fn ($row) => [...$row, 'price' => 13000], $offers));
        $sync = app(CatalogSyncService::class);
        $sync->run();
        $importer = app(ImportAllCatalogOffers::class);
        $this->assertSame(['created' => 11, 'curated' => 3, 'pending_curation' => 8, 'skipped' => 0],
            $importer->import($this->admin, 500));
        foreach ([12000, 13000] as $cost) {
            if ($cost === 13000) {
                $sync->run();
                $this->assertSame(0, $importer->import($this->admin, 0)['created']);
            }
            foreach ([0, 1, 2, 3, 4, 5, 9, 10] as $i) {
                $item = Product::where('sku', "REG-$i")->sole();
                $this->assertNull($item->category_id);
                $this->assertTrue($item->locked);
                $this->assertFalse($item->needs_zone);
                $this->assertSame('inactive', $item->status);
                $this->assertSame(12500, $item->price->price);
                $this->assertSame(500, $item->price->min_margin);
                $this->assertSame($cost, $item->sellers->sole()->cost);
                $this->assertSame("REG-$i", $item->sellers->sole()->buyer_sku_code);
            }
            foreach ([6 => 'ppob', 7 => 'pulsa', 8 => 'game'] as $i => $type) {
                $item = Product::where('sku', "REG-$i")->sole();
                $this->assertSame($type, $item->category->type);
                $this->assertSame('active', $item->status);
                $this->assertSame('86 Diamonds', $item->name);
                $this->assertSame($type === 'game', $item->needs_zone);
                $this->assertSame($cost + 500, $item->price->price);
            }
        }
        $this->assertSame('ppob', $legacy->refresh()->type);
        $pending = Product::where('sku', 'REG-0')->sole();
        $this->actingAs($this->admin)->get('/admin/produk/'.$pending->id)->assertOk()->assertSee('Pilih kategori');
        $input = ['product_ids' => [$pending->id], 'status' => 'active'];
        $this->assertSame(1, app(AdminBulkCatalog::class)->preview($this->admin, $input)['blocked']);
        $this->post('/admin/produk/massal', [...$input, 'password' => 'password'])->assertSessionHasErrors('h2h');
        $this->assertSame('inactive', $pending->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_import_rechecks_category_and_cost_after_selecting_the_batch(): void
    {
        app(CatalogSyncService::class)->run();
        $changed = false;
        DB::listen(function ($event) use (&$changed) {
            if (! $changed && str_contains($event->sql, 'catalog_offers') && str_contains($event->sql, 'not exists')) {
                $changed = true;
                DB::table('catalog_offers')->where('buyer_sku_code', 'DEMO-TSEL20')
                    ->update(['category' => 'Travel', 'cost' => 23000]);
            }
        });
        app(ImportAllCatalogOffers::class)->import(null, 0);
        $this->assertTrue($changed);
        $product = Product::where('sku', 'DEMO-TSEL20')->sole();
        $this->assertSame('inactive', $product->status);
        $this->assertSame(23000, $product->price->price);
        $this->assertNull($product->category_id);
    }

    public function test_unknown_mapping_requires_an_inactive_locked_target(): void
    {
        $this->mock(SupplierDriver::class)->shouldReceive('pricelist')->once()
            ->andReturn([[...$this->offer('TRAVEL'), 'category' => 'eSIM']]);
        app(CatalogSyncService::class)->run();
        $offer = DB::table('catalog_offers')->sole();
        $url = '/admin/katalog/'.$offer->id;
        $input = ['version' => $offer->catalog_sync_id, 'target' => 'existing', 'existing_sku' => 'ML86', 'password' => 'password'];
        $product = Product::where('sku', 'ML86')->sole();
        $this->actingAs($this->admin)->post($url, $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseMissing('supplier_products', ['buyer_sku_code' => 'TRAVEL']);
        $product->update(['status' => 'inactive', 'locked' => true, 'resume_on_sync' => false]);
        $this->post($url, $input)->assertSessionHas('notice');
        $this->assertSame('inactive', $product->refresh()->status);
    }

    public function test_sync_resumes_only_stock_outages_and_honours_manual_pauses(): void
    {
        $sync = app(CatalogSyncService::class);
        $bulk = app(AdminBulkCatalog::class);
        $manual = Product::where('sku', 'ML86')->sole();
        $automatic = Product::where('sku', 'FF70')->sole();
        $legacy = Product::where('sku', 'ML172')->sole();
        $legacy->update(['status' => 'inactive']);
        $pause = ['product_ids' => [$manual->id], 'status' => 'inactive', 'markup_type' => null, 'markup_value' => null];
        $bulk->apply($this->admin, $pause);
        $sync->run();
        $this->assertSame('inactive', $manual->refresh()->status);
        $this->assertFalse($manual->locked);
        $this->assertSame('inactive', $legacy->refresh()->status);
        $bulk->apply($this->admin, [...$pause, 'status' => 'active']);

        foreach ([$manual, $automatic] as $product) {
            $product->sellers()->update(['is_blocked' => true]);
        }
        $sync->run();
        $this->assertSame('inactive', $automatic->refresh()->status);
        $this->assertSame(1, $bulk->preview($this->admin, $pause)['changes']);
        $this->actingAs($this->admin)->get('/admin/produk/'.$manual->id)
            ->assertOk()->assertSee('menghentikan pengaktifan otomatis');
        $this->post('/admin/produk/massal/pratinjau', $pause)->assertOk()->assertSee('Tetap nonaktif saat stok kembali');
        $this->assertSame(1, $bulk->apply($this->admin, $pause)['applied']);
        foreach ([$manual, $automatic] as $product) {
            $product->sellers()->update(['is_blocked' => false]);
        }
        $sync->run();
        $this->assertSame('active', $automatic->refresh()->status);
        $this->assertSame('inactive', $manual->refresh()->status);
        $this->assertSame(19500, $manual->price->price);

        app(AdminCatalog::class)->product($this->admin, [
            ...$automatic->only(['category_id', 'name', 'brand', 'needs_zone']),
            'status' => 'inactive', 'locked' => false, 'price' => 9500, 'min_margin' => 500,
        ], $automatic);
        $sync->run();
        $this->assertSame('inactive', $automatic->refresh()->status);
        $this->assertDatabaseCount('balance_mutations', 0);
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

    #[DataProvider('validMargins')]
    public function test_setup_margin_for_new_sku(array $options, int $margin): void
    {
        $dir = sys_get_temp_dir().'/sakustok-margin-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $this->app->useEnvironmentPath($dir);
        $this->app->loadEnvironmentFrom('.env');
        Http::fake(['https://api.digiflazz.com/v1/price-list' => Http::response(['data' => [$this->offer('ML-NEW', '15000')]])]);
        try {
            $this->artisan('sakustok:digiflazz', $options)
                ->expectsQuestion('Username Buyer Digiflazz', 'buyer-cli')
                ->expectsQuestion('API key Digiflazz (tidak ditampilkan)', 'dummy-test')
                ->assertSuccessful();
            $this->assertSame(15000 + $margin, Product::where('sku', 'ML-NEW')->firstOrFail()->price->price);
        } finally {
            if (file_exists($dir.'/.env')) {
                unlink($dir.'/.env');
            }
            rmdir($dir);
        }
    }

    public static function validMargins(): array
    {
        return [[[], 500], [['--margin' => '0'], 0], [['--margin' => '1000'], 1000], [['--margin' => '1000000000'], 1000000000]];
    }

    public function test_zero_margin_for_new_sku_survives_reimport(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->artisan('h2h:import-all', ['--margin' => '0'])->assertSuccessful();
        $this->artisan('h2h:import-all', ['--margin' => '1000'])->assertSuccessful();
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->assertSame(20200, Product::where('sku', 'DEMO-TSEL20')->firstOrFail()->price->price);
    }

    public function test_default_margin_and_explicit_zero_survive_sync(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->artisan('h2h:import-all')->assertSuccessful();
        $existing = Product::where('sku', 'DEMO-TSEL20')->firstOrFail();
        $this->assertSame(500, $existing->price->min_margin);
        $this->artisan('h2h:import-all', ['--margin' => '0'])->assertSuccessful();
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->assertSame(500, $existing->refresh()->price->min_margin);
    }

    public function test_saved_margin_boundaries_apply_to_import(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        DB::table('settings')->updateOrInsert(['key' => 'default_margin'], ['value' => '0']);
        $this->assertSame(0, app(AdminOperations::class)->settings()['default_margin']);
        DB::table('settings')->where('key', 'default_margin')->update(['value' => '10000000']);
        $this->artisan('h2h:import-all')->assertSuccessful();
        $this->assertSame(10000000, Product::where('sku', 'DEMO-TSEL20')->firstOrFail()->price->min_margin);
    }

    public function test_corrupt_saved_margin_stops_both_commands_before_side_effects(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        foreach (['+500', '1.000', '1e3', '', '-1', 'abc', '10000001'] as $value) {
            DB::table('settings')->updateOrInsert(['key' => 'default_margin'], ['value' => $value]);
            foreach (['h2h:import-all', 'sakustok:digiflazz'] as $command) {
                $this->artisan($command)->expectsOutputToContain('Margin')->assertFailed();
            }
        }
        Http::assertNothingSent();
        $this->assertDatabaseMissing('products', ['sku' => 'DEMO-TSEL20']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'catalog.imported_all']);
        $this->artisan('h2h:import-all', ['--margin' => '0'])->assertSuccessful();
        $this->assertSame(0, Product::where('sku', 'DEMO-TSEL20')->firstOrFail()->price->min_margin);
    }

    public function test_invalid_margin_stops_before_import_or_setup(): void
    {
        foreach (['h2h:import-all', 'sakustok:digiflazz'] as $command) {
            foreach (['+500', 'abc', '1.000', '1.5', '1e3', '-1', '', '1000000001', ' 1'] as $value) {
                $this->artisan($command, ['--margin' => $value])->expectsOutputToContain('Margin')->assertFailed();
            }
        }
        Http::assertNothingSent();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'catalog.imported_all']);
    }

    public function test_demoted_admin_with_a_stale_session_cannot_sync_or_import(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        $syncs = DB::table('catalog_syncs')->count();
        DB::table('users')->where('id', $this->admin->id)->update(['role' => 'member']);
        Cache::flush();
        foreach ([fn () => app(ImportAllCatalogOffers::class)->import($this->admin, 700),
            fn () => app(CatalogSyncService::class)->run($this->admin)] as $call) {
            try {
                $call();
                $this->fail('Admin yang sudah diturunkan masih bisa memutasi katalog.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertDatabaseMissing('products', ['sku' => 'DEMO-TSEL20']);
        $this->assertSame($syncs, DB::table('catalog_syncs')->count());
        $this->assertSame(0, DB::table('audit_logs')->whereIn('action', ['catalog.imported_all', 'catalog.synced'])->count());
    }

    public function test_import_all_turns_every_available_offer_into_a_visible_product_once(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->post('/admin/katalog/impor-semua', ['margin' => 700, 'password' => 'password'])->assertNotFound();
        $this->actingAs(User::factory()->create())->post('/admin/katalog/impor-semua', ['margin' => 700, 'password' => 'password'])->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/katalog')->assertOk()->assertSee('Impor semua produk');
        $this->post('/admin/katalog/impor-semua', ['margin' => 700, 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('products', ['sku' => 'DEMO-TSEL20']);
        $telkomsel = $this->publicCatalogTotal('Telkomsel');
        $this->post('/admin/katalog/impor-semua', ['margin' => 700, 'password' => 'password'])->assertSessionHas('notice');
        $product = Product::with(['price', 'sellers'])->where('sku', 'DEMO-TSEL20')->firstOrFail();
        $this->assertSame('active', $product->status);
        $this->assertFalse((bool) $product->locked);
        $this->assertSame(20200 + 700, $product->price->price);
        $this->assertSame('pulsa', $product->category->type);
        $this->assertTrue((bool) Product::where('sku', 'DEMO-ML86-B')->value('needs_zone'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'catalog.imported_all']);
        $count = Product::count();
        $this->artisan('h2h:import-all', ['--margin' => 700])->assertSuccessful();
        $this->assertSame($count, Product::count());
        $this->assertSame($telkomsel + 1, $this->publicCatalogTotal('Telkomsel'));
        $this->get('/produk')->assertOk()->assertDontSee('Segera hadir')->assertDontSee('DEMO-TSEL20');
        $this->get('/')->assertOk()->assertDontSee('Segera hadir');
        Http::assertNothingSent();
    }

    public function test_configure_command_saves_credentials_privately_then_syncs_and_imports(): void
    {
        $dir = sys_get_temp_dir().'/sakustok-env-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        file_put_contents($dir.'/.env', "APP_NAME=SakuStok\nDIGIFLAZZ_USERNAME=\n");
        $this->app->useEnvironmentPath($dir);
        $this->app->loadEnvironmentFrom('.env');
        Http::fake(['https://api.digiflazz.com/v1/price-list' => Http::response(['data' => [$this->offer('ML-NEW', '15000')]])]);
        $this->artisan('sakustok:digiflazz', ['--margin' => 1000])
            ->expectsQuestion('Username Buyer Digiflazz', 'buyer-cli')
            ->expectsQuestion('API key Digiflazz (tidak ditampilkan)', 'key-cli-123')
            ->assertSuccessful();
        $env = file_get_contents($dir.'/.env');
        $this->assertStringContainsString("DIGIFLAZZ_USERNAME=buyer-cli\n", $env);
        $this->assertStringContainsString("DIGIFLAZZ_API_KEY=key-cli-123\n", $env);
        $this->assertSame(1, substr_count($env, 'DIGIFLAZZ_USERNAME='));
        $this->assertEnvFileIsPrivate($dir.'/.env');
        $this->assertDatabaseHas('products', ['sku' => 'ML-NEW', 'status' => 'active']);
        $this->assertSame(16000, Product::where('sku', 'ML-NEW')->firstOrFail()->price->price);
        Http::assertSent(fn (Request $sent) => $sent['sign'] === md5('buyer-clikey-cli-123pricelist'));
        $this->artisan('sakustok:digiflazz')
            ->expectsQuestion('Username Buyer Digiflazz', 'bad user')
            ->expectsQuestion('API key Digiflazz (tidak ditampilkan)', 'x')
            ->assertFailed();
        unlink($dir.'/.env');
        rmdir($dir);
    }

    public function test_catalog_key_is_saved_separately_without_touching_the_transaction_key(): void
    {
        $dir = sys_get_temp_dir().'/sakustok-env-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        file_put_contents($dir.'/.env', "APP_NAME=SakuStok\nDIGIFLAZZ_API_KEY=dev-key-lama\n");
        $this->app->useEnvironmentPath($dir);
        $this->app->loadEnvironmentFrom('.env');
        config(['h2h.key' => 'dev-key-lama']);
        Http::fake(['https://api.digiflazz.com/v1/price-list' => Http::response(['data' => [$this->offer('ML-NEW', '15000')]])]);
        $this->artisan('sakustok:digiflazz', ['--margin' => 1000, '--catalog-key' => true])
            ->expectsQuestion('Username Buyer Digiflazz', 'buyer-cli')
            ->expectsQuestion('Key katalog Digiflazz (tidak ditampilkan)', 'prod-key-123')
            ->assertSuccessful();
        $env = file_get_contents($dir.'/.env');
        $this->assertStringContainsString("DIGIFLAZZ_CATALOG_KEY=prod-key-123\n", $env);
        $this->assertStringContainsString("DIGIFLAZZ_API_KEY=dev-key-lama\n", $env);
        $this->assertSame('dev-key-lama', config('h2h.key'));
        $this->assertEnvFileIsPrivate($dir.'/.env');
        Http::assertSent(fn (Request $sent) => $sent['sign'] === md5('buyer-cliprod-key-123pricelist'));
        unlink($dir.'/.env');
        rmdir($dir);
    }

    public function test_catalog_key_signs_read_only_calls_but_never_transactions(): void
    {
        config(['h2h.catalog_driver' => 'digiflazz', 'h2h.username' => 'buyer-test', 'h2h.key' => 'dev-key',
            'h2h.catalog_key' => 'prod-key', 'h2h.testing' => false]);
        Http::fake([
            'https://api.digiflazz.com/v1/price-list' => Http::response(['data' => [$this->offer()]]),
            'https://api.digiflazz.com/v1/cek-saldo' => Http::response(['data' => ['deposit' => 5000]]),
            'https://api.digiflazz.com/v1/transaction' => Http::response(['data' => ['rc' => '41', 'message' => 'Signature Anda salah']], 400),
        ]);
        $this->artisan('h2h:sync')->assertSuccessful();
        $driver = app(DigiflazzDriver::class);
        $this->assertSame(5000, $driver->balance());
        $this->assertSame(['rc' => '41'], $driver->transact(['ref_id' => 'R1', 'buyer_sku_code' => 'D1', 'customer_no' => '0812']));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/price-list') && $r['sign'] === md5('buyer-testprod-keypricelist'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cek-saldo') && $r['sign'] === md5('buyer-testprod-keydepo'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/transaction') && $r['sign'] === md5('buyer-testdev-keyR1'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/transaction') && $r['sign'] === md5('buyer-testprod-keyR1'));
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_price_list_stays_visible_but_unorderable_until_orders_are_enabled(): void
    {
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->artisan('h2h:import-all', ['--margin' => 500])->assertSuccessful();
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => null, 'h2h.key' => null, 'h2h.callback_secret' => null]);
        DB::table('settings')->where('key', 'trading_mode')->delete();
        Product::query()->update(['environment' => 'live']);
        $this->assertSame(2, $this->publicCatalogTotal('Telkomsel'));
        $products = app(CatalogService::class)->products('production');
        $this->assertNotEmpty($products);
        $this->assertSame(['inactive'], array_values(array_unique(array_column($products, 'status'))));
        $member = User::factory()->create();
        $this->actingAs($member)->get('/daftar-harga')->assertOk()->assertSee('Pulsa 20.000')
            ->assertSee('Belum dapat dipesan')->assertSee('Pembelian belum tersedia');
        $this->get('/beli')->assertOk()->assertSee('Pembelian belum tersedia');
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
        $this->get('/produk')->assertOk()->assertDontSee('Seller Khusus');
        $legends = $this->publicCatalogTotal('Mobile Legends');
        $this->post('/admin/katalog/impor-semua', ['margin' => 1000, 'password' => 'password'])->assertSessionHas('notice');
        $this->assertSame($legends + 1, $this->publicCatalogTotal('Mobile Legends'));
        $this->get('/produk')->assertOk()->assertDontSee('Produk Pemasok')->assertDontSee('13.000')->assertDontSee('Seller Khusus');
        $this->assertDatabaseCount('transactions', 0);
        Http::assertSentCount(1);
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
        $this->assertSame(0, $this->publicCatalogTotal('Game'));
        $product->update(['locked' => false, 'status' => 'active']);
        $this->travel(6)->minutes();
        $this->assertSame(1, $sync->run()['repriced']);
        $this->assertSame(13250, $product->refresh()->price->price);
        $this->assertSame(1, $this->publicCatalogTotal('Game'));
        $this->get('/produk')->assertDontSee('Seller Khusus')->assertDontSee('13.250');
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

    public function test_rejection_sent_as_http_400_reports_the_supplier_code(): void
    {
        $this->development();
        Http::fake(['*' => Http::sequence()
            ->push(['data' => ['rc' => '41', 'message' => 'never expose this']], 400)
            ->push(['data' => ['rc' => '45', 'message' => 'never expose this']], 400)
            ->push(['data' => ['rc' => 'x"<b>', 'message' => 'never expose this']], 400)]);
        $expected = [
            'Signature ditolak. Pastikan key yang dipasang sesuai mode koneksi aktif di Digiflazz (Development atau Production).',
            'IP server ditolak. Periksa whitelist IP pada mode kunci yang digunakan.',
            'Katalog kosong atau tidak valid. Harga terakhir dipertahankan.',
        ];
        foreach ($expected as $message) {
            $this->artisan('h2h:sync')->assertFailed();
            $this->assertSame($message, DB::table('catalog_syncs')->latest('id')->value('message'));
            $this->travel(6)->minutes();
        }
        $this->assertDatabaseCount('catalog_offers', 0);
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
