<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductMonitorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.catalog_driver' => 'digiflazz', 'h2h.shared_account' => false,
            'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key', 'h2h.callback_secret' => 'test-only',
            'partners.vip.enabled' => true, 'partners.vip.id' => 'vip-id', 'partners.vip.key' => 'vip-key',
        ]);
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => 'live']);
        DB::table('catalog_syncs')->insert(['source' => 'vip', 'environment' => 'live', 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $game = Category::create(['slug' => 'games', 'name' => 'Games', 'type' => 'game']);
        $this->product($game, 'ML86', 'Mobile Legends', ['digiflazz' => ['cost' => 14000], 'vip' => ['cost' => 9000]]);
        $this->product($game, 'ML172', 'Mobile Legends', ['digiflazz' => ['cost' => 14900], 'vip' => ['cost' => 14000]]);
        $this->product($game, 'ML257', 'Mobile Legends', ['digiflazz' => ['is_active' => false]]);
        $this->product($game, 'RBX80', 'Roblox / Username', ['vip' => ['cost' => 12000]]);
        $this->product(null, 'BARU', 'Belum Dikurasi', [], 'inactive');
    }

    private function product(?Category $category, string $sku, string $brand, array $sellers, string $status = 'active'): void
    {
        $product = Product::create(['sku' => $sku, 'name' => 'Paket '.$sku, 'brand' => $brand, 'category_id' => $category?->id, 'environment' => 'live', 'status' => $status]);
        $product->price()->create(['tier' => 'public', 'price' => 15000, 'min_margin' => 500]);
        foreach ($sellers as $supplier => $change) {
            $product->sellers()->create(['supplier' => $supplier, 'buyer_sku_code' => $supplier.'-'.$sku, 'cost' => 14000, 'priority' => 10, ...$change]);
        }
    }

    public function test_summary_uses_the_same_rules_as_ordering(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/monitoring/produk')->assertOk()->assertSee(['Digiflazz', 'VIP Payment', 'Omnisaku', 'Belum dinyalakan']);
        $brands = collect($page->viewData('brands')->items())->keyBy('brand');
        $this->assertSame([3, 2, 1, 1], array_map(intval(...), array_values(array_intersect_key((array) $brands['Mobile Legends'], array_flip(['total', 'ready', 'blocked', 'vip'])))));
        $this->assertSame(['total' => 5, 'ready' => 3, 'blocked' => 1], $page->viewData('totals'));
        $this->assertSame(['none' => 1, 'game' => 4], $page->viewData('tabs'));
        $active = collect(app(CatalogService::class)->products('production'))->where('status', 'active')->pluck('sku')->sort()->values()->all();
        $this->assertSame(['ML172', 'ML86', 'RBX80'], $active);

        $titles = fn (string $query) => collect($this->get('/admin/monitoring/produk?'.$query)->assertOk()->viewData('brands')->items())->pluck('brand')->all();
        $this->assertSame(['Mobile Legends'], $titles('state=blocked'));
        $this->assertSame(['Mobile Legends', 'Roblox / Username'], $titles('source=vip'));
        $this->assertSame(['Belum Dikurasi'], $titles('category=none'));
        $this->assertSame(['Roblox / Username'], $titles('q=rbx80'));
        $this->assertSame([], $titles('q=%25'));
        $this->get('/admin/monitoring/produk?source=asing')->assertSessionHasErrors('source');
    }

    public function test_detail_explains_which_supplier_serves_each_sku_and_why_others_do_not(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/monitoring/produk?'.http_build_query(['category' => 'game', 'brand' => 'Mobile Legends']))->assertOk();
        $rows = collect($page->viewData('products')->items())->keyBy(fn ($row) => $row['product']->sku);
        $states = fn (string $sku) => array_column($rows[$sku]['sellers'], 'state', 'label');
        $this->assertSame(['Digiflazz' => 'Melayani pesanan', 'VIP Payment' => 'Cadangan siap'], $states('ML86'));
        $this->assertSame(['Digiflazz' => 'Modal melewati batas harga jual', 'VIP Payment' => 'Melayani pesanan'], $states('ML172'));
        $this->assertSame(['Digiflazz' => 'Tidak tersedia di pemasok'], $states('ML257'));
        $this->assertNull($rows['ML86']['reason']);
        $page->assertSee('Tidak ada pemasok yang memenuhi syarat');

        config(['partners.vip.enabled' => false]);
        $this->get('/admin/monitoring/produk?'.http_build_query(['category' => 'game', 'brand' => 'Roblox / Username']))->assertOk()
            ->assertSee('Jalur pemasok ditutup');
        $this->get('/admin/monitoring/produk?'.http_build_query(['category' => 'game', 'brand' => 'Tidak ada']))->assertNotFound();
    }

    public function test_query_count_does_not_grow_with_products_and_members_cannot_open_the_page(): void
    {
        $this->actingAs($this->admin);
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get('/admin/monitoring/produk')->assertOk();

            return count(DB::getQueryLog());
        };
        $before = $count();
        $game = Category::sole();
        for ($i = 0; $i < 25; $i++) {
            $this->product($game, 'EXTRA'.$i, 'Game '.$i, ['digiflazz' => []]);
        }
        $this->assertSame($before, $count());
        $this->actingAs(User::factory()->create())->get('/admin/monitoring/produk')->assertForbidden();
    }
}
