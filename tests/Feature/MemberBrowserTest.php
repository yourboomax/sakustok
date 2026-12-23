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
    private function pageHtml(string $url, string $script = ''): string
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $js = file_get_contents(public_path('build/'.$manifest['resources/js/app.js']['file']));
        $html = $this->get($url)->assertOk()->getContent();
        $html = preg_replace('/<link\b[^>]*>/i', '', $html);
        $policy = '<meta http-equiv="Content-Security-Policy" content="form-action &apos;none&apos;; connect-src &apos;none&apos;">';
        $html = str_replace('</head>', $policy.'<style>'.$css.'</style></head>', $html);

        return $html.'<script>window.fetch = async () => Response.error()</script><script type="module">'
            .str_ireplace('</script', '<\/script', $js)."\n".$script."\n</script>";
    }

    public function test_guests_can_open_faq_and_status_without_false_availability(): void
    {
        auth()->logout();
        foreach ([390, 1440] as $width) {
            foreach (['/faq', '/status'] as $url) {
                $report = $this->inspectPage($url, <<<'JS'
const main = document.querySelector('main');
const questions = [...main.querySelectorAll('#faq summary')];
questions.forEach(q => q.click());
await tick();
const services = [...main.querySelectorAll('dd')].map(el => el.innerText.trim());
result({ fits: document.documentElement.scrollWidth <= innerWidth,
    available: questions.length ? main.innerText.includes('Deposit belum tersedia.') && main.innerText.includes('Pembelian belum tersedia.')
        && !!main.querySelector('a[href$="/status"]') : services.length === 2 && services.every(s => s === 'Belum tersedia'),
    visible: !!main.offsetHeight && !/Deposit siap|Pembelian siap/.test(main.innerText) });
JS, $width);
                $this->assertSame(['fits' => true, 'available' => true, 'visible' => true], $report, $url);
            }
        }
    }

    public function test_public_contact_only_offers_the_form_without_configured_channels(): void
    {
        auth()->logout();
        foreach ([390, 1440] as $width) {
            foreach (['/', '/kontak'] as $url) {
                $report = $this->inspectPage($url, <<<'JS'
const section = document.getElementById('kontak');
const field = section.querySelector('textarea[name="message"]');
const bounds = field.getBoundingClientRect();
result({ channel: section.innerText.includes('Formulir kontak') && !/Hotline|Telepon bantuan|Email bantuan/.test(section.innerText),
    fits: bounds.width > 0 && bounds.left >= 0 && bounds.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth });
JS, $width);
                $this->assertSame(['channel' => true, 'fits' => true], $report);
            }
        }
    }

    public function test_verification_failure_recovery_is_visible_on_mobile_and_desktop(): void
    {
        $this->member->forceFill(['email_verified_at' => null])->save();
        foreach ([390, 1440] as $width) {
            $this->withSession(['status' => 'verification-send-failed']);
            $report = $this->inspectPage('/verify-email', <<<'JS'
const message = document.querySelector('[role="alert"]');
const button = document.querySelector('form[action$="/email/verification-notification"] button');
result({ fits: document.documentElement.scrollWidth <= innerWidth, retry: button.offsetHeight > 0,
    help: message.querySelector('a[href$="/kontak"]').offsetHeight > 0 });
JS, $width);
            $this->assertSame(['fits' => true, 'retry' => true, 'help' => true], $report);
        }
    }

    public function test_guest_can_read_whatsapp_notice_and_privacy_on_mobile_and_desktop(): void
    {
        auth()->logout();
        foreach ([390, 1440] as $width) {
            foreach (['/register', '/privasi'] as $url) {
                $report = $this->inspectPage($url, <<<'JS'
const field = document.querySelector('input[name="whatsapp"]');
const notice = field ? document.getElementById(field.getAttribute('aria-describedby')) : document.body;
result({ fits: document.documentElement.scrollWidth <= innerWidth,
    notice: !!notice?.offsetHeight && notice.innerText.includes('Nomor WhatsApp') && notice.innerText.includes('email'),
    link: field ? !!document.querySelector('a[href$="/privasi"]') : document.body.innerText.includes('riwayat audit') });
JS, $width);
                $this->assertSame(['fits' => true, 'notice' => true, 'link' => true], $report);
            }
        }
    }

    public function test_invoice_review_quota_is_visible_without_a_second_payment_form(): void
    {
        $this->activateDeposits();
        config(['h2h.tripay.max_active_invoices' => 1]);
        $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'CASE-REVIEW', 'needs_review' => true]);
        foreach ([390, 1440] as $width) {
            $report = $this->inspectPage('/deposit', <<<'JS'
result({ full: document.body.innerText.includes('Kuota tagihan penuh'),
    form: !!document.querySelector('select[name="method"]'), fits: document.documentElement.scrollWidth <= innerWidth });
JS, $width);
            $this->assertSame(['full' => true, 'form' => false, 'fits' => true], $report);
        }
    }

    public function test_deposit_form_blocks_a_second_submit_in_the_same_tick(): void
    {
        $this->activateDeposits();
        config(['h2h.tripay.max_active_invoices' => 0]);
        $report = $this->inspectPage('/deposit', <<<'JS'
const form = document.querySelector('select[name="method"]').form;
const attempt = () => form.dispatchEvent(new Event('submit', { cancelable: true }));
result({ first: attempt(), second: attempt(), quota: document.body.innerText.includes('Tagihan aktif:') });
JS);
        $this->assertSame(['first' => true, 'second' => false, 'quota' => false], $report);
        $this->assertDatabaseCount('deposits', 0);
    }

    private function inspectPage(string $url, string $script, int $width = 390): array
    {
        $html = $this->pageHtml($url, <<<'JS'
const result = value => frameElement.setAttribute('data-report', JSON.stringify(value));
const tick = () => new Promise(resolve => setTimeout(resolve, 30));
try {
    await tick();
JS
            ."\n".$script."\n".' } catch (error) { result({error: String(error)}) }');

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
        // Jam virtual --dump-dom bisa habis sebelum Chrome mengirim event close.
        $process = new Process(['node', base_path('tests/confirm-purchase.mjs'), $this->chrome]);
        $process->setInput($this->pageHtml('/beli?layanan=game&brand=Mobile%20Legends'));
        $process->setTimeout(90)->mustRun();
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $report['errors']);
        $this->assertTrue($report['blocked']);
        $this->assertTrue($report['opened']);
        $this->assertTrue($report['cancelFocused']);
        foreach (['86', '0012345', '1001', 'Rp50.000', 'Rp19.500', 'Rp30.500'] as $text) {
            $this->assertStringContainsString($text, $report['summary']);
        }
        $this->assertTrue($report['cancelled']);
        $this->assertSame(1, $report['closes']);
        $this->assertTrue($report['reviewFocused']);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(50000, app(WalletService::class)->amount($this->member->id));
        $this->assertCount(1, $report['clicks']);
        $input = $report['clicks'][0];
        $this->assertSame('0012345', $input['destination']);
        $this->assertSame('1001', $input['zone']);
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
