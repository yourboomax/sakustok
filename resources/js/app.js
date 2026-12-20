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

window.Alpine = Alpine;

Alpine.start();
