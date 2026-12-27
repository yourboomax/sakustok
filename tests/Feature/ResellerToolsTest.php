<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogService;
use App\Services\OfferCategory;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use App\Support\ProductInputProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class ResellerToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->member = User::factory()->create(['role' => 'member', 'h2h_level' => 'special']);
        app(WalletService::class)->creditDeposit($this->member->id, 21, 50000);
    }

    public function test_guides_link_to_practical_steps_and_never_create_credentials_or_orders(): void
    {
        $this->get('/panduan/reseller')->assertRedirectToRoute('login');
        $this->get('/panduan/printer')->assertRedirectToRoute('login');
        $this->actingAs($this->member)->get('/panduan/reseller')->assertOk()
            ->assertSee('Harga API Anda sudah Spesial')->assertSee('Saldo tersedia')
            ->assertSee(route('credentials.index', ['mode' => 'sandbox']))->assertSee('Buat kunci Development')
            ->assertSee(route('tools.printer'));
        $this->member->forceFill(['h2h_level' => 'revoked'])->save();
        $this->get('/panduan/reseller')->assertOk()->assertSee('Hanya admin yang dapat memulihkannya');
        $this->get('/panduan/printer')->assertOk()->assertSee('Cetak contoh')->assertSee('48 mm')
            ->assertSee('customer-receipt')->assertSee('CONTOH STRUK')->assertSee('window.print()');
        $this->assertDatabaseCount('api_credentials', 0);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(50000, app(WalletService::class)->amount($this->member->id));
        Http::assertNothingSent();
    }

    public function test_calculator_uses_account_prices_exact_rupiah_and_never_submits_an_order(): void
    {
        $sku = Product::where('sku', 'ML86')->firstOrFail();
        $sku->price()->update(['price' => 19570, 'special_price' => 19380, 'min_margin' => 0]);
        $path = '/alat/kalkulator?sku=ML86&markup=2,5&fee=350&round=100&quantity=3';
        $this->get($path)->assertRedirectToRoute('login');
        $this->actingAs($this->member);
        $api = $this->get($path.'&price=1')->assertOk()->assertSee('Rp20.300');
        $this->assertArrayNotHasKey('cost', $api->viewData('product'));
        $this->assertSame(['sale' => 20300, 'profit' => 570, 'total_profit' => 1710, 'spending' => 58140,
            'revenue' => 60900, 'shortage' => 8140], $api->viewData('quote'));
        $panel = $this->get($path.'&channel=panel')->assertOk()->assertSee('Rp20.500');
        $this->assertSame(19570, $panel->viewData('product')['price']);
        $this->assertSame(580, $panel->viewData('quote')['profit']);
        $this->assertTrue($this->member->refresh()->isSpecial());
        $other = User::factory()->create(['role' => 'member']);
        $this->actingAs($other)->get($path.'&channel=api')->assertOk()->assertSee('Rp20.500')->assertDontSee('Rp19.380');
        $this->get('/alat/kalkulator?sku=ML86&round=0')->assertSessionHasErrors('round');
        $this->get('/alat/kalkulator?sku=ML86&markup=100.01')->assertSessionHasErrors('h2h');
        $this->get('/alat/kalkulator?sku=ML86&quantity=0')->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(50000, app(WalletService::class)->amount($this->member->id));
        Http::assertNothingSent();
    }

    public function test_reminder_is_private_inclusive_and_does_not_initiate_deposits(): void
    {
        $path = '/alat/pengingat-saldo';
        $this->actingAs($this->member)->get($path)->assertOk();
        $this->put($path, ['threshold' => 0])->assertSessionHasErrors('threshold');
        $this->put($path, ['threshold' => 50000])->assertRedirect($path);
        $this->actingAs($this->member->refresh())->get('/dashboard')->assertSee('Saldo mencapai batas pengingat');
        $this->actingAs(User::factory()->create(['role' => 'member']))->get('/dashboard')->assertDontSee('Saldo mencapai batas pengingat');
        app(WalletService::class)->creditDeposit($this->member->id, 22, 1);
        $this->actingAs($this->member)->get('/dashboard')->assertDontSee('Saldo mencapai batas pengingat');
        $this->delete($path)->assertRedirect($path);
        $this->assertNull($this->member->refresh()->low_balance_threshold);
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('balance_mutations', 2);
    }

    public function test_social_packages_remain_curated_and_use_the_same_purchase_status_reporting_and_monitoring(): void
    {
        $category = Category::create(['name' => 'Media Sosial', 'type' => 'social', 'slug' => 'media-sosial']);
        $item = Product::where('sku', 'TSEL10')->firstOrFail();
        $item->update(['brand' => 'Kreator', 'name' => 'Kredit Kreator 10', 'category_id' => $category->id]);
        $this->assertSame('social', OfferCategory::type((object) ['category' => 'Sosial Media', 'brand' => 'Kreator', 'product_name' => 'Kredit Kreator']));
        $this->assertFalse(ProductInputProfile::forOffer('Kreator', 'social')['curated']);
        $row = app(CatalogService::class)->products('production', ['sku' => 'TSEL10'])[0];
        $this->assertSame('social', $row['category']);
        $this->actingAs($this->member);
        $this->get('/dashboard')->assertOk()->assertSee('Sosial Media')->assertSee('social.svg');
        $this->get('/daftar-harga?grup=social')->assertOk()->assertSee('Kredit Kreator')->assertDontSeeText('ML86');
        $this->get('/beli?layanan=social&brand=Kreator')->assertOk()->assertSee('Kredit Kreator');
        $order = app(TransactionService::class)->create($this->member, [
            'sku' => 'TSEL10', 'destination' => '081234567890', 'ref_id' => 'BUNDLE-001',
        ], 'production', 'api');
        $this->get('/monitoring/social')->assertOk()->assertSee('BUNDLE-001');
        app(TransactionProcessor::class)->process($order->id);
        $this->get('/riwayat?grup=social')->assertOk()->assertSee('BUNDLE-001');
        $this->get('/riwayat?grup=ppob')->assertOk()->assertDontSee('BUNDLE-001');
        $this->get('/laporan?grup=social')->assertOk()->assertSee('Kreator');
        $this->get('/laporan?grup=game')->assertOk()->assertDontSeeText('Kreator');
        $this->get('/peringkat/social')->assertOk()->assertSee('Kredit Kreator');
        $this->get('/docs')->assertSee('id="social"', false);
        $this->assertSame($order->price, $this->get('/alat/pengingat-saldo')->assertOk()->viewData('spent'));
        Http::assertNothingSent();
    }
}
