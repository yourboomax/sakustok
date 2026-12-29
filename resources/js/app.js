import './bootstrap';
import './live';
import orderForm from './order';
import adminNotifications from './admin-notifications';
import depositForm, { depositTracker, depositPopup, paymentCode } from './deposit';

import Alpine from 'alpinejs';
import focus from '@alpinejs/focus';

document.addEventListener('change', (event) => {
    if (!event.target.matches('[data-select-all]')) return;
    event.target.form.querySelectorAll('[data-product]').forEach((item) => {
        item.checked = event.target.checked;
    });
});

Alpine.plugin(focus);
Alpine.data('adminNotifications', adminNotifications);
Alpine.data('orderForm', orderForm);
Alpine.data('depositForm', depositForm);
Alpine.data('depositTracker', depositTracker);
Alpine.data('depositPopup', depositPopup);
Alpine.data('paymentCode', paymentCode);

// Hanya contoh Rp100.000 di admin. Perhitungan tagihan aktual sepenuhnya di server.
Alpine.data('depositTariff', (admin, percent, unique) => ({
    admin,
    percent,
    unique,
    get example() {
        const match = /^(\d{1,2})(?:[,.](\d{1,2}))?$/.exec(this.percent);
        if (!match || !/^\d{1,5}$/.test(this.admin) || Number(this.admin) > 10000) return null;
        const bps = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
        if (bps > 1000) return null;
        const money = (value) => 'Rp' + value.toLocaleString('id-ID');
        const deduction = 10 * bps;
        return {
            total: money(100000 + Number(this.admin) + (this.unique ? 458 : 0)),
            deduction: money(deduction),
            credit: money(100000 - deduction),
        };
    },
}));

Alpine.data('memberNotifications', (endpoint, dashboard) => {
    let timer;
    let lastActive = Date.now();
    let refresh;
    const active = () => {
        const paused = Date.now() - lastActive >= 15 * 60 * 1000;
        lastActive = Date.now();
        if (paused) refresh();
    };
    let known;
    return {
        visible: false,
        busy: false,
        error: false,
        unread: false,
        items: [],
        init() {
            if (!dashboard) return;
            refresh = () => {
                if (!document.hidden && Date.now() - lastActive < 15 * 60 * 1000) this.fetchItems();
            };
            document.addEventListener('visibilitychange', refresh);
            window.addEventListener('online', refresh);
            window.addEventListener('pointerdown', active);
            window.addEventListener('keydown', active);
            timer = setInterval(refresh, 5000);
            refresh();
        },
        destroy() {
            if (!dashboard) return;
            clearInterval(timer);
            document.removeEventListener('visibilitychange', refresh);
            window.removeEventListener('online', refresh);
            window.removeEventListener('pointerdown', active);
            window.removeEventListener('keydown', active);
        },
        toggle() {
            this.visible = !this.visible;
            if (!this.visible) return;
            this.unread = false;
            this.fetchItems();
        },
        async fetchItems() {
            if (this.busy) return;
            this.busy = true;
            this.error = false;
            const request = new AbortController();
            const timeout = setTimeout(() => request.abort(), 7000);
            try {
                const response = await fetch(endpoint, {
                    headers: { Accept: 'application/json' },
                    signal: request.signal,
                    credentials: 'same-origin',
                    cache: 'no-store',
                    redirect: 'error',
                });
                if ([401, 403, 404, 419].includes(response.status)) {
                    clearInterval(timer);
                    this.items = [];
                    this.unread = false;
                }
                if (!response.ok) throw new Error('Notifikasi belum tersedia');
                const { items } = await response.json();
                const current = items.filter((item) => new URL(item.url, location.origin).origin === location.origin);
                const keys = new Set(current.map((item) => JSON.stringify([item.url, item.title, item.stamp])));
                if (!this.visible && known && [...keys].some((key) => !known.has(key))) this.unread = true;
                known = keys;
                this.items = current;
            } catch {
                this.error = true;
            } finally {
                clearTimeout(timeout);
                this.busy = false;
            }
        },
    };
});

