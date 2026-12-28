<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogSyncService;
use App\Services\ImportAllCatalogOffers;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OperationalPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    private string $reference;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->withoutVite();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create(['role' => 'member']);
        $this->reference = str_repeat('REF-', 25);
        app(WalletService::class)->creditDeposit($this->member->id, 1, 20000);
        $order = app(TransactionService::class)->create($this->member, [
            'ref_id' => $this->reference, 'sku' => 'FF70', 'destination' => '0012345',
        ]);
        $order->update(['needs_review' => true]);
    }

    public function test_landmarks_and_main_actions_render_without_browser_or_vite(): void
    {
        foreach ([
            ['/admin', $this->admin, 'Ringkasan operasional', ['Buka monitoring', 'Transaksi hari ini', $this->reference]],
            ['/admin/transaksi', $this->admin, 'Transaksi', ['Unduh CSV', 'Dari tanggal', $this->reference]],
            ['/admin/deposit', $this->admin, 'Deposit', ['Dari tanggal', 'Sampai tanggal', 'Unduh CSV', 'Perlu tinjauan']],
            ['/riwayat', $this->member, 'Riwayat transaksi', [$this->reference]],
            ['/beli', $this->member, 'Beli produk', ['Saldo', 'Free Fire']],
        ] as [$url, $user, $heading, $content]) {
            $html = $this->actingAs($user)->get($url)->assertOk()->assertSeeText($content)->getContent();
            $this->assertMatchesRegularExpression('~<main\b[^>]*>.*?<h1\b[^>]*>\s*'.$heading.'\s*</h1>.*?</main>~s', $html, $url);
            $this->assertSame(1, substr_count($html, '<h1'), $url);
            $this->assertStringContainsString('name="viewport"', $html);
        }
        Http::assertNothingSent();
    }

    public function test_admin_summary_transactions_and_deposits_fit_mobile_and_desktop_in_chrome(): void
    {
        $chrome = (new ExecutableFinder)->find(PHP_OS_FAMILY === 'Windows' ? 'chrome' : 'google-chrome');
        $manifest = public_path('build/manifest.json');
        if (! $chrome || ! is_file($manifest)) {
            $this->markTestSkipped('Perlu Chrome dan build Vite untuk mengukur lebar panel admin.');
        }
        $assets = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        $css = file_get_contents(public_path('build/'.$assets['resources/css/app.css']['file']));
        $frames = '';
        $product = Product::where('sku', 'ML86')->sole();
        $product->update(['status' => 'inactive', 'resume_on_sync' => true]);
        // Nomor transaksi adalah satu kata panjang tanpa spasi. W huruf terlebar yang dapat muncul di ULID.
        DB::table('transactions')->update(['trx_id' => 'SKS'.str_repeat('W', 26)]);
        $order = DB::table('transactions')->value('id');
        $pages = ['/admin', '/admin/rekonsiliasi', '/admin/transaksi', '/admin/transaksi/'.$order, '/admin/deposit', '/admin/deposit/aktivasi', '/admin/produk/'.$product->id, '/admin/produk/massal', '/admin/produk/'.$product->id.'/seller',
            '/admin/margin', '/admin/kategori', '/admin/produk/seller', '/admin/audit', '/admin/monitoring/log'];
        app(CatalogSyncService::class)->run();
        $id = DB::table('catalog_offers')->where('buyer_sku_code', 'DEMO-TSEL20')->value('id');
        DB::table('catalog_offers')->where('id', $id)->update(['category' => 'eSIM']);
        array_push($pages, '/admin/katalog', '/admin/katalog/'.$id, '/admin/produk');
        $pages[] = '/admin/company';
        $pages[] = '/admin/katalog/kurasi';
        foreach ($pages as $url) {
            if ($url === '/admin/katalog/kurasi') {
                // Petakan setelah halaman penawaran baru diperiksa.
                $category = Category::create(['type' => 'ppob', 'name' => 'eSIM', 'slug' => 'esim']);
                app(ImportAllCatalogOffers::class)->import(null, 500);
                Product::where('sku', 'DEMO-TSEL20')->update([
                    'category_id' => $category->id, 'locked' => false, 'input_profile' => 'numeric',
                ]);
            }
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            if ($url === '/admin/katalog/kurasi') {
                $this->assertStringContainsString('Tahan satu SKU', $html);
            }
            $html = preg_replace('/<link\b[^>]*>/i', '', $html);
            $document = str_replace('</head>', '<style>'.$css.'</style></head>', $html).<<<'HTML'
<script>
const main = document.querySelector('main');
const controls = [...main.querySelectorAll('a, button, input:not([type=hidden]), select')]
    .filter(el => !el.closest('fieldset[x-cloak]'));
const fits = controls.every(el => {
    const box = el.getBoundingClientRect();
    return box.width > 0 && box.height > 0 && box.left >= 0 && box.right <= innerWidth;
});
const width = document.documentElement.scrollWidth;
const ok = main.offsetWidth && main.querySelector('h1').offsetHeight && controls.length && fits && width <= innerWidth;
frameElement.dataset.result = ok ? 'PASS-' + innerWidth : 'FAIL-' + [innerWidth, width, fits].join('-');
</script>
HTML;
            foreach ([390, 1440] as $width) {
                $frames .= '<iframe width="'.$width.'" height="900" srcdoc="'.e($document).'"></iframe>';
            }
        }
        $file = storage_path('framework/admin-pages-'.bin2hex(random_bytes(8)).'.html');
        $profile = sys_get_temp_dir().'/'.basename($file, '.html');
        try {
            file_put_contents($file, '<!doctype html>'.$frames);
            $uri = 'file:///'.ltrim(str_replace('\\', '/', $file), '/');
            $process = new Process([$chrome, '--headless', '--disable-gpu', '--disable-background-networking',
                '--user-data-dir='.$profile, '--no-first-run',
                '--host-resolver-rules=MAP * ~NOTFOUND', '--window-size=1600,1050', '--dump-dom', $uri]);
            $process->setTimeout(150)->mustRun();
            preg_match_all('/data-result="([^"]+)"/', $process->getOutput(), $matches);
            $this->assertSame(array_merge(...array_fill(0, count($pages), ['PASS-390', 'PASS-1440'])), $matches[1]);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            app('files')->deleteDirectory($profile);
        }
    }
}
