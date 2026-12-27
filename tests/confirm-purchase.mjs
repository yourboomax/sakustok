import { readFileSync } from 'node:fs';
import { chromium } from 'playwright-core';

const html = readFileSync(0, 'utf8');
const browser = await chromium.launch({
    executablePath: process.argv[2],
    args: ['--disable-background-networking', '--host-resolver-rules=MAP * ~NOTFOUND'],
});

try {
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', (route) => route.abort());
    await page.setContent(html, { timeout: 3000 });

    const form = page.locator('#nominal');
    const review = form.locator('[x-ref="review"]');
    const modal = form.locator('dialog[x-ref="confirmation"][open]');
    const cancel = modal.locator('[x-ref="cancel"]');
    page.setDefaultTimeout(2400);
    await form.evaluate((el) => {
        el.clicks = [];
        el.closes = 0;
        el.submit = () => el.clicks.push(Object.fromEntries(new FormData(el)));
        el.querySelector('dialog[x-ref="confirmation"]').addEventListener('close', () => el.closes++);
    });

    // Satu batas waktu untuk seluruh interaksi, termasuk pengembalian fokus oleh Alpine.
    const deadline = performance.now() + 2400;
    const remaining = () => {
        const timeout = Math.ceil(deadline - performance.now());
        if (timeout <= 0) throw new Error('Konfirmasi pembelian melebihi batas 2400 ms.');
        return { timeout };
    };
    await form.locator('[name="destination"]').fill('0012345', remaining());
    await form.locator('[value="ML86"]').check(remaining());
    await form.locator('[name="zone"]:required:enabled').fill('1001', remaining());
    await review.click(remaining());
    const blocked = await form.evaluate(
        (el) =>
            el.querySelector('[type="checkbox"]').validity.valueMissing &&
            !el.querySelector('dialog[x-ref="confirmation"]').open &&
            !el.clicks.length
    );
    await form.locator('[type="checkbox"]').check(remaining());
    await review.click(remaining());
    await modal.getByText('1001', { exact: true }).waitFor(remaining());
    const summary = await modal.innerText(remaining());
    const opened = await modal.evaluate((el) => el.open && el.clientWidth > 0 && el.scrollWidth <= el.clientWidth);
    const cancelFocused = await cancel.evaluate((el) => el === document.activeElement);
    await cancel.click(remaining());
    await form.locator('[x-ref="review"]:enabled:focus').waitFor(remaining());
    const afterCancel = await form.evaluate((el) => ({
        cancelled: !el.querySelector('dialog[x-ref="confirmation"]').open && !el.clicks.length,
        reviewFocused: document.activeElement === el.querySelector('[x-ref="review"]'),
        closes: el.closes,
    }));
    await review.click(remaining());
    const pay = modal.locator('[x-ref="pay"]:enabled');
    await pay.waitFor(remaining());
    // Dua klik dalam satu giliran, sebelum Alpine sempat menonaktifkan tombol.
    await pay.evaluate((el) => {
        el.click();
        el.click();
    });
    const clicks = await form.evaluate((el) => el.clicks);
    process.stdout.write(JSON.stringify({ errors, blocked, opened, summary, cancelFocused, ...afterCancel, clicks }));
} finally {
    await browser.close();
}
