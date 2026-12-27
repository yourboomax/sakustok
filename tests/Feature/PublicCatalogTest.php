<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\Seo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function jsonLd(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);

        return array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
    }

    public function test_catalog_index_lists_sellable_categories(): void
    {
        $html = $this->get('/katalog')->assertOk()->assertSeeText('Kategori')->getContent();
        $this->assertStringContainsString('Mobile Legends', $this->get('/katalog/game')->getContent());
        $this->assertSame(1, substr_count(strtolower($html), '<h1'));
        $this->assertStringContainsString('href="'.Seo::url('katalog/game').'"', $html);

        $schemas = $this->jsonLd($html);
        $this->assertSame(['BreadcrumbList'], array_column($schemas, '@type'));
    }

    public function test_category_page_lists_brands_with_item_list(): void
    {
        config(['app.url' => 'https://sakustok.id']);
        $html = $this->get('/katalog/game')->assertOk()->assertSeeText('Layanan Game')->getContent();
        $this->assertStringContainsString('Mobile Legends', $html);
        $this->assertStringContainsString('href="https://sakustok.id/katalog/game/mobile-legends"', $html);

        $schemas = $this->jsonLd($html);
        $this->assertSame(['BreadcrumbList', 'ItemList'], array_column($schemas, '@type'));
        $names = array_column($schemas[1]['itemListElement'], 'name');
        $this->assertContains('Mobile Legends', $names);
        $this->assertSame($names, array_values(array_unique($names)));
        $this->assertStringNotContainsString('"offers"', $html);
    }

    public function test_directory_resolves_distinct_brands_with_punctuation_and_long_names_without_leaking_cost(): void
    {
        $name = 'Mobile-Legends';
        $long = 'Game & Voucher Internasional Khusus Akun Regional';
        Product::where('sku', 'ML172')->update(['brand' => $name]);
        Product::where('sku', 'FF70')->update(['brand' => $long]);
        $directory = collect($this->get('/')->assertOk()->viewData('directory'))->keyBy('name');
        $this->assertNotSame($directory['Mobile Legends']['url'], $directory[$name]['url']);
        foreach ([$name, $long, 'Mobile Legends'] as $brand) {
            $item = $directory[$brand];
            $this->assertSame(['type', 'slug', 'category', 'name', 'total', 'url', 'label', 'logo'], array_keys($item));
            $this->assertSame('game', $item['slug']);
            $this->assertNotEmpty($item['category']);
            $this->assertLessThanOrEqual(40, strlen(Seo::slug($brand)));
            $this->get($item['url'])->assertOk()->assertViewHas('heading', $brand)
                ->assertDontSee(['DEMO-ML86', 'DEMO-FF70', 'DEMO-ML172']);
        }
    }

    public function test_brand_page_shows_summary_without_prices(): void
    {
        config(['app.url' => 'https://sakustok.id']);
        $html = $this->get('/katalog/game/mobile-legends')->assertOk()->getContent();
        $this->assertStringContainsString('Harga dan pembelian hanya tersedia setelah masuk', $html);
        $this->assertSame(1, substr_count(strtolower($html), '<h1'));

        // Harga jual dan kode seller tidak boleh bocor ke halaman publik.
        foreach (Product::where('brand', 'Mobile Legends')->with(['price', 'sellers'])->get() as $product) {
            $this->assertStringNotContainsString((string) $product->price->price, $html);
            foreach ($product->sellers as $seller) {
                $this->assertStringNotContainsString($seller->buyer_sku_code, $html);
            }
        }
        $breadcrumb = $this->jsonLd($html)[0];
        $this->assertSame([1, 2, 3, 4], array_column($breadcrumb['itemListElement'], 'position'));
        $this->assertSame('https://sakustok.id/katalog/game/mobile-legends', $breadcrumb['itemListElement'][3]['item']);
    }

    public function test_inactive_products_and_unknown_slugs_are_not_found(): void
    {
        Product::query()->update(['status' => 'inactive']);
        $this->get('/katalog/game')->assertNotFound();
        $this->get('/katalog/game/mobile-legends')->assertNotFound();

        $this->seed();
        $this->get('/katalog/tidak-ada')->assertNotFound();
        $this->get('/katalog/game/tidak-ada')->assertNotFound();
        $this->get('/katalog/<script>')->assertNotFound();
        $this->get('/katalog/game/..%2Fadmin')->assertNotFound();
    }

    public function test_catalog_pages_have_unique_titles_and_absolute_canonicals(): void
    {
        config(['app.url' => 'https://sakustok.id']);
        $titles = [];
        $descriptions = [];
        foreach (['/katalog', '/katalog/game', '/katalog/game/mobile-legends'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            preg_match('/<title>(.*?)<\/title>/s', $html, $title);
            preg_match('/<meta name="description" content="(.*?)">/s', $html, $description);
            preg_match('/<link rel="canonical" href="(.*?)">/', $html, $canonical);
            preg_match('/<meta property="og:url" content="(.*?)">/', $html, $ogUrl);
            $this->assertMatchesRegularExpression('/SakuStok H2H$/', $title[1]);
            $this->assertNotSame('', $description[1]);
            $this->assertSame('https://sakustok.id'.$path, $canonical[1]);
            $this->assertSame($canonical[1], $ogUrl[1]);
            $titles[] = $title[1];
            $descriptions[] = $description[1];
        }
        $this->assertSame(count($titles), count(array_unique($titles)));
        $this->assertSame(count($descriptions), count(array_unique($descriptions)));
    }

    public function test_sitemap_includes_catalog_and_skips_missing_pages(): void
    {
        $xml = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->getContent());
        $locations = array_map(fn ($url) => (string) $url->loc, iterator_to_array($xml->url, false));
        $this->assertContains(Seo::url('katalog'), $locations);
        $this->assertContains(Seo::url('katalog/game'), $locations);
        $this->assertContains(Seo::url('katalog/game/mobile-legends'), $locations);
        $this->assertNotContains(Seo::url('katalog/tidak-ada'), $locations);
        $this->assertNotContains(Seo::url('katalog/game/tidak-ada'), $locations);

        // Produk yang dinonaktifkan hilang dari sitemap pada permintaan berikutnya.
        Product::query()->update(['status' => 'inactive']);
        $xml = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->getContent());
        $locations = array_map(fn ($url) => (string) $url->loc, iterator_to_array($xml->url, false));
        $this->assertNotContains(Seo::url('katalog/game'), $locations);
    }

    public function test_company_page_links_to_public_catalog(): void
    {
        $this->get('/produk')->assertOk()->assertSee('Jelajahi katalog publik');
    }
}
