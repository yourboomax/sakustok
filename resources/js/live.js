import { operatorOf } from './operator';

/**
 * Filter dan pilihan layanan langsung berjalan saat diubah, tanpa tombol dan tanpa memuat ulang halaman.
 * Server tetap merender hasilnya. Bila permintaan gagal, halaman dibuka dengan cara biasa.
 */
const TYPED = 'input:not([type="checkbox"], [type="radio"], [type="date"], [type="hidden"])';

const address = () => location.pathname + location.search;
let shown = address();
let running = null;
let timer = null;

const status = () => {
    let node = document.getElementById('live-status');
    if (!node) {
        node = Object.assign(document.createElement('p'), {
            id: 'live-status',
            className: 'sr-only',
        });
        node.setAttribute('role', 'status');
        document.body.append(node);
    }
    return node;
};

/** ID tujuan yang sudah diketik tetap ada saat berpindah halaman nominal pada layanan yang sama. */
const typedValues = (area) =>
    [...area.querySelectorAll('[data-live-keep]')].map((input) => [input.name, input.dataset.liveKeep, input.value]);

const filters = (field) => field.form?.matches('[data-live-filter]');

function replace(area, incoming, keepTyped) {
    const focused = area.contains(document.activeElement) ? document.activeElement : null;
    const typed = typedValues(area);
    const fields = keepTyped ? [...area.querySelectorAll(TYPED)].filter(filters) : [];
    const twin = (field) => [...area.querySelectorAll(`[name="${CSS.escape(field.name)}"]`)].find(filters);
    area.replaceChildren(...incoming.childNodes);
    typed.forEach(([name, key, value]) => {
        const input = area.querySelector(`[name="${CSS.escape(name)}"]`);
        if (value && input?.dataset.liveKeep === key) input.value = value;
    });
    // Kolom yang masih diketik dipasang kembali supaya huruf yang masuk selama permintaan tidak hilang.
    fields.forEach((field) => {
        const fresh = twin(field);
        if (fresh && (field === focused || field.value !== fresh.value)) fresh.replaceWith(field);
    });
    if (focused?.name)
        (focused.isConnected ? focused : twin(focused))?.focus({
            preventScroll: true,
        });
}

async function visit(url, { push = false, keepTyped = false } = {}) {
    running?.abort();
    const request = (running = new AbortController());
    document.documentElement.classList.add('is-live');
    try {
        const response = await fetch(url, {
            headers: { Accept: 'text/html' },
            credentials: 'same-origin',
            signal: request.signal,
        });
        // Pengalihan berarti sesi berakhir atau isian ditolak. Pesannya hanya ada pada halaman yang dituju.
        if (!response.ok || response.redirected) throw new Error('Halaman perlu dibuka biasa');
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const incoming = page.querySelector('[data-live]');
        const area = document.querySelector('[data-live]');
        if (!incoming || !area) throw new Error('Isi halaman tidak dikenali');
        if (request.signal.aborted || running !== request) return null;
        if (push) history.pushState({}, '', url);
        else history.replaceState(history.state, '', url);
        shown = address();
        document.title = page.title;
        replace(area, incoming, keepTyped);
        status().textContent = area.querySelector('[data-live-summary]')?.textContent.trim() || 'Hasil diperbarui.';
        return area;
    } catch {
        if (!request.signal.aborted) location.assign(url);
        return null;
    } finally {
        if (running === request) {
            running = null;
            document.documentElement.classList.remove('is-live');
        }
    }
}

function run(form) {
    clearTimeout(timer);
    const [from, until] = ['from', 'until'].map((name) => form.elements.namedItem(name));
    if (from && until) {
        const reversed = from.value && until.value && from.value > until.value;
        until.setCustomValidity(reversed ? 'Tanggal akhir harus sama atau setelah tanggal mulai.' : '');
    }
    if (!form.reportValidity()) return;
    const url = new URL(form.getAttribute('action') || location.pathname, document.baseURI);
    const filled = [...new FormData(form)].filter(([, value]) => typeof value === 'string' && value !== '');
    url.search = new URLSearchParams(filled).toString();
    if (url.pathname + url.search !== shown || running) visit(url, { keepTyped: true });
}

document.addEventListener('input', (event) => {
    const field = event.target;
    if (field.matches('[data-operator]')) {
        const operator = operatorOf(field.value);
        const current = field.closest('.buy-main')?.querySelector('[data-operator-link][aria-current]')?.dataset.operatorLink;
        // Satu permintaan per perubahan awalan, bukan satu permintaan per digit nomor pelanggan.
        if (operator === field.dataset.detected) return;
        field.dataset.detected = operator ?? '';
        if (running?.operator && running.operator !== operator) running.abort();
        const link = operator && field.closest('.buy-main')?.querySelector(`[data-operator-link="${operator}"]`);
        if (link && current !== operator) link.click();
        return;
    }
    if (!filters(field) || !field.matches(TYPED)) return;
    clearTimeout(timer);
    // Formulir dibaca saat jeda selesai, karena hasil sebelumnya bisa sudah mengganti formulir lama.
    timer = setTimeout(() => run(field.form), 350);
});

document.addEventListener('change', (event) => {
    const field = event.target;
    if (field.matches('[data-service-switch]')) {
        field.closest('.buy-main').querySelectorAll('.buy-tabs a')[field.selectedIndex]?.click();
        return;
    }
    if (filters(field) && !field.matches(TYPED)) run(field.form);
});

document.addEventListener('submit', (event) => {
    if (!event.target.matches('[data-live-filter]')) return;
    event.preventDefault();
    run(event.target);
});

document.addEventListener('click', async (event) => {
    const link = event.target.closest('a[href]');
    if (!link?.closest('[data-live-links]')) return;
    if (event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)
        return;
    if (link.target || link.origin !== location.origin || link.pathname !== location.pathname) return;
    event.preventDefault();
    // Operator diganti selagi nomor diketik, jadi kursor tetap di kolom nomor.
    const typing = link.dataset.operatorLink && document.activeElement?.matches('[data-operator]');
    clearTimeout(timer);
    const pending = visit(new URL(link.href), { push: !typing });
    if (typing && running) running.operator = link.dataset.operatorLink;
    const area = await pending;
    const number = typing && area?.querySelector('[data-operator]');
    if (number) {
        number.focus({ preventScroll: true });
        number.setSelectionRange?.(number.value.length, number.value.length);
        return;
    }
    const heading = area?.querySelector('[data-live-focus]');
    if (!heading) return;
    heading.focus({ preventScroll: true });
    const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
    heading.closest('[data-live-top]')?.scrollIntoView({
        block: 'start',
        behavior: calm ? 'auto' : 'smooth',
    });
});

window.addEventListener('popstate', () => {
    if (address() !== shown && document.querySelector('[data-live-links]')) visit(new URL(location.href));
});