// Indeks hanya tautan yang sudah diizinkan oleh Blade untuk sesi ini.
Alpine.data('menuFinder', () => ({
    query: '',
    entries: [],
    init() {
        this.$nextTick(() => {
            const seen = new Set();
            const add = (link, group) => {
                const href = link.href;
                if (seen.has(href)) return;
                seen.add(href);
                const label = (link.querySelector('[data-label]') ?? link).textContent.trim();
                const parent =
                    link.dataset.group ||
                    group || link.closest('details')?.querySelector('summary span')?.textContent?.trim() || '';
                const words = [label, parent, link.dataset.match || ''].join(' ').toLowerCase();
                const aliases = [
                    ['sosial media', 'sosmed social media'],
                    ['2fa live', 'otp totp autentikator authenticator'],
                    ['deposit baru', 'isi saldo topup qris'],
                    ['baru deposit', 'isi saldo topup qris'],
                    ['cek region', 'check mlbb mobile legends nickname'],
                    ['kalkulator', 'margin untung laba'],
                    ['cara pakai printer', 'panduan cetak struk thermal termal bluetooth'],
                    ['cara jadi reseller', 'panduan mulai tutorial jualan'],
                    ['tiket bantuan', 'kendala keluhan support'],
                    ['downline', 'kode undangan jaringan'],
                    ['atur margin', 'harga laba untung persen basic spesial tarif'],
                    ['semua log', 'riwayat catatan aktivitas monitor'],
                    ['log audit', 'riwayat perubahan admin'],
                    ['seller', 'pemasok supplier modal prioritas'],
                ]
                    .filter(([key]) => words.includes(key))
                    .map(([, value]) => value);
                this.entries.push({ href, label, parent, search: [words, ...aliases].join(' ') });
            };
            this.$refs.navigation.querySelectorAll('a[href]').forEach((link) => add(link, ''));
            this.$refs.more.content.querySelectorAll('a[href]').forEach((link) => add(link, 'Akun'));
        });
    },
    get matches() {
        const words = this.query.trim().toLowerCase().split(/\s+/);
        if (!words[0]) return [];
        // Dahulukan nama menu sebelum kata yang hanya cocok di judul grup.
        const byLabel = (entry) => words.every((word) => entry.label.toLowerCase().includes(word));
        return this.entries
            .filter((entry) => words.every((word) => entry.search.includes(word)))
            .sort((a, b) => Number(byLabel(b)) - Number(byLabel(a)));
    },
    follow() {
        if (this.matches.length === 1) this.$refs.results.querySelector('a')?.click();
        else this.first();
    },
    first() {
        this.$refs.results.querySelector('a')?.focus();
    },
    step(direction) {
        const links = Array.from(this.$refs.results.querySelectorAll('a'));
        const next = links.indexOf(document.activeElement) + direction;
        if (next < 0) this.$refs.filter.focus();
        else links[next]?.focus();
    },
    clear() {
        this.query = '';
        this.$refs.filter.focus();
    },
}));

// Format pratinjau sebagai teks agar nilai rupiah yang dikirim tetap berupa digit.
Alpine.data('resellerAmount', (nominal = '') => ({
    nominal,
    get preview() {
        return /^[1-9][0-9]{0,11}$/.test(this.nominal) ? 'Rp' + this.nominal.replace(/\B(?=(\d{3})+(?!\d))/g, '.') : '';
    },
}));

const copyToClipboard = () => ({
    status: 'idle',
    timer: null,
    async copy() {
        const value = this.$refs.value?.textContent?.trim() ?? '';
        if (!value) {
            this.setStatus('failed');
            return;
        }
        try {
            if (navigator.clipboard?.writeText && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
                this.setStatus('copied');
                return;
            }
            const helper = document.createElement('textarea');
            helper.value = value;
            helper.setAttribute('readonly', '');
            helper.className = 'sr-only';
            document.body.appendChild(helper);
            helper.select();
            const ok = document.execCommand('copy');
            document.body.removeChild(helper);
            this.setStatus(ok ? 'copied' : 'failed');
        } catch {
            this.setStatus('failed');
        }
    },
    setStatus(next) {
        this.status = next;
        if (this.timer) {
            window.clearTimeout(this.timer);
        }
        this.timer = window.setTimeout(() => {
            this.status = 'idle';
        }, 2500);
    },
});
Alpine.data('copyField', copyToClipboard);
Alpine.data('copyExample', copyToClipboard);

Alpine.data('submitState', () => ({
    submitting: false,
    begin() {
        this.submitting = true;
    },
}));

Alpine.data('depositCountdown', () => ({
    elapsed: 0,
    timer: null,
    init() {
        const rows = this.$el.querySelectorAll('[data-remaining]');
        if (!rows.length) return;
        const last = Math.max(...Array.from(rows, (row) => Number(row.dataset.remaining)));
        // Gunakan sisa waktu dari server. Tab yang sempat tertidur langsung mengejar waktu.
        const start = Date.now();
        this.timer = setInterval(() => {
            this.elapsed = Math.floor((Date.now() - start) / 1000);
            if (this.elapsed >= last) this.destroy();
        }, 1000);
    },
    destroy() {
        clearInterval(this.timer);
    },
    format(seconds) {
        const left = Math.max(0, seconds - this.elapsed);
        return [Math.floor(left / 3600), Math.floor(left / 60) % 60, left % 60]
            .map((value) => String(value).padStart(2, '0'))
            .join(':');
    },
}));

