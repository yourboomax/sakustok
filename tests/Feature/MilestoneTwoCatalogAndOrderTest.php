<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\ImportAllCatalogOffers;
use App\Services\WalletService;
use App\Support\ProductInputProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MilestoneTwoCatalogAndOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Category $gameCategory;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->member = User::factory()->create();
        app(WalletService::class)->creditDeposit($this->member->id, 1, 500000);
        $this->gameCategory = Category::create(['name' => 'Games', 'slug' => 'games', 'type' => 'game']);
    }

    private function createProduct(array $overrides = []): Product
    {
        $product = Product::create([
            'category_id' => $this->gameCategory->id,
            'sku' => $overrides['sku'] ?? 'SKU-'.uniqid(),
            'environment' => 'mock',
            'name' => $overrides['name'] ?? 'Item Uji',
            'brand' => $overrides['brand'] ?? 'Free Fire',
            'needs_zone' => $overrides['needs_zone'] ?? false,
            'input_profile' => $overrides['input_profile'] ?? null,
            'zone_profile' => $overrides['zone_profile'] ?? null,
            'zone_label' => $overrides['zone_label'] ?? null,
            'status' => 'active',
            'locked' => false,
        ]);
        $product->price()->create(['tier' => 'public', 'price' => 10000, 'min_margin' => 500]);
        $product->sellers()->create([
            'supplier' => 'mock',
            'buyer_sku_code' => 'SUP-'.$product->sku,
            'cost' => 9000,
            'priority' => 1,
            'is_active' => true,
            'is_blocked' => false,
        ]);

        return $product;
    }

    public function test_order_accepts_numeric_alphanumeric_underscore_riot_and_server_zone_ids(): void
    {
        $ff = $this->createProduct(['sku' => 'FF-NUM', 'brand' => 'Free Fire', 'needs_zone' => false, 'input_profile' => 'numeric']);
        $this->actingAs($this->member)->post('/order', [
            'ref_id' => 'ORD-NUM-1', 'sku' => $ff->sku, 'destination' => '081234567890', 'max_price' => 10000,
        ])->assertRedirect('/riwayat')->assertSessionHasNoErrors();

        $pb = $this->createProduct(['sku' => 'PB-ALPHA', 'brand' => 'Point Blank', 'needs_zone' => false, 'input_profile' => 'alphanumeric']);
        $this->post('/order', [
            'ref_id' => 'ORD-ALPHA-1', 'sku' => $pb->sku, 'destination' => 'PlayerOne123', 'max_price' => 10000,
        ])->assertRedirect('/riwayat')->assertSessionHasNoErrors();

        $this->post('/order', [
            'ref_id' => 'ORD-UNDER-1', 'sku' => $pb->sku, 'destination' => 'player_123_id', 'max_price' => 10000,
        ])->assertRedirect('/riwayat')->assertSessionHasNoErrors();

        $val = $this->createProduct(['sku' => 'VAL-RIOT', 'brand' => 'Valorant', 'needs_zone' => false, 'input_profile' => 'riot_id']);
        $this->post('/order', [
            'ref_id' => 'ORD-RIOT-1', 'sku' => $val->sku, 'destination' => 'NamaPlayer#TAG1', 'max_price' => 10000,
        ])->assertRedirect('/riwayat')->assertSessionHasNoErrors();

        $gi = $this->createProduct([
            'sku' => 'GI-60', 'brand' => 'Genshin Impact', 'needs_zone' => true,
            'input_profile' => 'numeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
        ]);
        $this->post('/order', [
            'ref_id' => 'ORD-GI-1', 'sku' => $gi->sku, 'destination' => '800123456', 'zone' => 'os_asia', 'max_price' => 10000,
        ])->assertRedirect('/riwayat')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transactions', ['ref_id' => 'ORD-GI-1', 'destination' => '800123456', 'zone' => 'os_asia']);
        $this->assertDatabaseHas('transactions', ['ref_id' => 'ORD-RIOT-1', 'destination' => 'NamaPlayer#TAG1', 'zone' => null]);

        $this->get('/beli?layanan=game&brand=Genshin%20Impact')
            ->assertOk()
            ->assertSee('Server')
            ->assertSee('os_asia');
    }

    public function test_order_rejects_illegal_characters_and_mismatched_zone_rules(): void
    {
        $alpha = $this->createProduct([
            'sku' => 'RO-ALPHA', 'brand' => 'Ragnarok Origin', 'needs_zone' => true,
            'input_profile' => 'alphanumeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
        ]);

        foreach (['<script>1</script>', 'user;drop', '=CMD()', 'user name', "user'1", '../etc', '@evil'] as $bad) {
            $this->actingAs($this->member)->post('/order', [
                'ref_id' => 'BAD-'.md5($bad), 'sku' => $alpha->sku, 'destination' => $bad, 'zone' => 'os_asia', 'max_price' => 10000,
            ])->assertSessionHasErrors('destination');
        }

        foreach (['<svg>', 'asia 1', 'os/asia', 'os;asia', '=os_asia'] as $badZone) {
            $this->actingAs($this->member)->post('/order', [
                'ref_id' => 'BADZ-'.md5($badZone), 'sku' => $alpha->sku, 'destination' => 'hero_01', 'zone' => $badZone, 'max_price' => 10000,
            ])->assertSessionHasErrors('zone');
        }

        // Produk tanpa zone tetap menolak pengisian zone.
        $noZone = $this->createProduct(['sku' => 'FF-NOZONE', 'brand' => 'Free Fire', 'needs_zone' => false, 'input_profile' => 'numeric']);
        $this->actingAs($this->member)->post('/order', [
            'ref_id' => 'NOZONE-1', 'sku' => $noZone->sku, 'destination' => '12345678', 'zone' => '1001', 'max_price' => 10000,
        ])->assertSessionHasErrors('h2h');

        // Produk numeric menolak huruf.
        $this->actingAs($this->member)->post('/order', [
            'ref_id' => 'NUMONLY-1', 'sku' => $noZone->sku, 'destination' => 'abc123', 'max_price' => 10000,
        ])->assertSessionHasErrors('destination');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_import_all_maps_multi_server_games_holds_unknown_games_for_curation_deduplicates_skus_and_avoids_n_plus_one(): void
    {
        $syncId = DB::table('catalog_syncs')->insertGetId([
            'source' => 'mock', 'environment' => 'mock', 'status' => 'success',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Pre-seed produk dengan SKU ML100 untuk menguji bentrok SKU tanpa menimpa.
        $this->createProduct(['sku' => 'GI60', 'brand' => 'Genshin Impact']);

        $offers = [
            ['buyer_sku_code' => 'GI60', 'product_name' => '60 Genesis', 'brand' => 'Genshin Impact', 'category' => 'Games', 'seller_name' => 'S1', 'cost' => 15000],
            ['buyer_sku_code' => 'GI60!', 'product_name' => '60 Genesis Alt', 'brand' => 'Genshin Impact', 'category' => 'Games', 'seller_name' => 'S2', 'cost' => 15100],
            ['buyer_sku_code' => 'ML100', 'product_name' => '100 Diamonds', 'brand' => 'Mobile Legends', 'category' => 'Games', 'seller_name' => 'S1', 'cost' => 20000],
            ['buyer_sku_code' => 'FF50', 'product_name' => '50 Diamonds', 'brand' => 'Free Fire', 'category' => 'Games', 'seller_name' => 'S1', 'cost' => 7000],
            ['buyer_sku_code' => 'VAL125', 'product_name' => '125 VP', 'brand' => 'Valorant', 'category' => 'Games', 'seller_name' => 'S1', 'cost' => 14000],
            ['buyer_sku_code' => 'RO-NEW', 'product_name' => 'Nyan Berry', 'brand' => 'Ragnarok Origin', 'category' => 'Games', 'seller_name' => 'S1', 'cost' => 16000],
            ['buyer_sku_code' => 'UNK-01', 'product_name' => 'Mystery Box', 'brand' => 'Unknown Indie Game', 'category' => 'Games', 'seller_name' => 'S1', 'cost' => 12000],
        ];
        // Tambah 15 penawaran unknown game untuk membuktikan tidak ada N+1 query lookup SKU/kategori.
        foreach (range(2, 16) as $n) {
            $offers[] = [
                'buyer_sku_code' => 'UNK-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
                'product_name' => 'Mystery Pack '.$n, 'brand' => 'Unknown Indie Game',
                'category' => 'Games', 'seller_name' => 'S1', 'cost' => 12000 + $n,
            ];
        }
        foreach ($offers as $row) {
            DB::table('catalog_offers')->insert([
                ...$row, 'catalog_sync_id' => $syncId, 'source' => 'mock', 'environment' => 'mock',
                'available' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(ImportAllCatalogOffers::class)->import(null, 500);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(22, $result['created']);
        $this->assertSame(6, $result['curated']);
        $this->assertSame(16, $result['pending_curation']);
        $this->assertSame(0, $result['skipped']);

        // Deteksi SKU duplikat (GI60 sudah ada → GI60-2 & GI60-3).
        $giFirst = Product::where('sku', 'GI60-2')->firstOrFail();
        $this->assertTrue($giFirst->needs_zone);
        $this->assertSame('server', $giFirst->zone_profile);
        $this->assertSame('Server', $giFirst->zone_label);
        $this->assertSame('active', $giFirst->status);
        $this->assertDatabaseHas('products', ['sku' => 'GI60-3']);

        // Mobile Legends tetap numeric zone; Free Fire tanpa zone; Valorant riot_id; Ragnarok Origin alphanumeric+server.
        $this->assertDatabaseHas('products', ['sku' => 'ML100', 'needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'numeric', 'status' => 'active']);
        $this->assertDatabaseHas('products', ['sku' => 'FF50', 'needs_zone' => false, 'input_profile' => 'numeric', 'status' => 'active']);
        $this->assertDatabaseHas('products', ['sku' => 'VAL125', 'needs_zone' => false, 'input_profile' => 'riot_id', 'status' => 'active']);
        $this->assertDatabaseHas('products', ['sku' => 'RO-NEW', 'needs_zone' => true, 'input_profile' => 'alphanumeric', 'zone_profile' => 'server', 'status' => 'active']);

        // Game yang belum memiliki aturan input masuk kurasi (nonaktif + terkunci).
        $this->assertDatabaseHas('products', ['sku' => 'UNK-01', 'status' => 'inactive', 'locked' => true]);

        // Pastikan tidak ada N+1 query lookup SKU per penawaran maupun lookup kategori berulang.
        $skuLookups = collect($queries)->filter(fn (array $q) => preg_match('/select .* from ["`]?products["`]? where ["`]?sku["`]? =/i', $q['query']))->count();
        $categoryLookups = collect($queries)->filter(fn (array $q) => preg_match('/select .* from ["`]?categories["`]? where ["`]?slug["`]? =/i', $q['query']))->count();
        $this->assertSame(0, $skuLookups, 'Tidak boleh ada query SELECT products WHERE sku = ? per item saat impor.');
        $this->assertSame(0, $categoryLookups, 'Tidak boleh ada query SELECT categories WHERE slug = ? per item saat impor.');
    }

    public function test_admin_can_update_and_reset_product_input_metadata(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = $this->createProduct(['sku' => 'META-1', 'brand' => 'Custom Game', 'needs_zone' => true]);
        $payload = [
            'category_id' => $this->gameCategory->id, 'brand' => 'Custom Game', 'name' => 'Item Uji',
            'needs_zone' => 1, 'input_profile' => 'alphanumeric', 'zone_profile' => 'server',
            'zone_label' => 'Server', 'price' => 10000, 'min_margin' => 500, 'status' => 'active', 'locked' => 1,
        ];

        $this->actingAs($admin)->post('/admin/produk/'.$product->id, $payload)->assertSessionHas('notice');
        $this->assertDatabaseHas('products', [
            'id' => $product->id, 'input_profile' => 'alphanumeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
        ]);

        $this->post('/admin/produk/'.$product->id, [
            ...$payload, 'input_profile' => '', 'zone_profile' => '', 'zone_label' => '',
        ])->assertSessionHas('notice');
        $this->assertDatabaseHas('products', [
            'id' => $product->id, 'input_profile' => null, 'zone_profile' => null, 'zone_label' => null,
        ]);
    }

    public function test_rev01_brand_matching_is_scoped_strictly_to_game_category(): void
    {
        $gameValorant = ProductInputProfile::forOffer('Valorant', 'game');
        $this->assertTrue($gameValorant['curated']);
        $this->assertSame('riot_id', $gameValorant['input_profile']);

        foreach ([['Valorant', 'voucher'], ['Mobile Legends', 'voucher'], ['Genshin Impact', 'voucher'], ['Valorant', 'streaming']] as [$brand, $type]) {
            $rule = ProductInputProfile::forOffer($brand, $type);
            $this->assertFalse($rule['curated'], "$brand ($type) tidak boleh otomatis aktif.");
            $this->assertNull($rule['input_profile']);
            $this->assertFalse($rule['needs_zone']);
        }

        $syncId = DB::table('catalog_syncs')->insertGetId([
            'source' => 'mock', 'environment' => 'mock', 'status' => 'success',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([
            ['VAL-GAME', '125 VP', 'Valorant', 'Games'],
            ['VAL-VCH', 'Gift Card Valorant', 'Valorant', 'Voucher'],
            ['ML-VCH', 'Voucher MLBB', 'Mobile Legends', 'Voucher'],
        ] as [$code, $name, $brand, $category]) {
            DB::table('catalog_offers')->insert([
                'buyer_sku_code' => $code, 'product_name' => $name, 'brand' => $brand,
                'category' => $category, 'seller_name' => 'S1', 'cost' => 10000,
                'catalog_sync_id' => $syncId, 'source' => 'mock', 'environment' => 'mock',
                'available' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $result = app(ImportAllCatalogOffers::class)->import(null, 500);
        $this->assertSame(1, $result['curated']);
        $this->assertSame(2, $result['pending_curation']);
        $this->assertDatabaseHas('products', ['sku' => 'VAL-GAME', 'status' => 'active', 'locked' => false, 'input_profile' => 'riot_id']);
        $this->assertDatabaseHas('products', ['sku' => 'VAL-VCH', 'status' => 'inactive', 'locked' => true, 'input_profile' => null]);
        $this->assertDatabaseHas('products', ['sku' => 'ML-VCH', 'status' => 'inactive', 'locked' => true, 'needs_zone' => false, 'input_profile' => null]);
    }

    public function test_rev02_brand_matching_uses_exact_match_and_explicit_aliases_without_spinoff_collisions(): void
    {
        foreach (['Mobile Legends', '  MOBILE   LEGENDS: Bang Bang ', 'MLBB'] as $brand) {
            $rule = ProductInputProfile::forOffer($brand, 'game');
            $this->assertTrue($rule['curated'], "$brand seharusnya cocok.");
            $this->assertTrue($rule['needs_zone']);
            $this->assertSame('numeric', $rule['input_profile']);
            $this->assertSame('numeric', $rule['zone_profile']);
        }

        foreach (['Mobile Legends: Adventure', 'Mobile Legends Bang Bang Lite', 'Free Fire MAX', 'Valorant Mobile'] as $spinoff) {
            $rule = ProductInputProfile::forOffer($spinoff, 'game');
            $this->assertFalse($rule['curated'], "$spinoff tidak boleh ikut cocok ke rule brand utama.");
            $this->assertNull($rule['input_profile']);
            $this->assertFalse($rule['needs_zone']);
        }
    }

    public function test_rev04_for_product_never_lazy_loads_category_relation(): void
    {
        $product = $this->createProduct(['sku' => 'LAZY-1', 'brand' => 'Mobile Legends', 'needs_zone' => true]);
        $bare = Product::query()->whereKey($product->id)->firstOrFail();
        $this->assertFalse($bare->relationLoaded('category'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $profile = ProductInputProfile::forProduct($bare);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $queries, 'ProductInputProfile::forProduct() tidak boleh memicu lazy-loading query.');
        $this->assertSame('alphanumeric', $profile['input_profile']);
        $this->assertSame('server', $profile['zone_profile']);

        // Produk dengan input_profile eksplisit tetap mengikuti metadata tersebut tanpa memuat category.
        $explicit = $this->createProduct([
            'sku' => 'LAZY-2', 'brand' => 'Valorant', 'needs_zone' => false, 'input_profile' => 'riot_id',
        ]);
        $bareExplicit = Product::query()->whereKey($explicit->id)->firstOrFail();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $explicitProfile = ProductInputProfile::forProduct($bareExplicit);
        $explicitQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $explicitQueries);
        $this->assertSame('riot_id', $explicitProfile['input_profile']);
    }
}
