<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MemberBrowserTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private string $chrome;

    protected function setUp(): void
    {
        parent::setUp();
        $chrome = (new ExecutableFinder)->find(PHP_OS_FAMILY === 'Windows' ? 'chrome' : 'google-chrome');
        if (! $chrome) {
            $this->markTestSkipped('Chrome tidak ditemukan di PATH.');
        }
        if (! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('Jalankan npm run build untuk menguji halaman member.');
        }
        $this->chrome = $chrome;
        $this->seed();
        $this->member = User::factory()->create();
        app(WalletService::class)->creditDeposit($this->member->id, 1, 50000);
        $this->actingAs($this->member)->withoutVite();
    }

    /** Jalankan HTML dan aset asli di Chrome tanpa koneksi ke pemasok atau server aplikasi. */
    private function inspectPage(string $url, string $script, int $width = 390): array
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $js = file_get_contents(public_path('build/'.$manifest['resources/js/app.js']['file']));
        $html = $this->get($url)->assertOk()->getContent();
        $html = preg_replace('/<link\b[^>]*>/i', '', $html);
        $policy = '<meta http-equiv="Content-Security-Policy" content="form-action &apos;none&apos;; connect-src &apos;none&apos;">';
        $html = str_replace('</head>', $policy.'<style>'.$css.'</style></head>', $html);
        $html .= '<script type="module">'.str_ireplace('</script', '<\/script', $js)."\n".<<<'JS'
const result = value => frameElement.setAttribute('data-report', JSON.stringify(value));
const tick = () => new Promise(resolve => setTimeout(resolve, 30));
try {
    await tick();
JS
            ."\n".$script."\n".' } catch (error) { result({error: String(error)}) }</script>';

        $file = storage_path('framework/member-'.bin2hex(random_bytes(8)).'.html');
        $profile = sys_get_temp_dir().'/'.basename($file, '.html');
        try {
            file_put_contents($file, '<!doctype html><meta charset="utf-8"><iframe sandbox="allow-scripts allow-same-origin allow-modals allow-forms" width="'.$width.'" height="844" srcdoc="'.e($html).'"></iframe>');
            $uri = 'file:///'.ltrim(str_replace('\\', '/', $file), '/');
            $process = new Process([$this->chrome, '--headless', '--disable-gpu', '--disable-background-networking',
                '--user-data-dir='.$profile, '--no-first-run', '--host-resolver-rules=MAP * ~NOTFOUND',
                '--virtual-time-budget=3000', '--window-size=1600,1050', '--dump-dom', $uri]);
            $process->setTimeout(90)->mustRun();
            $this->assertSame(1, preg_match('/data-report="([^"]+)"/', $process->getOutput(), $matches), $url);
            $report = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('error', $report);

            return $report;
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
            app('files')->deleteDirectory($profile);
        }
    }

    public function test_cancel_keeps_balance_and_confirm_submits_only_once(): void
    {
        Queue::fake();
        $report = $this->inspectPage('/beli?layanan=game&brand=Mobile%20Legends', <<<'JS'
const form = document.querySelector('#nominal');
const modal = form.querySelector('dialog');
const clicks = [];
form.submit = () => clicks.push(Object.fromEntries(new FormData(form)));
form.elements.destination.value = '0012345';
form.querySelector('[value="ML86"]').click();
await tick();
form.elements.zone.value = '1001';
const review = form.querySelector('[x-ref="review"]');
review.click();
const blocked = !modal.open && !clicks.length;
form.querySelector('[type=checkbox]').click();
review.click();
await tick();
const summary = modal.innerText;
const opened = modal.open && modal.clientWidth > 0 && modal.scrollWidth <= modal.clientWidth;
const closed = new Promise(resolve => modal.addEventListener('close', resolve, {once: true}));
form.querySelector('[x-ref="cancel"]').click();
await closed;
await Alpine.nextTick();
const cancelled = !modal.open && !clicks.length && !review.disabled;
review.click();
await tick();
const pay = form.querySelector('[x-ref="pay"]');
pay.click();
pay.click();
result({blocked, opened, summary, cancelled, clicks});
JS);
        $this->assertTrue($report['blocked']);
        $this->assertTrue($report['opened']);
        foreach (['86', '0012345', '1001', 'Rp50.000', 'Rp19.500', 'Rp30.500'] as $text) {
            $this->assertStringContainsString($text, $report['summary']);
        }
        $this->assertTrue($report['cancelled']);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(50000, app(WalletService::class)->amount($this->member->id));
        $this->assertCount(1, $report['clicks']);
        $input = $report['clicks'][0];
        $this->post('/order', $input)->assertRedirect('/riwayat');
        $this->post('/order', $input)->assertRedirect('/riwayat');
        $this->assertSame('ML86', Transaction::sole()->sku);
        $this->assertSame(30500, app(WalletService::class)->amount($this->member->id));
    }
}
