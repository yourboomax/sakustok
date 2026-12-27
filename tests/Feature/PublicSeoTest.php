<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Faq;
use App\Support\Seo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicSeoTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> Path publik yang wajib terindeks. */
    private function publicPaths(): array
    {
        return ['/', '/tentang', '/produk', '/keunggulan', '/cara-kerja', '/harga', '/faq', '/kontak', '/testimoni', '/ketentuan', '/privasi', '/docs'];
    }

    private function html(string $path): string
    {
        return $this->get($path)->assertOk()->getContent();
    }

    private function meta(string $html, string $pattern): array
    {
        preg_match_all($pattern, $html, $matches);

        return array_values(array_filter(array_map('trim', $matches[1])));
    }

    public function test_public_navigation_uses_real_pages_for_buyers_and_resellers(): void
    {
        $this->seed();
        foreach ([...$this->publicPaths(), '/produk/game', '/katalog/game/mobile-legends', '/register'] as $path) {
            $html = $this->html($path);
            $this->assertDoesNotMatchRegularExpression('/href="[^"\s]*#/i', $html, $path);
            $this->assertStringNotContainsString('Daftar reseller', $html);
        }
        $this->get('/')->assertSee(['Untuk kebutuhan pribadi dan usaha', 'Beli untuk sendiri', route('prices.public'), route('company.page', 'keunggulan')]);
        $this->get('/keunggulan')->assertOk()->assertSee(['Favorit saya', 'Nama toko pada contoh struk', 'Saldo kembali jika pesanan gagal']);
        $this->get('/produk/game')->assertSee('Mobile Legends')->assertDontSee('Telkomsel');
        $this->get('/produk/asing')->assertNotFound();
        $this->get('/docs/asing')->assertNotFound();
        foreach (Seo::DOC_TOPICS as $key => $label) {
            $html = $this->html('/docs/'.$key);
            $this->assertStringContainsString('id="'.$key.'"', $html);
            $this->assertStringContainsString('href="'.Seo::url('docs/'.$key).'"', $html);
            $this->assertSame(1, substr_count($html, '<section id="') - substr_count($html, '<section id="newsletter"'));
            $this->assertDoesNotMatchRegularExpression('/href="[^"\s]*#/i', $html);
        }
    }

    public function test_homepage_shows_the_store_example_without_api_payloads(): void
    {
        $this->get('/')->assertOk()->assertSee('reseller-720.webp')->assertSee('reseller-1240.webp')
            ->assertSee('Daftar gratis')->assertSee('Struk atas nama toko Anda')->assertSee(route('docs'))
            ->assertDontSee('<pre', false)->assertDontSee('X-API-Key')->assertDontSee('INV-240087');
        foreach ([720, 1240] as $size) {
            $this->assertSame([$size, $size], array_slice(getimagesize(public_path("images/beranda/reseller-$size.webp")), 0, 2));
        }
    }

    public function test_public_pages_do_not_name_suppliers_in_content_or_metadata(): void
    {
        $this->seed();
        foreach ([...$this->publicPaths(), '/status', '/login', '/register', '/katalog', '/katalog/game', '/katalog/game/mobile-legends'] as $path) {
            $this->assertDoesNotMatchRegularExpression('/omni[\s_-]*saku|digi[\s_-]*flazz|vip[\s_-]*(?:p?ayment|reseller)/iu', $this->html($path), $path);
        }
        $this->assertStringNotContainsString('shop-kicker', $this->html('/'));
    }

    public function test_every_public_page_has_one_h1_and_unique_title_and_description(): void
    {
        $titles = [];
        $descriptions = [];
        foreach ($this->publicPaths() as $path) {
            $html = $this->html($path);
            $this->assertTrue(mb_check_encoding($html, 'UTF-8'), "Halaman {$path} tidak UTF-8 valid.");
            $this->assertSame(1, substr_count(strtolower($html), '<h1'), "Halaman {$path} harus punya tepat satu h1.");
            // Heading berikutnya tidak boleh lompat dari h1 ke h3.
            $this->assertDoesNotMatchRegularExpression('/<h3/i', strstr($html, '<h2', true) ?: $html, "Halaman {$path} punya h3 sebelum h2.");

            $title = $this->meta($html, '/<title>(.*?)<\/title>/s');
            $description = $this->meta($html, '/<meta name="description" content="(.*?)">/s');
            $this->assertCount(1, $title, "Halaman {$path} butuh satu title.");
            $this->assertCount(1, $description, "Halaman {$path} butuh satu meta description.");
            $this->assertStringContainsString('SakuStok H2H', $title[0]);
            $titles[$path] = $title[0];
            $descriptions[$path] = $description[0];
        }
        $this->assertSame(count($titles), count(array_unique($titles)), 'Title harus unik per halaman.');
        $this->assertSame(count($descriptions), count(array_unique($descriptions)), 'Meta description harus unik per halaman.');
    }

    public function test_canonical_and_open_graph_are_absolute_and_match_the_page(): void
    {
        config(['app.url' => 'https://sakustok.id']);
        foreach ($this->publicPaths() as $path) {
            $html = $this->html($path);
            $expected = $path === '/' ? 'https://sakustok.id/' : 'https://sakustok.id'.$path;
            $this->assertSame([$expected], $this->meta($html, '/<link rel="canonical" href="(.*?)">/'), "Canonical {$path}.");
            $this->assertSame($this->meta($html, '/<title>(.*?)<\/title>/s'), $this->meta($html, '/<meta property="og:title" content="(.*?)">/'));
            $this->assertSame([$expected], $this->meta($html, '/<meta property="og:url" content="(.*?)">/'));
            $this->assertSame(['website'], $this->meta($html, '/<meta property="og:type" content="(.*?)">/'));
            $this->assertCount(1, $this->meta($html, '/<meta name="twitter:card" content="(.*?)">/'));
            $this->assertCount(1, $this->meta($html, '/<meta property="og:image" content="(.*?)">/'));
            $this->assertSame('https://sakustok.id/images/sakustok/apple-touch-icon.png', $this->meta($html, '/<meta property="og:image" content="(.*?)">/')[0]);
        }
    }

    public function test_company_pages_use_their_own_description_not_the_homepage_copy(): void
    {
        $home = $this->meta($this->html('/'), '/<meta name="description" content="(.*?)">/')[0];
        foreach (array_keys(Seo::companyPages()) as $page) {
            $description = $this->meta($this->html('/'.$page), '/<meta name="description" content="(.*?)">/')[0];
            $this->assertNotSame($home, $description, "Deskripsi /{$page} menyalin beranda.");
            $this->assertNotSame(Seo::companyPage($page)['title'], $description);
        }
    }

    public function test_structured_data_appears_only_where_its_content_is_rendered(): void
    {
        $schema = function (string $path): array {
            preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $this->html($path), $matches);

            return array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
        };
        $types = fn (array $schemas) => array_map(fn (array $schema) => $schema['@type'], $schemas);

        $this->assertSame(['Organization', 'WebSite'], $types($schema('/')));
        $this->assertSame(['BreadcrumbList'], $types($schema('/tentang')));
        $this->assertSame(['BreadcrumbList', 'FAQPage'], $types($schema('/faq')));
        $this->assertSame([], $schema('/docs'));

        $home = $schema('/');
        $this->assertSame(config('app.url').'/', $home[1]['url']);
        $this->assertSame(config('app.url').'/#organization', $home[0]['@id']);
        $this->assertSame(config('app.url').'/#website', $home[1]['@id']);
        $this->assertSame(['@id' => config('app.url').'/#organization'], $home[1]['publisher']);

        $breadcrumb = $schema('/tentang')[0];
        $this->assertSame([1, 2], array_column($breadcrumb['itemListElement'], 'position'));
        $this->assertSame(config('app.url').'/', $breadcrumb['itemListElement'][0]['item']);
        $this->assertSame(config('app.url').'/tentang', $breadcrumb['itemListElement'][1]['item']);

        $faq = $schema('/faq')[1];
        $rendered = $this->html('/faq');
        $this->assertSame(array_keys(Faq::items([])), array_column($faq['mainEntity'], 'name'));
        foreach ($faq['mainEntity'] as $question) {
            $this->assertStringContainsString(e($question['name']), $rendered, 'Pertanyaan schema harus tampil di halaman.');
            $this->assertStringContainsString(e($question['acceptedAnswer']['text']), $rendered);
        }
        $this->assertArrayNotHasKey('offers', $home[0]);
        $this->assertArrayNotHasKey('aggregateRating', $home[0]);
    }

    public function test_faq_schema_follows_the_rendered_answers(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => true]);
        $html = $this->html('/faq');
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
        $faq = json_decode($matches[1][1], true, flags: JSON_THROW_ON_ERROR);
        $answers = array_column(array_column($faq['mainEntity'], 'acceptedAnswer'), 'text');
        $this->assertContains('Pembelian belum tersedia. Dokumentasi dan kunci Development sudah dapat dipakai untuk menyiapkan integrasi.', $answers);
        $this->assertContains('Deposit belum tersedia. Jangan mengirim pembayaran tanpa tagihan dari akun SakuStok Anda.', $answers);
        $this->assertStringContainsString('Pembelian belum tersedia', $html);
    }

    public function test_sitemap_lists_only_public_urls_and_is_valid_xml(): void
    {
        $this->seed();
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml, 'Sitemap harus XML valid.');
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getDocNamespaces()['']);

        $locations = array_map(fn ($url) => (string) $url->loc, iterator_to_array($xml->url, false));
        foreach ($this->publicPaths() as $path) {
            // Halaman wajib ada; URL katalog tambahan diuji terpisah di PublicCatalogTest.
            $this->assertContains(Seo::url($path), $locations, "Sitemap harus memuat {$path}.");
        }
        $this->assertSame($locations, array_values(array_unique($locations)), 'Sitemap tidak boleh memuat URL ganda.');
        foreach ($xml->url as $url) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', (string) $url->lastmod);
        }
        foreach (['/admin', '/dashboard', '/integrasi', '/profile', '/api', '/login', '/register'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
    }

    public function test_sitemap_lastmod_follows_catalog_changes(): void
    {
        $this->seed();
        $before = (string) simplexml_load_string($this->get('/sitemap.xml')->getContent())->url[1]->lastmod;
        $this->travel(2)->days();
        DB::table('products')->update(['updated_at' => now()]);
        $after = (string) simplexml_load_string($this->get('/sitemap.xml')->getContent())->url[1]->lastmod;
        $this->assertNotSame($before, $after);
    }

    public function test_robots_allows_docs_and_advertises_the_sitemap(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));
        $this->assertMatchesRegularExpression('/^Sitemap: https:\/\/sakustok\.id\/sitemap\.xml$/m', $robots);
        $this->assertMatchesRegularExpression('/^Allow: \/docs$/m', $robots);
        foreach (['/admin', '/dashboard', '/integrasi', '/profile'] as $private) {
            $this->assertMatchesRegularExpression('/^Disallow: '.preg_quote($private, '/').'$/m', $robots);
        }
    }

    public function test_pages_render_the_configured_canonical_after_private_redirects(): void
    {
        $this->get('/sitemap.xml')->assertOk();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/profile')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false);
    }
}
