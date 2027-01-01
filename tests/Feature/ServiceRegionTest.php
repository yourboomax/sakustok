<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\CredentialService;
use App\Support\GamePackage;
use App\Support\GameRegion;
use App\Support\ServiceBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceRegionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
    }

    /** Salinan ML86 lengkap dengan harga dan sellernya, supaya sama-sama dapat dipesan. */
    private function offer(string $sku, string $name, int $price = 19500, string $brand = 'Mobile Legends'): Product
    {
        $base = Product::with(['price', 'sellers'])->where('sku', 'ML86')->sole();
        $product = $base->replicate(['region'])->fill(['sku' => $sku, 'name' => $name, 'brand' => $brand]);
        $product->save();
        $product->price()->create($base->price->replicate(['product_id'])->fill(['price' => $price])->attributesToArray());
        $product->sellers()->create(['buyer_sku_code' => 'DEMO-'.$sku, 'cost' => $price - 500]
            + $base->sellers->first()->replicate(['product_id'])->attributesToArray());

        return $product;
    }

    #[DataProvider('names')]
    public function test_region_is_read_from_the_supplier_name(?string $expected, string $brand, string $name, string $sku = 'X'): void
    {
        $this->assertSame($expected, GameRegion::detect($brand, $name, $sku));
    }

    public static function names(): array
    {
        return [
            'tanpa label' => ['id', 'MOBILE LEGENDS', 'MOBILE LEGENDS 86 Diamond'],
            'Indonesia' => ['id', 'MOBILE LEGENDS', 'Mobile Legends 86 Diamonds (Indonesia)'],
            'Malaysia' => ['my', 'MOBILE LEGENDS', 'Mobile Legends 14 Diamonds (Malaysia)'],
            'salah ketik kapital' => ['sg', 'MOBILE LEGENDS', 'Mobile Legends 14 Diamonds (SIngapore)'],
            'kode negara' => ['br', 'Mobile Legends', '86 Diamond BR'],
            'alias merek' => ['global', 'MLBB', 'MLBB Twilight Pass (Global)'],
            'Magic Chess' => ['th', 'Magic Chess', 'Magic Chess 15 (14+1) Diamonds (Thailand)'],
            'dua wilayah' => [null, 'Mobile Legends', '86 Diamonds Malaysia Singapore'],
            'ditolak untuk akun Indonesia' => [null, 'MOBILE LEGENDS', 'MOBILE LEGENDS Weekly Diamond Pass', 'MLWEEK'],
            'bukan paket' => [null, 'MOBILE LEGENDS', 'Mobile Legends Cek Username'],
            'gim lain' => [null, 'Free Fire', 'Free Fire Malaysia 25 Diamond'],
            'gim berbeda dengan nama mirip' => [null, 'Mobile Legends Adventure', 'Mobile Legends Adventure 60 (Global)'],
        ];
    }

    public function test_saving_a_product_keeps_the_region_in_step_unless_the_supplier_states_it(): void
    {
        $product = $this->offer('ML14MY', 'Mobile Legends 14 Diamonds (Malaysia)');
        $this->assertSame('my', $product->fresh()->region);
        $product->update(['name' => 'Mobile Legends 14 Diamonds (Global)']);
        $this->assertSame('global', $product->fresh()->region);
        $product->update(['name' => 'Mobile Legends 14 Diamonds', 'region' => 'ph']);
        $this->assertSame('ph', $product->fresh()->region);
        $product->update(['status' => 'inactive']);
        $this->assertSame('ph', $product->fresh()->region);
        $product->update(['brand' => 'Free Fire']);
        $this->assertNull($product->fresh()->region);
    }

    public function test_migration_fills_existing_products_without_touching_other_brands(): void
    {
        foreach (['ML14MY' => 'Mobile Legends 14 Diamonds (Malaysia)', 'MLWEEK' => 'Mobile Legends Weekly Diamond Pass', 'ML5' => 'MOBILE LEGENDS 5 Diamond'] as $sku => $name) {
            $this->offer($sku, $name);
        }
        $migration = require database_path('migrations/2026_12_27_000011_add_product_region.php');
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('products', 'region'));
        $before = DB::table('products')->orderBy('id')->get(['sku', 'brand', 'name', 'status', 'updated_at'])->all();
        $migration->up();
        $regions = DB::table('products')->pluck('region', 'sku');
        $this->assertSame(['id', 'my', null, 'id', null], [$regions['ML86'], $regions['ML14MY'], $regions['MLWEEK'], $regions['ML5'], $regions['FF70']]);
        $this->assertEquals($before, DB::table('products')->orderBy('id')->get(['sku', 'brand', 'name', 'status', 'updated_at'])->all());
    }

    public function test_search_and_service_cards_open_the_exact_market_without_inflating_product_totals(): void
    {
        $this->offer('ML14MY', 'Mobile Legends 14 Diamonds (Malaysia)');
        $this->offer('ML15MY', 'Mobile Legends 15 Diamonds (Malaysia)');
        $this->offer('ML1SG', 'Mobile Legends 12 Diamonds (Singapura)');
        $this->offer('ML1BR', 'Mobile Legends 22 Diamonds (Brasil)')->update(['status' => 'inactive']);
        $this->offer('ML1ADV', '40 Diamonds', 20000, 'Mobile Legends Adventure');
        $this->offer('FFTH', 'Free Fire 70 Diamonds', 20000, 'Free Fire')->update(['region' => 'th']);
        $home = $this->get('/')->assertOk();
        $cards = collect($home->viewData('directory'));
        $ml = $cards->where('name', 'Mobile Legends');
        $this->assertSame(['id' => 2, 'my' => 2, 'sg' => 1], $ml->pluck('total', 'region')->all());
        $this->assertSame(['Indonesia', 'Malaysia', 'Singapura'], $ml->pluck('market')->all());
        $this->assertSame(['Reguler', 'Thailand'], $cards->where('name', 'Free Fire')->pluck('market')->all());
        $this->assertSame(1, $cards->where('name', 'Mobile Legends Adventure')->count());
        $this->assertSame($home->viewData('totals')['game'], $cards->where('type', 'game')->sum('total'));
        foreach ($ml as $item) {
            $response = $this->get($item['url'])->assertOk()->assertViewHas('region', $item['region']);
            $this->assertSame($item['total'], $response->viewData('products')->total());
        }
        $this->get('/produk/game')->assertOk()->assertSee('brand=Mobile%20Legends&amp;region=my', false);
        $this->get('/katalog/game')->assertOk()->assertSee('/katalog/game/mobile-legends?region=my', false);
        $this->assertSame(1, substr_count($this->get('/sitemap.xml')->getContent(), '/katalog/game/mobile-legends</loc>'));
        $this->actingAs(User::factory()->create())->get('/beli?layanan=game')->assertSee('brand=Mobile%20Legends&amp;region=my', false);
    }

    public function test_every_variant_discloses_its_own_package_region_and_required_target_fields(): void
    {
        $this->offer('MY86', 'Mobile Legends 78 + 8 Diamonds (Malaysia)');
        $this->offer('MY86ALT', 'Mobile Legends 86 Diamonds (Malaysia)');
        $this->offer('FIRST', 'First Top Up 50 + 5 Diamonds (Malaysia)');
        $this->offer('PASS', 'Weekly Diamond Pass (Malaysia)');
        $this->offer('MY386', '386 Diamonds (Malaysia)');
        $filters = 'brand=Mobile%20Legends&region=my&jenis_paket=bonus&q=86';
        $public = $this->get('/harga?kategori=game&'.$filters)->assertOk()
            ->assertSee(['1 produk ditemukan', '78 + 8 bonus', 'User ID + Zone ID', 'Format tujuan', 'MY86'])
            ->assertDontSee(['FIRST', 'MY86ALT', 'ML172', 'DEMO-MY86', 'Rp19.500', '19.000', 'Angka saja', 'Isian tambahan']);
        $this->assertSame(['MY86'], $public->viewData('products')->pluck('sku')->all());
        $this->get('/harga?q=MLBB')->assertSee('Mobile Legends');
        $this->get('/harga?brand[]=x&region[]=my&q[]=86&jenis_paket[]=bonus')->assertOk();
        $this->get('/harga?q=%25')->assertSee('0 produk ditemukan');
        $this->get('/katalog/game/mobile-legends?region=my&q=86')->assertOk()->assertSee(['MY86', 'MY86ALT', 'Hanya total diamond yang tercantum.', '78 + 8 bonus'])
            ->assertDontSee(['MY386', 'ML172', 'Rp19.500']);
        $this->get('/katalog/game/mobile-legends?region=my&jenis_paket=first')->assertSee(['Khusus top up pertama', 'FIRST'])->assertDontSee('MY86');
        $this->get('/katalog/game/mobile-legends?region=my&jenis_paket=pass')->assertSee('Weekly Diamond Pass')->assertDontSee('MY86');
        $this->actingAs(User::factory()->create());
        $this->get('/harga?'.$filters)->assertRedirect(route('prices.index', ['region' => 'my', 'jenis_paket' => 'bonus', 'brand' => 'Mobile Legends', 'q' => '86']));
        $this->get('/daftar-harga?kategori=game&'.$filters)->assertOk()->assertSee(['MY86', '78 + 8 bonus', 'User ID + Zone ID', 'Rp19.500', 'Spesial · API'])->assertDontSee('MY86ALT');
        $this->get('/beli?layanan=game&'.$filters)->assertOk()->assertSee(['Format tujuan: User ID + Zone ID', '78 + 8 bonus'])->assertDontSee('MY86ALT');
        $this->get('/daftar-harga?urut=termahal')->assertViewHas('products', fn ($rows) => $rows->first()['price'] === $rows->max('price'));
    }

    public function test_bonus_details_and_package_filters_cover_every_game(): void
    {
        $game = 'Genshin Impact';
        $this->offer('GI60', '60 Genesis Crystals', 15000, $game);
        $this->offer('GI330', '300 + 30 Genesis Crystals', 75000, $game);
        $this->offer('GI3300', '3280 + 20 Genesis Crystals', 700000, $game);
        $this->offer('GIWELKIN', 'Blessing of the Welkin Moon', 75000, $game);
        $skus = fn (string $url) => $this->get($url)->assertOk()->viewData('products')->pluck('sku')->sort()->values()->all();
        $page = $this->get('/harga?kategori=game&brand=Genshin%20Impact')->assertOk()->assertSee(['330 Genesis Crystals', '300 + 30 bonus', 'Nominal dengan bonus'])
            ->assertDontSee('Top up pertama</option>', false);
        $this->assertSame(['reguler', 'bonus', 'pass'], $page->viewData('kinds'));
        foreach (['/harga?kategori=game&brand=Genshin%20Impact', '/katalog/game/genshin-impact?'] as $path) {
            $this->assertSame(['GI330', 'GI3300'], $skus($path.'&jenis_paket=bonus'));
            $this->assertSame(['GIWELKIN'], $skus($path.'&jenis_paket=pass'));
            // Nominal utama maupun totalnya dapat dicari, tetapi 3.300 bukan 330.
            $this->assertSame(['GI330'], $skus($path.'&q=330'));
            $this->assertSame(['GI330'], $skus($path.'&q=300'));
        }
        // Gim yang semua paketnya sejenis tidak menampilkan pilihan yang tidak berguna.
        $this->get('/harga?kategori=game&brand=Free%20Fire')->assertViewHas('kinds', [])->assertDontSee('name="jenis_paket"', false);
        $this->assertSame(['FF70'], $skus('/harga?q=free%20fire%2070'));
        $this->assertSame(['GI330'], $skus('/harga?q=genshin%20300'));

        $this->actingAs(User::factory()->create());
        $this->assertSame(['GI330', 'GI3300'], $skus('/daftar-harga?kategori=game&brand=Genshin%20Impact&jenis_paket=bonus'));
        $buy = $this->get('/beli?layanan=game&brand=Genshin%20Impact&jenis_paket=bonus&q=330')->assertOk()->assertSee('300 + 30 bonus');
        $this->assertSame([['GI330', '330 Genesis Crystals']], array_map(fn ($item) => [$item['sku'], $item['package']], $buy->viewData('products')));
    }

    public function test_the_same_total_with_a_different_bonus_stays_a_separate_choice(): void
    {
        $this->offer('ML112A', '112 Diamonds (102 + 10 Bonus) (Malaysia)', 21000);
        $this->offer('ML112B', '112 Diamonds (101 + 11 Bonus) (Malaysia)', 22000);
        $this->offer('ML112C', '102 + 10 Diamonds (Malaysia)', 23000);
        $this->offer('ML112D', '112 Diamonds (Malaysia)', 24000);
        $total = $this->offer('ML14', '14 Diamond (Malaysia)', 3000);
        $this->offer('ML14A', '14 Diamonds (13 + 1 Bonus) (Malaysia)', 3500);
        $this->actingAs(User::factory()->create());
        $skus = fn () => array_column($this->get('/beli?layanan=game&brand=Mobile%20Legends&region=my')->assertOk()->viewData('products'), 'sku');
        $this->assertSame(['ML14', 'ML112A', 'ML112B'], $skus());
        $total->sellers()->update(['is_active' => false]);
        $this->assertSame(['ML14A', 'ML112A', 'ML112B'], $skus());
    }

    public function test_choosing_a_service_opens_its_packages_and_never_mixes_regions(): void
    {
        $this->offer('ML14MY', 'Mobile Legends 14 Diamonds (Malaysia)', 5000);
        $this->offer('MLWEEK', 'Mobile Legends Weekly Diamond Pass', 28000);
        $this->actingAs(User::factory()->create());
        $page = $this->get('/beli?layanan=game&brand=Mobile%20Legends')->assertOk()->assertViewHas('region', 'id')
            ->assertSee('Paket hanya masuk ke akun Mobile Legends wilayah Indonesia.')->assertDontSee('ML14MY')->assertDontSee('MLWEEK');
        $this->assertSame(['ML86', 'ML172'], array_column($page->viewData('products'), 'sku'));
        $this->assertSame(['id' => 2, 'my' => 1, GameRegion::UNKNOWN => 1], $page->viewData('regions'));

        $page = $this->get('/beli?layanan=game&brand=Mobile%20Legends&region=my')->assertOk()->assertViewHas('region', 'my')->assertDontSee('86 Diamonds');
        $this->assertSame(['ML14MY'], array_column($page->viewData('products'), 'sku'));
        $this->get('/beli?layanan=game&brand=Mobile%20Legends&region='.GameRegion::UNKNOWN)->assertOk()->assertSee('Wilayah paket ini belum pasti.');
        // Wilayah dari SKU yang dibuka lewat daftar harga lebih kuat daripada pilihan pada tautan.
        $this->get('/beli?sku=ML14MY&region=id')->assertOk()->assertViewHas('region', 'my')->assertViewHas('initialSku', 'ML14MY');
        $this->get('/beli?layanan=game&brand=Free%20Fire')->assertOk()->assertViewHas('regions', [])->assertDontSee('Wilayah akun');
        $this->get('/beli?layanan=game&brand=Mobile%20Legends&region=zz')->assertSessionHasErrors('region');
    }

    public function test_identical_packages_show_once_with_the_cheapest_orderable_sku(): void
    {
        $this->offer('ML5', 'MOBILE LEGENDS 5 Diamond', 2100);
        $cheap = $this->offer('ML5ID', 'Mobile Legends 5 (4+1) Diamonds (Indonesia)', 2000);
        $this->offer('ML1128', 'Mobile Legends 1.128 Diamonds (Indonesia)', 290000);
        $this->actingAs(User::factory()->create());
        $skus = fn (string $query) => array_column($this->get('/beli?'.$query)->assertOk()->viewData('products'), 'sku');
        $brand = 'layanan=game&brand=Mobile%20Legends';
        $this->assertSame(['ML5ID', 'ML86', 'ML172', 'ML1128'], $skus($brand));
        $this->assertContains('ML5', $skus('sku=ML5'));
        $this->assertNotContains('ML5ID', $skus('sku=ML5'));
        $this->assertSame(['ML1128'], $skus($brand.'&q=1128'));
        $this->assertSame([], $skus($brand.'&q=tidak-ada'));
        // SKU murah yang sellernya mati tidak boleh menutupi SKU lain yang masih bisa dipesan.
        $cheap->sellers()->update(['is_active' => false]);
        $this->assertSame(['ML5', 'ML86', 'ML172', 'ML1128'], $skus($brand));
    }

    public function test_price_list_filters_by_region_and_drops_choices_from_another_category(): void
    {
        $this->offer('ML14MY', 'Mobile Legends 14 Diamonds (Malaysia)', 5000);
        $this->actingAs(User::factory()->create());
        $this->get('/daftar-harga?kategori=game&brand=Mobile%20Legends')->assertOk()->assertSee('3 produk ditemukan')->assertSee('name="region"', false)
            ->assertSee('data-live-filter', false)->assertDontSee('>Tampilkan<', false);
        $this->get('/daftar-harga?kategori=game&brand=Mobile%20Legends&region=my')->assertSee('1 produk ditemukan')->assertSee('ML14MY')->assertDontSee('172 Diamonds');
        $this->get('/daftar-harga?kategori=pulsa&brand=Mobile%20Legends&region=my')->assertOk()->assertSee('Pulsa 10.000')->assertDontSee('name="region"', false);
    }

    public function test_api_and_csv_state_the_region_without_changing_the_existing_columns(): void
    {
        $this->offer('ML14MY', 'Mobile Legends 14 Diamonds (Malaysia)', 5000);
        $member = User::factory()->create();
        $keys = app(CredentialService::class)->issue($member, 'production', ['127.0.0.1'], null);
        $time = (string) now()->timestamp;
        $rows = collect($this->get('/api/v1/products', ['X-API-Key' => $keys['key'], 'X-Timestamp' => $time,
            'X-Signature' => hash_hmac('sha256', $time.'.', $keys['secret'])])->assertOk()->json('data'))->keyBy('sku');
        $this->assertSame(['my', 'id', null], [$rows['ML14MY']['region'], $rows['ML86']['region'], $rows['TSEL10']['region']]);
        $this->assertSame('Mobile Legends', $rows['ML14MY']['brand']);
        $csv = $this->actingAs($member)->get('/integrasi/produk.csv')->assertOk()->streamedContent();
        $this->assertStringStartsWith('sku,name,brand,category,needs_zone,price,status,region,nominal_base,nominal_bonus,nominal_unit', $csv);
        $this->assertStringContainsString('active,my', $csv);
    }

    public function test_public_catalog_opens_indonesia_first_and_ignores_unknown_regions(): void
    {
        $this->offer('ML14MY', 'Mobile Legends 14 Diamonds (Malaysia)', 5000);
        $this->offer('ML1050', 'Mobile Legends 1.050 Diamonds (Indonesia)', 260000);
        $names = fn (string $query) => collect($this->get('/katalog/game/mobile-legends'.$query)->assertOk()->viewData('products')->items())->pluck('name')->all();
        $this->assertSame(['86 Diamonds', '172 Diamonds', 'Mobile Legends 1.050 Diamonds (Indonesia)'], $names(''));
        $this->assertSame(['Mobile Legends 14 Diamonds (Malaysia)'], $names('?region=my'));
        $this->assertSame($names(''), $names('?region=tidak-ada'));
        $this->assertSame($names(''), $names('?region[]=my'));
    }

    public function test_every_mapped_logo_is_a_local_file_and_unknown_brands_use_an_icon(): void
    {
        $logos = json_decode(file_get_contents(resource_path('data/service-logos.json')), true, flags: JSON_THROW_ON_ERROR);
        $files = array_map(fn (string $name) => public_path('images/layanan/'.$name.'.webp'), array_unique(array_values($logos)));
        $this->assertSame([], array_values(array_filter($files, fn (string $file) => ! is_file($file) || filesize($file) > 25_000)));
        $this->assertEqualsCanonicalizing($files, glob(public_path('images/layanan/*')), 'Berkas logo tanpa pemakai harus dibuang.');
        $this->assertSame('images/layanan/mobile-legends.webp', ServiceBrand::logo(' MOBILE  Legends '));
        $this->assertNull(ServiceBrand::logo('Merek Baru'));
        $this->blade('<x-brand-logo brand="Merek Baru" type="pulsa" />')->assertSee('services/pulsa.svg');
        foreach (glob(public_path('images/sakustok/services/*.svg')) as $icon) {
            $this->assertNotFalse(simplexml_load_file($icon), $icon);
        }
        $this->assertFileExists(public_path('images/sakustok/services/digital.svg'));
    }

    public function test_names_are_tidied_only_for_display(): void
    {
        $this->assertSame(['Mobile Legends', 'GoPay', 'AXIS', 'Arena of Valor', 'Free Fire', 'Zenless Zone Zero'],
            array_map(ServiceBrand::label(...), ['MOBILE LEGENDS', 'GO PAY', 'AXIS', 'ARENA OF VALOR', 'FREE FIRE', 'Zenless Zone Zero']));
        $this->assertSame('Mobile Legends 86 Diamond', ServiceBrand::product('MOBILE LEGENDS 86 Diamond', 'MOBILE LEGENDS'));
        $this->assertSame('86 Diamonds', GamePackage::read('Mobile Legends 86 (78+8) Diamonds (Malaysia)', 'MOBILE LEGENDS')->label);
        $this->assertSame('10.030 Diamonds', GamePackage::read('MOBILE LEGENDS 10030 Diamond', 'MOBILE LEGENDS')->label);
        $this->assertSame('First Top Up 50+5 Diamonds', GamePackage::read('Mobile Legends First Top Up 50+5 Diamonds (Brazil)', 'MOBILE LEGENDS')->label);
        $this->assertSame('Telkomsel 10.000', ServiceBrand::package('Telkomsel 10.000', 'TELKOMSEL'));
    }
}