Alpine.data('orderStatus', () => ({
    timer: null,
    busy: false,
    init() {
        this.onVisibility = () => {
            clearTimeout(this.timer);
            if (!document.hidden) this.poll();
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        this.poll();
    },
    destroy() {
        clearTimeout(this.timer);
        document.removeEventListener('visibilitychange', this.onVisibility);
    },
    async poll() {
        if (document.hidden || this.busy) return;
        const root = this.$el;
        const rows = [...root.querySelectorAll('[data-order]')];
        if (!rows.length) return;
        this.busy = true;
        const notice = root.querySelector('[data-polling]');
        try {
            const url = new URL(root.dataset.url);
            url.searchParams.set('ids', rows.map((row) => row.dataset.order).join(','));
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: AbortSignal.timeout(12000),
            });
            if ([401, 403, 404].includes(response.status)) {
                if (notice) notice.hidden = true;
                this.destroy();
                return;
            }
            if (response.ok) {
                const { orders } = await response.json();
                for (const order of orders) {
                    const row = rows.find((item) => item.dataset.order === String(order.id));
                    if (row) this.updateRow(row, order);
                }
                if (notice) notice.hidden = !root.querySelector('[data-order]');
            }
        } catch {
            // Coba lagi setelah gangguan jaringan.
        } finally {
            this.busy = false;
        }
        if (!document.hidden && root.isConnected && root.querySelector('[data-order]')) {
            this.timer = setTimeout(() => this.poll(), 15000);
        }
    },
    updateRow(row, order) {
        if (order.quantity != null) {
            const amounts = {
                delivered: order.delivered_quantity?.toLocaleString('id-ID') ?? 'Belum dilaporkan',
                refund: 'Rp' + order.refunded_amount.toLocaleString('id-ID'),
                net: 'Rp' + (order.price - order.refunded_amount).toLocaleString('id-ID'),
            };
            for (const [name, value] of Object.entries(amounts)) {
                const field = row.querySelector(`[data-${name}]`);
                if (field) field.textContent = value;
            }
        }
        const message = row.querySelector('[data-message]');
        if (message) {
            message.textContent = order.message ?? '';
            message.hidden = !order.message;
            row.querySelector('[data-review]').hidden = !order.needs_review;
            row.querySelector('[data-sn]').textContent = order.sn ?? 'Belum tersedia';
            row.querySelector('[data-finalized]').textContent = order.finalized_at ?? 'Belum final';
        }
        if (order.status === 'pending') return;
        delete row.dataset.order;
        row.querySelector('[data-status]').textContent = order.label;
        const serial = row.querySelector('[data-serial]');
        if (serial) {
            serial.textContent = order.sn ? `SN: ${order.sn}` : '';
            serial.hidden = !order.sn;
        }
        const repeat = row.querySelector('[data-repeat]');
        if (repeat) repeat.hidden = order.status !== 'success';
        const reload = row.querySelector('[data-reload]');
        if (reload) reload.hidden = false;
    },
}));

Alpine.data('apiEnvironments', (initial) => ({
    mode: initial,
    switchTo(value, focus = false) {
        if (value === this.mode || !['sandbox', 'production'].includes(value)) return;
        const previous = document.getElementById('api-' + this.mode);
        previous.querySelectorAll('input[type="password"]').forEach((input) => {
            input.value = '';
        });
        const selector = previous.querySelector('select[aria-describedby^="mode-help-"]');
        if (selector) selector.value = this.mode;
        this.mode = value;
        if (focus)
            this.$nextTick(() => {
                const title = document.getElementById('api-heading-' + value);
                title.focus({ preventScroll: true });
                title.scrollIntoView({ block: 'start' });
            });
    },
}));

// Gunakan nama asli untuk logo dan URL. Singkatan hanya dipakai untuk pencarian.
function matchesService(label, market, code, keyword, category = '') {
    const alias =
        { 'mobile legends': 'mlbb ml', 'free fire': 'ff', 'magic chess go go': 'mcgg' }[label.toLowerCase()] || '';
    const words = [label, alias, market, category].join(' ').toLowerCase();
    return keyword
        .toLowerCase()
        .trim()
        .split(/\s+/)
        .every((term) => {
            if (code && term.length === 2 && ['id', 'sg', 'my', 'ph', 'th', 'br', 'ru', 'tr'].includes(term))
                return term === code;
            if (term === 'ml' || term === 'mlbb') return alias === 'mlbb ml';
            return words.includes(term) || term === code;
        });
}
Alpine.magic('matchesService', () => matchesService);

Alpine.data('catalogSearch', (brands, icons) => ({
    icons,
    flag: (code) => '#market-' + code,
    category: '',
    keyword: '',
    limit: 12,
    select(category) {
        this.category = category;
        this.keyword = '';
        this.limit = 12;
    },
    get matches() {
        const keyword = this.keyword.toLowerCase().trim();
        const seen = new Set();
        return brands.filter((item) => {
            if (this.category && this.category !== item.type) return false;
            if (keyword) return matchesService(item.label, item.market, item.region, keyword, item.category);
            const key = item.label + ':' + (item.region || '');
            if (!this.category && seen.has(key)) return false;
            seen.add(key);
            return true;
        });
    },
}));

if (document.body.dataset.legacyLinks) {
    const links = JSON.parse(document.body.dataset.legacyLinks);
    const openLegacyLink = () => {
        const key = location.hash.slice(1);
        if (!Object.hasOwn(links, key)) return;
        const target = new URL(links[key], location.origin);
        if (target.origin === location.origin) {
            target.search = location.search;
            location.replace(target.href);
        }
    };
    openLegacyLink();
    window.addEventListener('hashchange', openLegacyLink);
}

window.Alpine = Alpine;

Alpine.start();
