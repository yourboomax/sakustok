<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminBulkCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminBulkProductTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function product(string $sku, int $price, int $margin = 500, string $status = 'active', ?Category $category = null): Product
    {
        $category ??= Category::firstOrCreate(['slug' => 'game'], ['name' => 'Game', 'type' => 'game']);
        $product = Product::create([
            'sku' => $sku, 'environment' => 'mock', 'category_id' => $category->id,
            'name' => 'Produk '.$sku, 'brand' => 'Uji', 'status' => $status,
        ]);
        $product->price()->create(['tier' => 'public', 'price' => $price, 'min_margin' => $margin]);
        $product->sellers()->create(['supplier' => 'mock', 'buyer_sku_code' => 'KODE-'.$sku, 'seller_name' => 'Seller Uji', 'cost' => $price - $margin, 'priority' => 1, 'is_active' => true]);

        return $product;
    }

    private function apply(array $overrides = [])
    {
        return $this->actingAs($this->admin)->post('/admin/produk/massal', $overrides + [
            'product_ids' => [], 'markup_type' => 'nominal', 'markup_value' => 1000, 'password' => 'password',
        ]);
    }

    public function test_percent_markup_is_previewed_then_applied_with_audit(): void
    {
        $product = $this->product('PCT1', 10000);
        $preview = $this->actingAs($this->admin)->post('/admin/produk/massal/pratinjau', [
            'product_ids' => [$product->id], 'markup_type' => 'percent', 'markup_value' => 10,
        ])->assertOk()->assertSee('Pratinjau perubahan')->assertSee('Rp11.000')->assertSee('Rp10.000');
        $this->assertSame(10000, $product->price()->firstOrFail()->price, 'Pratinjau tidak boleh menyimpan.');

        $this->apply(['product_ids' => [$product->id], 'markup_type' => 'percent', 'markup_value' => 10])
            ->assertRedirect(route('admin.products.bulk'))->assertSessionHas('notice');
        $this->assertSame(11000, $product->price()->firstOrFail()->price);
        $this->assertSame(500, $product->price()->firstOrFail()->min_margin);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.bulk_updated', 'subject_id' => $product->id, 'actor_id' => $this->admin->id]);
    }

    public function test_exactly_five_hundred_real_skus_are_allowed_and_one_more_is_rejected_before_preview_or_apply(): void
    {
        $this->assertSame(500, AdminBulkCatalog::MAX_SELECTION);
        foreach (array_chunk(range(1, 501), 200) as $numbers) {
            DB::table('products')->insert(array_map(fn ($n) => [
                'sku' => 'BATCH-'.$n, 'name' => 'Uji '.$n, 'environment' => 'mock', 'status' => 'inactive',
            ], $numbers));
        }
        $ids = Product::where('sku', 'like', 'BATCH-%')->orderBy('id')->pluck('id')->all();
        $input = ['status' => 'disturbed', 'product_ids' => $ids, 'markup_type' => null, 'markup_value' => null];
        $url = route('admin.products.bulk.preview');
        $this->actingAs($this->admin)->post($url, $input)->assertSessionHasErrors('product_ids');
        $this->apply($input)->assertSessionHasErrors('product_ids');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_updated']);
        $last = array_pop($input['product_ids']);
        $this->post($url, $input)->assertOk()->assertViewHas('preview', fn ($result) => $result['changes'] === 500);
        $this->assertSame(501, Product::whereKey($ids)->where('status', 'inactive')->count());
        $this->apply($input)->assertSessionHas('notice');
        $this->assertSame(500, Product::whereKey($ids)->where('status', 'disturbed')->count());
        $this->assertSame('inactive', Product::findOrFail($last)->status);
        $this->assertSame(500, DB::table('audit_logs')->where('action', 'product.bulk_updated')->where('actor_id', $this->admin->id)->count());
    }

    public function test_fractional_percent_rounding_and_margin_recheck_between_preview_and_apply(): void
    {
        $safe = $this->product('ROUND-A', 10001);
        $changed = $this->product('ROUND-B', 10001);
        foreach ([$safe, $changed] as $item) {
            $item->sellers()->update(['cost' => 9401]);
        }
        $input = ['product_ids' => [$safe->id, $changed->id], 'markup_type' => 'percent', 'markup_value' => -1];
        $service = app(AdminBulkCatalog::class);
        $preview = $service->preview($this->admin, $input);
        $this->assertSame(0, $preview['violations']);
        $this->assertSame([9901, 9901], $preview['rows']->pluck('new_price')->all());
        $changed->sellers()->update(['cost' => 9402]);
        $this->apply($input)->assertSessionHasErrors('h2h');
        $this->assertSame(10001, $safe->price()->sole()->price);
        $this->assertSame(10001, $changed->price()->sole()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_updated']);
        $this->apply([...$input, 'markup_value' => 1])->assertSessionHas('notice');
        $this->assertSame(10102, $safe->price()->sole()->price);
        $this->assertSame(10102, $changed->price()->sole()->price);
    }

    public function test_nominal_markup_can_lower_price(): void
    {
        $product = $this->product('NOM1', 10000);
        $product->sellers()->firstOrFail()->update(['cost' => 5000]);
        $this->apply(['product_ids' => [$product->id], 'markup_type' => 'nominal', 'markup_value' => -1500])->assertSessionHas('notice');
        $this->assertSame(8500, $product->price()->firstOrFail()->price);
    }

    public function test_status_change_applies_to_selection_only(): void
    {
        $first = $this->product('STS1', 10000, status: 'active');
        $second = $this->product('STS2', 12000, status: 'active');
        $this->apply(['product_ids' => [$first->id], 'markup_type' => null, 'markup_value' => null, 'status' => 'inactive'])
            ->assertSessionHas('notice');
        $this->assertSame('inactive', $first->refresh()->status);
        $this->assertSame('active', $second->refresh()->status);
        $this->assertSame(10000, $first->price()->firstOrFail()->price, 'Status saja tidak mengubah harga.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.bulk_updated', 'subject_id' => $first->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_updated', 'subject_id' => $second->id]);
    }

    public function test_active_product_below_cost_plus_margin_is_rejected_atomically(): void
    {
        $safe = $this->product('SAFE1', 10000);
        $safe->sellers()->firstOrFail()->update(['cost' => 5000]);
        // Modal 9500 + margin 500 = 10000; harga 9000 melanggar.
        $unsafe = $this->product('BAD1', 10000);
        $unsafe->sellers()->firstOrFail()->update(['cost' => 9500]);
        $this->actingAs($this->admin)->post('/admin/produk/massal/pratinjau', [
            'product_ids' => [$safe->id, $unsafe->id], 'markup_type' => 'nominal', 'markup_value' => -1000,
        ])->assertOk()->assertSee('Ditolak: di bawah modal + margin');

        $this->apply(['product_ids' => [$safe->id, $unsafe->id], 'markup_type' => 'nominal', 'markup_value' => -1000])
            ->assertSessionHasErrors('h2h');
        $this->assertSame(10000, $safe->price()->firstOrFail()->price, 'Tidak boleh ada perubahan sebagian.');
        $this->assertSame(10000, $unsafe->price()->firstOrFail()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_updated']);
    }

    public function test_reactivating_a_product_without_seller_is_rejected(): void
    {
        $product = $this->product('NOACT', 10000, status: 'inactive');
        $product->sellers()->update(['is_active' => false]);
        $this->apply(['product_ids' => [$product->id], 'markup_type' => null, 'markup_value' => null, 'status' => 'active'])
            ->assertSessionHasErrors('h2h');
        $this->assertSame('inactive', $product->refresh()->status);
    }

    public function test_only_admins_may_preview_or_apply(): void
    {
        $member = User::factory()->create(['role' => 'member']);
        $product = $this->product('AUTH1', 10000);
        foreach (['/admin/produk/massal'] as $url) {
            $this->actingAs($member)->get($url)->assertForbidden();
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        $this->actingAs($member)->post('/admin/produk/massal/pratinjau', ['product_ids' => [$product->id], 'markup_type' => 'nominal', 'markup_value' => 100])->assertForbidden();
        $this->actingAs($member)->post('/admin/produk/massal', ['product_ids' => [$product->id], 'markup_type' => 'nominal', 'markup_value' => 100, 'password' => 'password'])->assertForbidden();
        $this->assertSame(10000, $product->price()->firstOrFail()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_updated']);
    }

    public function test_wrong_admin_password_blocks_apply(): void
    {
        $product = $this->product('PWD1', 10000);
        $this->apply(['product_ids' => [$product->id], 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->assertSame(10000, $product->price()->firstOrFail()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_updated']);
    }

    public function test_category_filter_limits_listing_and_selection_set(): void
    {
        $game = Category::firstOrCreate(['slug' => 'game'], ['name' => 'Game', 'type' => 'game']);
        $pulsa = Category::firstOrCreate(['slug' => 'pulsa'], ['name' => 'Pulsa', 'type' => 'pulsa']);
        $a = $this->product('CAT-GAME', 10000, category: $game);
        $b = $this->product('CAT-PULSA', 12000, category: $pulsa);

        $this->actingAs($this->admin)->get('/admin/produk?category='.$game->id)
            ->assertOk()->assertSee('CAT-GAME')->assertDontSee('CAT-PULSA');
        $this->actingAs($this->admin)->get('/admin/produk/massal?category='.$pulsa->id)
            ->assertOk()->assertSee('CAT-PULSA')->assertDontSee('CAT-GAME')
            ->assertSee('name="product_ids[]" value="'.$b->id.'"', false)
            ->assertDontSee('name="product_ids[]" value="'.$a->id.'"', false);
        $this->actingAs($this->admin)->get('/admin/produk/massal?category=999999')
            ->assertOk()->assertSee('Belum ada produk yang sesuai filter');
    }

    public function test_empty_action_and_percent_below_minus_hundred_are_validated(): void
    {
        $product = $this->product('VAL1', 10000);
        $this->apply(['product_ids' => [$product->id], 'markup_type' => null, 'markup_value' => null])->assertSessionHasErrors('markup_type');
        $this->apply(['product_ids' => [$product->id], 'markup_type' => 'percent', 'markup_value' => -100])->assertSessionHasErrors('markup_value');
        $this->apply(['product_ids' => [], 'markup_type' => 'nominal', 'markup_value' => 100])->assertSessionHasErrors('product_ids');
        $this->assertSame(10000, $product->price()->firstOrFail()->price);
    }

    public function test_markup_beyond_price_limit_is_rejected(): void
    {
        $product = $this->product('LIMIT1', 10000);
        $product->price()->update(['price' => 9_999_999_999]);
        $this->apply(['product_ids' => [$product->id], 'markup_type' => 'nominal', 'markup_value' => 1_000_000])
            ->assertSessionHasErrors('h2h');
        $this->assertSame(9_999_999_999, $product->price()->firstOrFail()->price);
    }

    public function test_products_of_another_environment_are_never_touched(): void
    {
        $product = $this->product('ENV1', 10000);
        $product->update(['environment' => 'sandbox']);
        $this->apply(['product_ids' => [$product->id]])->assertSessionHas('notice');
        $this->assertSame(10000, $product->price()->firstOrFail()->price);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
