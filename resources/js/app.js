import './bootstrap';

import Alpine from 'alpinejs';

Alpine.data('copyField', () => ({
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
}));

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
        const last = Math.max(...Array.from(rows, row => Number(row.dataset.remaining)));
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
            .map(value => String(value).padStart(2, '0')).join(':');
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
            url.searchParams.set('ids', rows.map(row => row.dataset.order).join(','));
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
                    const row = rows.find(item => item.dataset.order === String(order.id));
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
    },
}));

window.Alpine = Alpine;

Alpine.start();
