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

// Polling ringan halaman riwayat: berhenti sendiri saat tidak ada pesanan pending lagi.
Alpine.data('orderStatus', () => ({
    timer: null,
    async poll() {
        const rows = [...this.$el.querySelectorAll('[data-order]')];
        if (!rows.length) return;
        try {
            const response = await fetch(`${window.location.origin}/riwayat/status?ids=${rows.map((row) => row.dataset.order).join(',')}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) return;
            const { orders } = await response.json();
            let pending = false;
            for (const order of orders) {
                const row = rows.find((item) => item.dataset.order === String(order.id));
                if (!row) continue;
                const cell = row.querySelector('[data-status]');
                if (order.status === 'pending') {
                    pending = true;
                    continue;
                }
                if (cell) cell.textContent = order.label;
                delete row.dataset.order;
                const serial = row.querySelector('[data-serial]');
                serial.textContent = order.sn ? `SN: ${order.sn}` : '';
                serial.hidden = !order.sn;
                const repeat = row.querySelector('[data-repeat]');
                if (order.status === 'success') repeat.hidden = false;
                else repeat.remove();
            }
            if (!pending) return;
        } catch {
            // Jaringan sesaat: coba lagi pada jadwal berikutnya.
        }
        this.timer = setTimeout(() => this.poll(), 15000);
    },
}));

window.Alpine = Alpine;

Alpine.start();
