<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\H2hPricing;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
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
        $this->member = User::factory()->create(['role' => 'member']);
        app(WalletService::class)->creditDeposit($this->member->id, 1, 50000);
        $this->actingAs($this->member)->withoutVite();
    }

    /** Jalankan HTML dan aset asli di Chrome tanpa koneksi ke pemasok atau server aplikasi. */
    private function pageHtml(string $url, string $script = ''): string
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        // srcdoc tidak memiliki server aset. Uji tata letak dengan font produksi yang sesungguhnya.
        foreach ($manifest as $asset) {
            if (str_ends_with($asset['file'], '.woff2')) {
                $font = base64_encode(file_get_contents(public_path('build/'.$asset['file'])));
                $css = str_replace('/build/'.$asset['file'], 'data:font/woff2;base64,'.$font, $css);
            }
        }
        $entry = $url === '/alat/2fa-live' ? 'resources/js/authenticator.js' : 'resources/js/app.js';
        $js = file_get_contents(public_path('build/'.$manifest[$entry]['file']));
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

    public function test_payment_stays_in_a_modal_and_replaces_the_va_only_after_a_confirmed_status(): void
    {
        $this->activateDeposits();
        foreach ([360, 1440] as $width) {
            $report = $this->inspectPage('/deposit', <<<'JS'
const start = location.href;
const method = document.querySelector('select[name=method]');
const form = method.form;
const button = form.querySelector('button[type=submit]');
const dialog = document.querySelector('dialog[data-deposit-popup]');
const calls = [];
const summary = { method:'BRIVA', nominal:100000, admin:0, unique:458, channel:0, total:100458,
    credit:99300, deduction:700, quote:'synthetic', valid_for:300, until:'10.05 WIB' };
let paid = false;
window.fetch = async (url, init) => {
    const path = new URL(url).pathname;
    if (path.endsWith('/deposit/rincian')) return Response.json(summary);
    if (path.endsWith('/deposit/status')) {
        calls.push('status');
        return Response.json({invoices:[{id:15, state:paid ? 'paid' : 'unpaid'}], balance:paid ? 149300 : null});
    }
    if (path.endsWith('/deposit') && init.method === 'POST') {
        calls.push(init.body.get('terms') === '1' && init.body.get('quote') === 'synthetic' ? 'create' : 'bad');
        return Response.json({id:15, reference:'DEMO', method:'BRI Virtual Account', kind:'va', state:'unpaid',
            payment:'00000012345678', remaining:300, summary, details:'/deposit/15'}, {status:201});
    }
    throw new Error('Hanya rute deposit SakuStok yang boleh dipanggil');
};
method.value = 'BRIVA';
method.dispatchEvent(new Event('change', {bubbles:true}));
const data = new DataTransfer();
data.setData('text/plain','Rp100.000,00');
form.elements.amount.dispatchEvent(new ClipboardEvent('paste',{clipboardData:data,bubbles:true,cancelable:true}));
await new Promise(resolve => setTimeout(resolve, 650));
const blocked = button.disabled;
form.elements.terms.click();
await tick();
button.click();
button.click();
await tick();
const number = dialog.querySelector('#popup-account')?.value;
const local = location.href === start && dialog.open && !dialog.querySelector('a[href*="tripay"]');
const fits = dialog.scrollWidth <= dialog.clientWidth + 1;
const check = dialog.querySelector('.fund-pending button.sks-primary');
check?.click();
await tick();
const stillWaiting = !!dialog.querySelector('#popup-account') && !dialog.querySelector('.fund-confirmed');
paid = true;
check?.click();
await tick();
result({blocked, number, local, fits, stillWaiting, calls, done:dialog.innerText.includes('+Rp99.300')
    && dialog.innerText.includes('Rp149.300') && !dialog.querySelector('#popup-account')});
JS, $width);
            $this->assertSame(['blocked' => true, 'number' => '00000012345678', 'local' => true, 'fits' => true,
                'stillWaiting' => true, 'calls' => ['create', 'status', 'status'], 'done' => true], $report);
        }
        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_binance_modal_copies_exact_amount_and_id_and_disables_payment_after_submission(): void
    {
        $this->activateDeposits();
        config(['binance.enabled' => true, 'binance.members' => (string) $this->member->id,
            'binance.pay_id' => 'DEMO0001', 'binance.account' => 'SakuStok Simulasi']);
        foreach ([320, 390, 1440] as $width) {
            $report = $this->inspectPage('/deposit', <<<'JS'
const dialog = document.querySelector('dialog[data-deposit-popup]');
const copied = [], requests = [];
const start = location.href;
Object.defineProperty(navigator, 'clipboard', { configurable:true, value:{ writeText:async text => copied.push(text) } });
window.fetch = async (url, init) => {
    if (String(url).endsWith('/deposit/rincian')) {
        return Response.json({method:'BINANCE', nominal:500000, credit:500000, total:500000, quote:'demo',
            valid_for:300, conversion:{usdt:'31.88', rate:'Rp15.683,81', minutes:30}});
    }
    if (url !== '/deposit/15/bukti-binance' || init.method !== 'POST') throw new Error('Tujuan tidak sesuai');
    requests.push(init.body.get('binance_reference'));
    return Response.json({id:15, state:'submitted', balance:null});
};
const method = document.querySelector('select[name=method]');
method.value = 'BINANCE';
method.dispatchEvent(new Event('change', {bubbles:true}));
method.form.elements.amount.value = '500000';
method.form.elements.amount.dispatchEvent(new Event('input', {bubbles:true}));
await new Promise(resolve => setTimeout(resolve, 650));
const amounts = [...document.querySelectorAll('.fund-at-glance strong, .fund-review .fund-total dd')].map(el => el.textContent);
window.dispatchEvent(new CustomEvent('deposit-open',{detail:{
    id:15, method:'Binance Pay USDT', kind:'binance', reference:'SIMULASI', state:'unpaid', remaining:1800,
    binance:{payId:'DEMO0001', account:'SakuStok Simulasi', usdt:'31.88', rate:'Rp15.683,81'},
    submit:'/deposit/15/bukti-binance', details:'/deposit/15', summary:{credit:500000, total:500000}
}}));
await tick();
const fits = dialog.open && dialog.scrollWidth <= dialog.clientWidth + 1;
dialog.querySelector('[aria-label="Salin jumlah USDT"]').click();
dialog.querySelector('[aria-label="Salin Pay ID"]').click();
await tick();
const form = dialog.querySelector('input[name=binance_reference]').form;
form.elements.binance_reference.value = 'DEMO-000-001';
form.requestSubmit();
form.requestSubmit();
await tick();
result({fits, amounts, copied, requests, pending: location.href === start && dialog.innerText.includes('Bukti sedang diperiksa')
    && !dialog.innerText.includes('Deposit berhasil') && !dialog.querySelector('#pay-id') && !dialog.querySelector('form')});
JS, $width);
            $this->assertSame(['fits' => true, 'amounts' => ['31.88 USDT', 'Rp500.000', '31.88 USDT', 'Rp500.000'],
                'copied' => ['31.88', 'DEMO0001'], 'requests' => ['DEMO-000-001'], 'pending' => true], $report);
        }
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

    public function test_portal_and_member_grids_keep_equal_cards_after_fonts_load(): void
    {
        // Nama pendek dapat menyamarkan luapan menu akun di lebar tablet.
        $this->member->forceFill(['name' => str_repeat('W', 100)])->save();
        foreach (['/dashboard' => '.service-tile', '/beli?layanan=game&brand=Mobile%20Legends' => '.nominal-option',
            '/daftar-harga' => '.price-row', '/laporan' => '.report-stats > div:not(:last-child)',
            '/produk' => '.public-brand-grid > a', '/' => '.shop-categories button'] as $path => $selector) {
            if ($path === '/') {
                auth()->logout();
            }
            $widths = $path === '/dashboard' ? [320, 390, 640, 768, 899, 900, 1024, 1440] : [320, 390, 768, 1440];
            foreach ($widths as $width) {
                $script = <<<'JS'
await document.fonts.ready;
const cards = [...document.querySelectorAll('CARD_SELECTOR')].filter(el => el.offsetWidth);
const equal = key => {
    const dims = cards.map(el => el.getBoundingClientRect()[key]);
    return Math.max(...dims) - Math.min(...dims) < 1;
};
result({
    hasCards: cards.length >= 2,
    fonts: ['Sora Variable', 'Plus Jakarta Sans Variable'].every(family =>
        [...document.fonts].some(face => face.family.includes(family) && face.status === 'loaded')),
    widths: equal('width'), heights: equal('height'),
    pageOverflow: Math.max(0, document.documentElement.scrollWidth - innerWidth),
    cardsFit: cards.every(el => el.scrollWidth <= el.clientWidth + 1 && el.scrollHeight <= el.clientHeight + 1),
});
JS;
                $report = $this->inspectPage($path, str_replace('CARD_SELECTOR', $selector, $script), $width);
                $this->assertSame([
                    'hasCards' => true, 'fonts' => true, 'widths' => true, 'heights' => true, 'pageOverflow' => 0, 'cardsFit' => true,
                ], $report, $path.' @ '.$width);
            }
        }
    }

    public function test_long_codes_and_names_keep_price_rows_aligned_and_detail_keeps_the_full_text(): void
    {
        $product = Product::where('sku', 'ML86')->firstOrFail();
        $product->forceFill([
            'sku' => str_repeat('Z', 58).'001234',
            'name' => str_repeat('Nama produk cukup panjang ', 4).'Lanjutan',
            'brand' => str_repeat('Merek', 18),
        ])->save();
        $product->price()->update(['price' => 9295750000, 'special_price' => 9205500000]);
        foreach ([320, 768, 1440] as $width) {
            $report = $this->inspectPage('/daftar-harga', <<<'JS'
await document.fonts.ready;
const rows = [...document.querySelectorAll('.price-row')];
const long = rows.find(el => el.classList.contains('price-long'));
const heights = rows.map(el => el.offsetHeight);
const aligned = Math.max(...heights) - Math.min(...heights) <= 1;
const amounts = [...long.querySelectorAll('.price-amount strong')];
const prices = amounts.length === 2 && amounts.every(el => el.getClientRects().length === 1);
long.querySelector('.detail-button').click();
await tick();
const modal = long.querySelector('dialog');
const full = modal.open && modal.innerText.includes('Z'.repeat(58) + '001234')
    && modal.innerText.includes('Lanjutan') && modal.innerText.includes('Rp9.205.500.000');
const fits = modal.scrollWidth <= modal.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth;
modal.querySelector('button.sks-primary').click();
result({ aligned, prices, full, fits, closed: !modal.open });
JS, $width);
            $this->assertSame(['aligned' => true, 'prices' => true, 'full' => true, 'fits' => true, 'closed' => true], $report, 'Layar '.$width);
        }
    }

    public function test_search_finds_the_member_api_key_first_and_escape_resets_the_drawer(): void
    {
        foreach ([320, 1440] as $width) {
            $report = $this->inspectPage('/dashboard', <<<'JS'
if (innerWidth < 1024) {
    document.querySelector('[aria-label="Buka menu"]').click();
    await tick();
}
const root = document.querySelector(innerWidth < 1024 ? '#menu-member' : '.sks-sidebar');
const field = root.querySelector('[aria-label="Cari menu"]');
const findMenu = async value => {
    field.value = value;
    field.dispatchEvent(new Event('input', {bubbles:true}));
    await tick();
    return Array.from(root.querySelectorAll('.menu-results a'), el => new URL(el.href).pathname);
};
const primary = (await findMenu('api'))[0];
const key = await findMenu('api key');
const pin = await findMenu('PIN');
const deposit = await findMenu('isi saldo');
const printer = await findMenu('cetak struk');
const none = await findMenu('tidakadahasil');
field.focus();
field.dispatchEvent(new KeyboardEvent('keydown', {key:'Escape', bubbles:true}));
await tick();
const nav = root.querySelector('.sks-nav');
const drawerOpen = innerWidth >= 1024 || document.querySelector('[aria-label="Buka menu"]').getAttribute('aria-expanded') === 'true';
result({primary, key, pin, deposit, printer, none, cleared: !field.value && !nav.hidden && drawerOpen && root.querySelector('.menu-results').hidden});
JS, $width);
            $this->assertSame(['/integrasi', ['/integrasi'], ['/profile/pin'], ['/deposit'], ['/panduan/printer'], [], true],
                array_values($report));
        }
    }

    public function test_local_authenticator_uses_a_public_rfc_vector_and_clears_on_page_exit(): void
    {
        $report = $this->inspectPage('/alat/2fa-live', <<<'JS'
const field = document.querySelector('#local-secret');
const generate = document.querySelector('#local-generate');
const read = () => document.querySelector('#local-code').textContent;
const start = value => {
    field.value = value;
    field.dispatchEvent(new Event('input', {bubbles:true}));
    generate.click();
};
start('bad-key');
const rejectsInvalid = !document.querySelector('#local-error').hidden;
const original = Date.now;
Date.now = () => 59000;
// Vektor uji publik untuk SHA-1 dari RFC 6238, lampiran B.
start('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
const code = read();
const emptied = field.value === '';
window.dispatchEvent(new Event('pagehide'));
Date.now = original;
result({rejectsInvalid, code, emptied, cleared: document.querySelector('#local-copy').disabled && !/\d/.test(read())});
JS, 320);
        $this->assertSame([true, '287082', true, true], array_values($report));
    }

    public function test_mobile_operator_selection_keeps_number_private_and_makes_only_one_request(): void
    {
        $report = $this->inspectPage('/beli?layanan=pulsa', <<<'JS'
const field = document.querySelector('input[data-operator]');
const switcher = document.querySelector('[data-service-switch]');
const requests = [];
// Tangkap maksud navigasi saja: dokumen uji berada dalam iframe tanpa origin situs.
document.addEventListener('click', (event) => {
    const link = event.target.closest('.operator-list a, .buy-tabs a');
    if (!link) return;
    event.preventDefault();
    requests.push(new URL(link.href).search);
}, true);
const type = (number) => {
    field.value = '';
    for (const digit of number) {
        field.value += digit;
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }
};
type('085123456789');
const ambiguous = requests.length;
type('081234567890');
switcher.value = 'game';
switcher.dispatchEvent(new Event('change', { bubbles: true }));
result({ visible: !!switcher.offsetWidth, ambiguous, requests });
JS);
        $this->assertSame(['visible' => true, 'ambiguous' => 0, 'requests' => [
            '?layanan=pulsa&jenis=pulsa&brand=Telkomsel', '?layanan=game',
        ]], $report);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_price_filters_run_by_themselves_and_keep_the_letters_typed_meanwhile(): void
    {
        $answer = json_encode($this->get('/daftar-harga?q=172')->assertOk()->getContent(), JSON_THROW_ON_ERROR | JSON_HEX_TAG);
        $report = $this->inspectPage('/daftar-harga', str_replace('ANSWER', $answer, <<<'JS'
const asked = [];
let open;
window.fetch = async url => {
    asked.push(new URL(url).search);
    await new Promise(resolve => { open = resolve; });
    return Object.defineProperty(new Response(ANSWER), 'redirected', {value: false});
};
history.replaceState = () => {};
const field = () => document.querySelector('[data-live-filter] [name="q"]');
const type = value => { field().value = value; field().dispatchEvent(new Event('input', {bubbles: true})); };
const before = document.querySelectorAll('.price-row').length;
const button = [...document.querySelectorAll('button')].some(el => el.offsetWidth && /Tampilkan|Terapkan/.test(el.innerText));
const pause = () => new Promise(resolve => setTimeout(resolve, 400));
type('17');
type('172');
await pause();
const busy = document.documentElement.classList.contains('is-live');
type('1723');
open();
await tick();
await tick();
const kept = field().value;
await pause();
open();
await tick();
await tick();
document.querySelector('.price-row .detail-button').click();
await tick();
const rows = document.querySelectorAll('.price-row').length;
const alive = document.querySelector('.price-row dialog').open;
document.querySelector('.price-row dialog').close();
const category = document.querySelector('[name="kategori"]');
category.value = 'pulsa';
category.dispatchEvent(new Event('change', {bubbles: true}));
await tick();
result({button, busy, before, kept, rows, alive,
    said: document.getElementById('live-status').textContent, asked});
JS));
        $this->assertSame([
            'button' => false, 'busy' => true, 'before' => 4, 'kept' => '1723', 'rows' => 1, 'alive' => true,
            'said' => '1 produk ditemukan.', 'asked' => ['?q=172', '?q=1723', '?kategori=pulsa&q=1723'],
        ], $report);
    }

    public function test_guest_can_filter_public_brands_and_reset_without_reloading(): void
    {
        auth()->logout();
        $report = $this->inspectPage('/', <<<'JS'
const search = document.querySelector('.shop-search input');
const links = () => [...document.querySelectorAll('.brand-results a')].filter(a => a.offsetWidth);
const initial = links().length;
document.querySelector('.shop-categories button').click();
await tick();
const filtered = links().length < initial && links().every(a => a.pathname.includes('/katalog/game/'));
search.value = 'mobiLE leG';
search.dispatchEvent(new Event('input', {bubbles:true}));
await tick();
const brand = links().length === 1 && links()[0].pathname.endsWith('/game/mobile-legends');
document.querySelector('.shop-controls button').click();
await tick();
result({ filtered, brand, reset: links().length === initial && search.value === '' });
JS);
        $this->assertSame(['filtered' => true, 'brand' => true, 'reset' => true], $report);
    }

    public function test_api_status_and_mode_tabs_switch_together_without_submitting_or_transferring_passwords(): void
    {
        $report = $this->inspectPage('/integrasi', <<<'JS'
const sandbox = document.getElementById('api-sandbox');
const production = document.getElementById('api-production');
const selector = sandbox.querySelector('select[aria-describedby="mode-help-sandbox"]');
const password = sandbox.querySelector('input[type="password"]');
let submits = 0;
document.addEventListener('submit', event => { event.preventDefault(); submits++; });
const visible = async panel => {
    for (let i = 0; i < 10 && !panel.offsetWidth; i++) await tick();
};
const initiallySandbox = !!sandbox.offsetWidth && !production.offsetWidth;
password.value = 'not-sent';
selector.value = 'production';
selector.dispatchEvent(new Event('change', {bubbles:true}));
await visible(production);
const prodActive = document.querySelector('[aria-controls="api-production"]').ariaPressed === 'true'
    && !!production.offsetWidth && !sandbox.offsetWidth
    && production.querySelector('select[aria-describedby="mode-help-production"]').value === 'production'
    && production.querySelector('[name="ip_whitelist"]').required;
document.querySelector('[aria-controls="api-sandbox"]').click();
await visible(sandbox);
result({ initiallySandbox, prodActive, back: !!sandbox.offsetWidth && !production.offsetWidth && selector.value === 'sandbox',
    cleared: !password.value && !production.querySelector('input[type="password"]').value, submits });
JS, 320);
        $this->assertSame([
            'initiallySandbox' => true, 'prodActive' => true, 'back' => true, 'cleared' => true, 'submits' => 0,
        ], $report);
        $this->assertDatabaseCount('api_credentials', 0);
    }

    public function test_switching_environment_hides_the_just_issued_key_before_displaying_the_other_panel(): void
    {
        View::composer('api.credentials', fn ($view) => $view->with('issued', [
            'mode' => 'sandbox', 'key' => 'demo-only', 'secret' => 'demo-only',
        ]));
        $report = $this->inspectPage('/integrasi', <<<'JS'
const fields = [...document.querySelectorAll('[data-sensitive]')];
const visible = () => fields.filter(n => n.offsetWidth).length;
const before = visible();
document.querySelector('[aria-controls="api-production"]').click();
await Promise.resolve();
await Promise.resolve();
result({ before, otherPanel: !!document.querySelector('#api-production').offsetWidth, after: visible() });
JS, 390);
        $this->assertSame(['before' => 2, 'otherPanel' => true, 'after' => 0], $report);
        $this->assertDatabaseCount('api_credentials', 0);
    }

    public function test_api_key_and_its_form_shortcut_are_visible_on_the_first_phone_screen(): void
    {
        foreach (['sandbox', 'production'] as $mode) {
            $report = $this->inspectPage('/integrasi?mode='.$mode, <<<'JS'
await document.fonts.ready;
const panel = document.querySelector('.api-settings article:not([hidden])');
const ids = panel.querySelectorAll('.api-identity .api-readonly');
const link = panel.querySelector('.api-form-link');
const target = document.getElementById(link.hash.substring(1));
result({
    aligned: ids.length === 2 && ids[0].offsetTop === ids[1].offsetTop && ids[0].offsetHeight === ids[1].offsetHeight,
    firstScreen: link.getBoundingClientRect().bottom <= innerHeight - 64,
    form: target.querySelector('input[name=mode]').value,
    fits: document.documentElement.scrollWidth <= innerWidth,
});
JS, 320);
            $this->assertSame(['aligned' => true, 'firstScreen' => true, 'form' => $mode, 'fits' => true], $report);
        }
    }

    public function test_admin_can_select_a_brand_and_read_its_rates_in_both_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        app(H2hPricing::class)->configure($admin, 'Mobile Legends', '3.25', '2');
        $this->actingAs($admin);
        $report = $this->inspectPage(route('admin.pricing.index'), <<<'JS'
const form = document.querySelector('#harga-h2h form');
const select = form.querySelector('select[name="brand"]');
select.value = 'mobile legends';
select.dispatchEvent(new Event('change', { bubbles: true }));
await tick();
const fields = new FormData(form);
result({
    brand: fields.get('brand'), basic: fields.get('basic'), special: fields.get('special'),
    fits: form.getBoundingClientRect().right <= innerWidth && form.scrollWidth <= form.clientWidth + 1,
});
JS, 320);
        $this->assertSame(['brand' => 'mobile legends', 'basic' => '3,25', 'special' => '2,00', 'fits' => true], $report);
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
