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
        $html .= '<script>window.fetch = async () => Response.error()</script><script type="module">'.str_ireplace('</script', '<\/script', $js)."\n".<<<'JS'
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
            $this->assertArrayNotHasKey('error', $report, $report['error'] ?? '');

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
const review = form.querySelector('[x-ref="review"]');
const pay = form.querySelector('[x-ref="pay"]');
// Alpine dan event close dialog bisa selesai pada frame berbeda. Sisakan waktu
// dalam anggaran virtual Chrome (3 detik) untuk melaporkan langkah yang gagal.
const deadline = performance.now() + 2400;
const waitFor = async (ready, message) => {
    while (!ready()) {
        if (performance.now() >= deadline) throw new Error(message);
        await tick();
    }
};
const clicks = [];
form.submit = () => clicks.push(Object.fromEntries(new FormData(form)));
form.elements.destination.value = '0012345';
form.querySelector('[value="ML86"]').click();
await waitFor(() => !review.disabled && !form.elements.zone.disabled && form.elements.zone.required, 'Nominal belum siap');
form.elements.zone.value = '1001';
review.click();
const blocked = !modal.open && !clicks.length;
form.querySelector('[type=checkbox]').click();
review.click();
await waitFor(() => modal.open && modal.innerText.includes('1001'), 'Ringkasan zona belum tampil');
const summary = modal.innerText;
const opened = modal.open && modal.clientWidth > 0 && modal.scrollWidth <= modal.clientWidth;
let closed = false;
modal.addEventListener('close', () => { closed = true; }, {once: true});
form.querySelector('[x-ref="cancel"]').click();
await waitFor(() => closed && !modal.open && !review.disabled, 'Dialog belum selesai ditutup');
const cancelled = !modal.open && !clicks.length && !review.disabled;
review.click();
await waitFor(() => modal.open && !pay.disabled && pay.clientWidth > 0, 'Tombol bayar belum siap');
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

    public function test_detail_pauses_in_background_and_stops_on_final_status(): void
    {
        Queue::fake();
        $this->post('/order', [
            'ref_id' => 'BROWSER-POLL', 'sku' => 'ML86', 'destination' => '0012345678',
            'zone' => '1001', 'max_price' => 19500,
        ])->assertRedirect('/riwayat');
        $order = Transaction::sole();
        $this->assertSame('pending', $order->status);
        $report = $this->inspectPage('/riwayat/'.$order->id, <<<'JS'
const row = document.querySelector('[data-order]');
const id = Number(row.dataset.order);
let calls = 0;
window.fetch = async url => {
    calls++;
    if (url.searchParams.get('ids') !== String(id)) throw new Error('ID keliru');
    return Response.json({orders: [{id, status: 'success', label: 'Berhasil',
        message: '<b>Selesai</b>', sn: 'XYZ-123', finalized_at: '12:00 WIB'}]});
};
const visible = async active => {
    Object.defineProperty(document, 'hidden', {configurable: true, value: !active});
    document.dispatchEvent(new Event('visibilitychange'));
    await tick();
};
await visible(false);
const background = calls;
await visible(true);
await visible(false);
await visible(true);
result({background, calls, status: row.querySelector('[data-status]').innerText,
    sn: row.querySelector('[data-sn]').innerText, message: row.querySelector('[data-message]').innerText,
    final: row.querySelector('[data-finalized]').innerText, stopped: row.querySelector('[data-polling]').hidden});
JS);
        $this->assertSame([
            'background' => 0, 'calls' => 1, 'status' => 'Berhasil', 'sn' => 'XYZ-123',
            'message' => '<b>Selesai</b>', 'final' => '12:00 WIB', 'stopped' => true,
        ], $report);
    }

    public function test_member_pages_fit_mobile_and_desktop(): void
    {
        app(WalletService::class)->creditDeposit($this->member->id, 2, 1000000000);
        $this->member->forceFill(['name' => str_repeat('Reseller', 10)])->save();
        $this->post('/order', [
            'ref_id' => str_repeat('A', 100), 'sku' => 'ML86', 'destination' => '0012345678',
            'zone' => '1001', 'max_price' => 19500,
        ])->assertRedirect('/riwayat');
        Transaction::sole()->product->update([
            'name' => str_repeat('Diamonds', 10), 'description' => str_repeat('Paket', 200), 'notes' => str_repeat('Uji', 160),
        ]);

        foreach (['/beli', '/beli?layanan=game&brand=Mobile%20Legends', '/riwayat', '/dashboard'] as $url) {
            foreach ([390, 1440] as $width) {
                $report = $this->inspectPage($url, <<<'JS'
const main = document.querySelector('main');
const visible = [...main.querySelectorAll('a, button, input, select, h1, strong')]
    .filter(node => node.offsetWidth && node.offsetHeight);
const balance = document.querySelector('[aria-label="Ringkasan akun"] .tabular-nums');
const outside = visible.filter(node => {
    const rect = node.getBoundingClientRect();
    return rect.left < -1 || rect.right > innerWidth + 1;
}).map(node => node.outerHTML.slice(0, 100));
result({balanceFits: !balance || balance.scrollWidth <= balance.clientWidth, width: innerWidth, scroll: document.documentElement.scrollWidth, outside,
    heading: main.querySelector('h1').innerText, controls: visible.length});
JS, $width);
                $this->assertTrue($report['balanceFits'], $url.' @ '.$width);
                $this->assertSame($width, $report['width']);
                $this->assertNotEmpty($report['heading']);
                $this->assertGreaterThan(2, $report['controls']);
                $this->assertSame([], $report['outside'], $url.' @ '.$width);
                $this->assertLessThanOrEqual($width, $report['scroll'], $url.' @ '.$width);
            }
        }
    }
}
