<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogConfirmation;
use App\Services\MemberServices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class PanelCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
    }

    private function product(string $slug, string $sku, string $name, string $brand = 'Telkomsel', string $type = 'pulsa'): Product
    {
        $category = Category::firstOrCreate(['slug' => $slug], ['name' => $slug, 'type' => $type]);
        $product = Product::create(['category_id' => $category->id, 'sku' => $sku, 'name' => $name, 'brand' => $brand,
            'environment' => 'mock', 'needs_zone' => false, 'status' => 'active', 'input_profile' => 'mobile']);
        $product->price()->create(['tier' => 'public', 'price' => 2100]);
        $product->sellers()->create(['supplier' => 'mock', 'buyer_sku_code' => $sku, 'cost' => 2000, 'is_active' => true]);

        return $product;
    }

    public function test_same_operator_never_combines_airtime_sms_expiry_transfer_and_international(): void
    {
        $sections = ['sms' => ['paket-sms-telpon', 'CALL', 'Telepon 5 Menit Sesama'], 'masaaktif' => ['masa-aktif', 'TIME', 'Tambah Masa Aktif Kartu'],
            'transfer' => ['pulsa-transfer', 'TRF', 'Transfer pulsa'], 'internasional' => ['pulsa-internasional', 'INT', 'Paket luar negeri']];
        foreach ($sections as [$slug, $sku, $name]) {
            $this->product($slug, $sku, $name);
        }
        $this->get('/harga?kategori=pulsa&brand=Telkomsel')->assertOk()->assertSee('TSEL10')->assertDontSee('Telepon 5 Menit Sesama');
        $this->get('/harga?kategori=pulsa.sms&brand=Telkomsel')->assertOk()->assertSee('Telepon 5 Menit Sesama')->assertDontSee('TSEL10');
        $this->get('/katalog/paket-sms-telpon/telkomsel')->assertOk()->assertSee('kategori=pulsa.sms');
        $this->actingAs(User::factory()->create());
        $this->get('/dashboard')->assertOk()->assertSee('Pulsa Reguler')->assertSee('SMS & Telepon')->assertSee('Masa Aktif');
        foreach (['/beli?layanan=pulsa&brand=Telkomsel', '/beli?sku=TSEL10', '/beli?layanan=pulsa&brand=Telkomsel&jenis=pln'] as $url) {
            $page = $this->get($url)->assertOk()->assertViewHas('initialSection', 'pulsa');
            $this->assertSame(['TSEL10'], array_column($page->viewData('products'), 'sku'));
        }
        $this->get('/daftar-harga?kategori=pulsa')->assertOk()->assertSee('TSEL10')->assertDontSee('Telepon 5 Menit Sesama');
        foreach ($sections as $section => [$slug, $sku]) {
            foreach (['/beli?layanan=pulsa&brand=Telkomsel&jenis='.$section, '/beli?sku='.$sku] as $url) {
                $page = $this->get($url)->assertOk()->assertViewHas('initialSection', $section);
                $this->assertSame([$sku], array_column($page->viewData('products'), 'sku'));
            }
            $page = $this->get('/daftar-harga?kategori=pulsa.'.$section.'&brand=Telkomsel')->assertOk();
            $this->assertSame([$sku], array_column($page->viewData('products')->items(), 'sku'));
        }
        $this->get('/beli?layanan=pulsa&brand=Telkomsel&q=Telepon')->assertOk()->assertViewHas('products', []);
        $this->get('/beli?layanan=pulsa&jenis=lain')->assertSessionHasErrors('jenis');
        Http::assertNothingSent();
    }

    public function test_vouchers_activation_and_custom_sections_do_not_overlap(): void
    {
        $this->product('voucher', 'VC1', 'Voucher biasa', type: 'voucher');
        $this->product('aktivasi-voucher', 'VA1', 'Aktivasi voucher', type: 'voucher');
        $this->product('khusus', 'VX1', 'Khusus', type: 'voucher');
        $this->actingAs(User::factory()->create());
        foreach (['voucher' => 'VC1', 'aktivasi' => 'VA1', 'voucher-lain' => 'VX1'] as $section => $sku) {
            $page = $this->get('/beli?layanan=voucher&brand=Telkomsel&jenis='.$section)->assertOk();
            $this->assertSame([$sku], array_column($page->viewData('products'), 'sku'));
        }
        $this->assertSame(3, collect(MemberServices::tabs())->where('type', 'voucher')->sum('count'));
    }

    public function test_admin_can_pick_an_exact_product_and_bulk_preview_preserves_the_filter(): void
    {
        $product = $this->product('pulsa', 'R-2', 'Telkomsel 2.000');
        $this->product('paket-sms-telpon', 'CALL', 'Paket telepon');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $filter = ['category' => $product->category_id, 'brand' => $product->brand, 'product' => $product->id];
        foreach (['admin.products.index', 'admin.products.sellers', 'admin.products.bulk'] as $route) {
            $page = $this->get(route($route, $filter))->assertOk()->assertSee('select name="brand"', false)->assertSee('select name="product"', false);
            $this->assertSame([$product->id], $page->viewData('products')->pluck('id')->all());
            $this->assertCount(2, $page->viewData('picker')['choices']);
        }
        $response = $this->post(route('admin.products.bulk.preview'), $filter + ['product_ids' => [$product->id], 'status' => 'inactive'])->assertOk();
        $this->assertSame([$product->id], $response->viewData('products')->pluck('id')->all());
        $this->assertFalse(CatalogConfirmation::valid(request()));
    }

    public function test_catalog_confirmation_lasts_fifteen_minutes_and_does_not_grant_other_permissions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withCookie(config('session.cookie'), session()->getId());
        $rate = ['brand' => 'Telkomsel', 'basic' => '2', 'special' => '1'];
        $this->post(route('admin.pricing.preview'), $rate + ['password' => 'password'])->assertOk()->assertSee('name="password"', false);
        $this->post(route('admin.pricing.brand'), $rate)->assertSessionHasErrors('password');
        $this->post(route('admin.pricing.brand'), $rate + ['password' => 'password'])->assertSessionHasNoErrors();
        $this->post(route('admin.pricing.preview'), $rate)->assertOk()->assertSee('Katalog terverifikasi')->assertDontSee('name="password"', false);
        $this->post(route('admin.pricing.brand'), $rate + ['password' => 'salah'])->assertSessionHasErrors('password');
        $this->post(route('admin.configure'), ['min_deposit' => 50000])->assertSessionHasErrors('password');
        $this->post(route('admin.deposit-methods.update'), [])->assertSessionHasErrors('password');
        $this->travel(14)->minutes();
        $product = Product::firstWhere('sku', 'TSEL10');
        $this->post(route('admin.products.bulk.apply'), ['product_ids' => [$product->id], 'status' => 'inactive'])->assertSessionHasNoErrors();
        $this->assertSame('inactive', $product->fresh()->status);
        $this->travel(1)->minutes();
        $this->post(route('admin.pricing.brand'), $rate)->assertSessionHasErrors('password');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'pricing.brand_updated')->count());
    }

    public function test_confirmation_does_not_follow_another_admin_or_replacement_session(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withCookie(config('session.cookie'), session()->getId());
        $rate = ['brand' => 'Telkomsel', 'basic' => '2', 'special' => '1'];
        $this->post(route('admin.pricing.brand'), $rate + ['password' => 'password'])->assertSessionHasNoErrors();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        session()->save();
        $this->post(route('admin.pricing.brand'), $rate)->assertSessionHasErrors('password');
        $this->actingAs($admin);
        session()->regenerate();
        session()->save();
        $this->withCookie(config('session.cookie'), session()->getId())->post(route('admin.pricing.brand'), $rate)->assertSessionHasErrors('password');
    }
}
