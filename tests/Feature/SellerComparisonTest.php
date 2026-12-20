<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\SellerComparison;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SellerComparisonTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Queue::fake();
        $this->seed();
        $this->product = Product::where('sku', 'ML86')->firstOrFail();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function seller(int $cost = 19000, array $extra = [])
    {
        return $this->product->sellers()->create($extra + [
            'supplier' => 'mock', 'buyer_sku_code' => uniqid('private-'),
            'seller_name' => 'private-contact', 'cost' => $cost,
        ]);
    }

    private function attempt(int $id, int $seconds, string $result = 'success', array $extra = []): void
    {
        $time = now()->subSeconds($seconds);
        $transaction = DB::table('transactions')->insertGetId($extra + [
            'trx_id' => uniqid('T'), 'ref_id' => uniqid('R'), 'user_id' => auth()->id(),
            'product_id' => $this->product->id, 'sku' => 'ML86', 'destination' => '0012345678',
            'price' => 19500, 'cost' => 19000, 'max_cost' => 19000, 'status' => 'success',
            'mode' => 'production', 'environment' => 'mock', 'created_at' => $time,
            'finalized_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transaction_attempts')->insert([
            'transaction_id' => $transaction, 'supplier_product_id' => $id,
            'supplier_ref_id' => uniqid('private-'), 'result' => $result,
            'created_at' => $time, 'updated_at' => now(),
        ]);
    }

    public function test_admin_only_search_pagination_and_environment(): void
    {
        $url = '/admin/pemasok';
        $other = Product::where('environment', 'sandbox')->firstOrFail();
        $this->get($url.'/'.$other->id)->assertNotFound();
        $this->get($url.'?q=86%20diamonds&status=active')->assertOk()->assertSee('ML86')->assertDontSee('FF70');
        $this->get($url.'?q=FF70')->assertSee('FF70')->assertDontSee('ML86');
        $this->get($url.'?q=0')->assertSee('FF70')->assertDontSee('ML86');
        $this->get($url.'?status=inactive')->assertSee('Produk tidak ditemukan');
        foreach (range(1, 31) as $i) {
            $this->product->replicate()->fill(['sku' => sprintf('ZZ%02d', $i)])->save();
        }
        $this->get($url.'?q=ZZ&page=2')->assertSee('ZZ31')->assertDontSee('ZZ30');
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
        $this->get($url.'/'.$this->product->id)->assertForbidden();
    }

    public function test_cost_margin_staleness_empty_and_ties(): void
    {
        $service = app(SellerComparison::class);
        $id = $this->product->id;
        $first = $this->seller(19000, ['priority' => 1]);
        $second = $this->seller(19000, ['priority' => 1]);
        $this->seller(19001);
        $this->seller(0);
        $this->seller(1, ['is_blocked' => true]);
        $this->seller(2, ['is_active' => false]);
        $this->seller(3, ['updated_at' => now()->subDays(2)]);
        $this->seller(4, ['supplier' => 'sandbox']);
        $rows = $service->detail($id, 'biaya')['rows'];
        $this->assertCount(8, $rows);
        $this->assertSame([$first->id, $second->id], [$rows[0]['seller']->id, $rows[1]['seller']->id]);
        $this->assertSame(500, $rows[0]['margin']);
        $this->assertCount(3, array_filter($rows, fn ($row) => ! $row['issues']));
        $this->get('/admin/pemasok/'.$id)->assertSee('Margin kurang')->assertSee('Pembaruan basi')->assertSee('Diblokir');
        $this->product->update(['status' => 'inactive']);
        $this->get('/admin/pemasok/'.$id)->assertSee('Tidak ada kandidat');
        $this->product->update(['status' => 'active']);
        $this->product->price()->delete();
        $this->get('/admin/pemasok/'.$id)->assertSee('Harga belum valid')->assertSee('Tidak ada kandidat');
        $this->product->sellers()->delete();
        $this->get('/admin/pemasok/'.$id)->assertSee('Belum ada seller');
    }

    public function test_recent_confirmation_must_match_environment_and_cost(): void
    {
        $seller = $this->seller(17000, ['updated_at' => now()->subDays(2)]);
        $sync = DB::table('catalog_syncs')->insertGetId([
            'source' => 'mock', 'environment' => 'mock', 'status' => 'success',
        ]);
        DB::table('catalog_offers')->insert([
            'catalog_sync_id' => $sync, 'buyer_sku_code' => $seller->buyer_sku_code,
            'source' => 'mock', 'environment' => 'testing', 'product_name' => 'Demo',
            'brand' => 'Demo', 'category' => 'game', 'seller_name' => 'private-contact',
            'cost' => 17000, 'available' => true, 'updated_at' => now(),
        ]);
        $best = fn () => app(SellerComparison::class)->detail($this->product->id, 'biaya')['rows'][0]['seller']->id;
        $this->assertNotSame($seller->id, $best());
        $offer = DB::table('catalog_offers')->where('catalog_sync_id', $sync);
        $offer->update(['environment' => 'mock', 'cost' => 17001]);
        $this->assertNotSame($seller->id, $best());
        $offer->update(['cost' => 17000]);
        $this->assertSame($seller->id, $best());
    }

    public function test_read_only_strategies_isolate_history(): void
    {
        $this->freezeTime();
        $fast = $this->seller(18500);
        $steady = $this->seller(18000);
        $cheap = $this->seller(17000);
        foreach (range(1, 5) as $i) {
            $this->attempt($fast->id, $i);
            $this->attempt($steady->id, 12);
        }
        $this->attempt($fast->id, 20, 'failed');
        $this->attempt($cheap->id, 1);
        foreach ([['environment' => 'live'], ['mode' => 'sandbox'], ['sku' => 'FF70'],
            ['product_id' => Product::where('sku', 'FF70')->value('id')]] as $extra) {
            $this->attempt($fast->id, 90, 'failed', $extra);
        }
        $this->attempt($fast->id, 31 * 86400);
        $writes = [];
        DB::listen(function ($event) use (&$writes) {
            if (preg_match('/^\s*(insert|delete|update|replace)/i', $event->sql)) {
                $writes[] = $event->sql;
            }
        });
        foreach (['cepat' => [$fast, $steady], 'andal' => [$steady, $fast], 'biaya' => [$cheap, $steady]] as $strategy => [$one, $two]) {
            $response = $this->get('/admin/pemasok/'.$this->product->id.'?pilih='.$strategy)
                ->assertOk()->assertSee('Sampel simulasi')->assertSee('83,33%')->assertSee('3 dtk')
                ->assertDontSee('private-')->assertDontSee('0012345678');
            $rows = $response->viewData('rows');
            $this->assertSame([$one->id, $two->id], [$rows[0]['seller']->id, $rows[1]['seller']->id]);
        }
        $this->assertSame([], $writes);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_live_history_is_separate_and_queries_are_bounded(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false]);
        $this->product->update(['environment' => 'live']);
        $seller = $this->seller(17000, ['supplier' => 'digiflazz']);
        $this->attempt($seller->id, 10, 'success', ['environment' => 'live']);
        $this->attempt($seller->id, 20, 'failed');
        $this->get('/admin/pemasok/'.$this->product->id.'?pilih=andal')
            ->assertOk()->assertSee('Riwayat aktual')->assertSee('100,00%')->assertSee('Tidak ada kandidat');
        foreach (range(1, 20) as $i) {
            $this->seller(18000, ['supplier' => 'digiflazz']);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $rows = app(SellerComparison::class)->detail($this->product->id, 'biaya')['rows'];
        $this->assertCount(22, $rows);
        $this->assertLessThanOrEqual(4, count(DB::getQueryLog()));
        DB::disableQueryLog();
        Http::assertNothingSent();
    }

    public function test_responsive_admin_views_in_chrome(): void
    {
        $chrome = (new ExecutableFinder)->find('google-chrome');
        if (! $chrome || ! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('Perlu Chrome dan build Vite.');
        }
        $this->seller(17500);
        $this->product->update(['name' => str_repeat('Contoh', 15)]);
        $css = file_get_contents(glob(public_path('build/assets/app-*.css'))[0]);
        foreach (['/admin/pemasok', '/admin/pemasok/'.$this->product->id] as $url) {
            $html = $this->withoutVite()->get($url)->assertOk()->getContent();
            $html = preg_replace('/<link\b[^>]*>/i', '', $html);
            $file = tempnam(storage_path('framework'), 'seller-').'.html';
            try {
                $document = str_replace('</head>', '<style>'.$css.'</style></head>', $html).<<<'HTML'
<script>
const main = document.querySelector('main');
const links = [...main.querySelectorAll('a')];
const right = Math.max(...links.map(a => a.getBoundingClientRect().right));
const width = document.documentElement.scrollWidth;
parent.document.title = main.offsetWidth && width <= innerWidth && right <= innerWidth && links.every(a => a.offsetHeight)
    ? 'PASS-' + innerWidth : 'FAIL-' + [innerWidth, width, right, main.offsetWidth].join('-');
</script>
HTML;
                foreach ([390, 1440] as $width) {
                    file_put_contents($file, '<!doctype html><title>Loading</title><iframe width="'.$width.'" height="900" srcdoc="'.e($document).'"></iframe>');
                    $process = new Process([$chrome, '--headless', '--disable-gpu', '--disable-background-networking',
                        '--host-resolver-rules=MAP * ~NOTFOUND', '--window-size=1600,1050', '--dump-dom', 'file://'.$file]);
                    $process->setTimeout(20)->mustRun();
                    preg_match('/<title>([^<]+)<\/title>/', $process->getOutput(), $matches);
                    $this->assertSame('PASS-'.$width, $matches[1] ?? '', $url);
                }
            } finally {
                unlink($file);
                unlink(substr($file, 0, -5));
            }
        }
    }
}
