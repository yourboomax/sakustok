// Angka biaya selalu berasal dari server. Jangan pernah menggunakan hasil permintaan
// sebelumnya setelah metode, nominal atau masa berlaku berubah.
export default function depositForm(endpoint, minimum, method, amount, channels = {}) {
    let pending, expiry, controller;
    let revision = 0;

    return {
        method, amount, summary: null, accepted: false, sent: false, loading: false, error: '',
        init() {
            this.$watch('amount', () => this.refresh());
            this.$watch('method', () => this.refresh());
            this.refresh();
        },
        destroy() {
            this.cancel();
        },
        get kind() {
            return channels[this.method]?.kind || (this.method?.startsWith('QRIS') ? 'qr' : 'va');
        },
        get lowest() {
            if (this.method === 'BINANCE') return Math.max(minimum, 500000);
            return Math.max(minimum, channels[this.method]?.min || 0);
        },
        get highest() {
            return channels[this.method]?.max || 10000000;
        },
        get paymentAction() {
            if (this.method === 'BINANCE') return 'Tampilkan Pay ID';
            if (this.kind === 'store') return 'Tampilkan kode bayar';
            if (this.kind === 'wallet') return 'Buat tagihan dompet digital';
            return this.kind === 'qr' ? 'Tampilkan QRIS' : 'Tampilkan nomor VA';
        },
        pasteAmount(event) {
            const raw = event.clipboardData?.getData('text/plain')?.trim();
            if (!raw || !/^(?:Rp\.?\s*)?(?:[1-9]\d{0,2}(?:\.\d{3})+|[1-9]\d*)(?:,00)?$/i.test(raw)) return;
            event.preventDefault();
            this.amount = raw.replace(/^Rp\.?\s*/i, '').replace(/,00$/, '').replaceAll('.', '');
        },
        get valid() {
            return !!this.method && /^[1-9]\d{0,7}$/.test(this.amount)
                && Number(this.amount) >= this.lowest && Number(this.amount) <= this.highest;
        },
        money(field) {
            if (field === 'total' && this.summary?.conversion) {
                return this.summary.conversion.usdt + ' USDT';
            }
            const value = this.summary?.[field];
            if (!Number.isSafeInteger(value)) return '—';
            const sign = !value ? '' : field === 'deduction' ? '−' : ['admin', 'channel', 'unique', 'cashier'].includes(field) ? '+' : '';
            return sign + 'Rp' + value.toLocaleString('id-ID');
        },
        cancel() {
            revision++;
            controller?.abort();
            clearTimeout(pending);
            clearTimeout(expiry);
            this.summary = null;
            this.accepted = false;
            this.loading = false;
            this.error = '';
        },
        refresh(delay = 480) {
            this.cancel();
            if (!this.valid || this.sent) return;

            const current = revision;
            this.loading = true;
            pending = setTimeout(async () => {
                const request = controller = new AbortController();
                const timeout = setTimeout(() => request.abort(), 9500);
                try {
                    const response = await fetch(endpoint, {
                        method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                        signal: request.signal, headers: {
                            'X-CSRF-TOKEN': this.$root.elements.namedItem('_token').value, 'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify({ method: this.method, amount: this.amount }),
                    });
                    const data = await response.json();
                    if (current !== revision) return;
                    if (!response.ok) {
                        this.error = response.status === 429 ? 'Terlalu banyak permintaan. Coba lagi dalam satu menit.'
                            : response.status === 419 ? 'Sesi berakhir. Muat ulang halaman ini.'
                            : data.errors?.amount?.[0] || data.errors?.method?.[0] || data.message || 'Biaya belum tersedia.';
                        return;
                    }
                    if (data.method !== this.method || data.nominal !== Number(this.amount) || !data.quote) {
                        throw new Error('Rincian berubah');
                    }
                    this.summary = data;
                    expiry = setTimeout(() => {
                        this.cancel();
                        this.error = 'Rincian kedaluwarsa. Periksa lagi untuk melanjutkan.';
                    }, data.valid_for * 1000);
                } catch {
                    if (current === revision) this.error = 'Rincian belum dapat dimuat. Periksa koneksi lalu coba lagi.';
                } finally {
                    clearTimeout(timeout);
                    if (current === revision) this.loading = false;
                }
            }, delay);
        },
        async submit(event) {
            if (this.sent || this.loading || this.error || (this.summary && (!this.accepted
                || this.summary.method !== this.method || this.summary.nominal !== Number(this.amount)))) {
                event.preventDefault();
                return;
            }
            this.sent = true;
            if (!this.summary || !document.querySelector('[data-deposit-popup]')?.showModal) return;
            event.preventDefault();
            const form = event.currentTarget;
            const body = new FormData(form);
            const paymentRequest = new AbortController();
            const limit = setTimeout(() => paymentRequest.abort(), 20000);
            clearTimeout(expiry);
            try {
                const response = await fetch(form.action, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                    headers: { 'Accept': 'application/json' }, body, signal: paymentRequest.signal,
                });
                const data = await response.json();
                if (response.ok && data.id && data.state) {
                    this.$dispatch('deposit-open', data);
                    return;
                }
                this.cancel();
                this.error = data.errors?.terms?.[0] || data.errors?.amount?.[0] || data.errors?.method?.[0]
                    || ([403, 409, 422, 503].includes(response.status) && data.message)
                    || 'Tagihan belum dapat ditampilkan. Periksa riwayat deposit sebelum mencoba lagi.';
                this.sent = false;
            } catch {
                this.cancel();
                this.error = 'Status tagihan belum diketahui. Periksa riwayat deposit dan jangan membayar ulang.';
                this.sent = false;
            } finally {
                clearTimeout(limit);
            }
        },
    };
}

// Baca status lokal saja. Callback dan rekonsiliasi terverifikasi merupakan satu-satunya
// jalur pengkreditan. Semua tagihan yang tampak berbagi satu permintaan dan satu timer.
export function depositTracker(endpoint, ids, popup = false, submitted = []) {
    let timer, inflight, stopped = false, failures = 0;
    const started = Date.now();

    return {
        checking: false, message: '', last: '', halted: false,
        init() {
            if (!ids.length) return;
            this.schedule();
        },
        schedule() {
            clearTimeout(timer);
            if (stopped || document.hidden || !ids.length) return;
            const delay = Date.now() - started < 600000 ? 5000 : 15000;
            timer = setTimeout(() => this.check(), failures ? Math.min(60000, 5000 * 2 ** failures) : delay);
        },
        pause() {
            clearTimeout(timer);
            inflight?.abort();
        },
        destroy() {
            stopped = true;
            this.pause();
        },
        async check() {
            if (stopped || document.hidden || !ids.length || this.checking) return;
            if (!popup && document.querySelector('[data-deposit-popup][open]')) return this.schedule();
            clearTimeout(timer);
            this.checking = true;
            const request = inflight = new AbortController();
            const timeout = setTimeout(() => request.abort(), 8000);
            try {
                const url = new URL(endpoint, window.location.href);
                ids.forEach(id => url.searchParams.append('ids[]', id));
                const response = await fetch(url, {
                    credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                    headers: { 'Accept': 'application/json' }, signal: request.signal,
                });
                if ([401, 403, 419].includes(response.status)) {
                    stopped = this.halted = true;
                    this.message = 'Sesi berakhir. Masuk kembali untuk melihat status terbaru.';
                    return;
                }
                if (!response.ok) throw new Error('Gagal membaca status');
                const { invoices, balance } = await response.json();
                if (stopped || document.hidden || (!popup && document.querySelector('[data-deposit-popup][open]'))) return;
                if (!Array.isArray(invoices) || !ids.every(id => invoices.some(bill => bill.id === id))) {
                    stopped = this.halted = true;
                    this.message = 'Tagihan tidak tersedia di sesi ini. Buka kembali riwayat deposit.';
                    return;
                }
                const final = invoices.find(bill => ids.includes(bill.id) && (
                    ['paid', 'expired', 'failed', 'review'].includes(bill.state)
                    || (bill.state === 'submitted' && !submitted.includes(bill.id))
                ));
                if (final) {
                    stopped = true;
                    if (popup) this.$dispatch('deposit-result', { ...final, balance });
                    else window.location.reload();
                    return;
                }
                failures = 0;
                this.message = '';
                this.last = new Date().toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour12: false }) + ' WIB';
            } catch {
                if (!stopped && !document.hidden) {
                    failures = Math.min(failures + 1, 4);
                    this.message = 'Koneksi terganggu. Status akan diperiksa lagi. Jangan membayar ulang.';
                }
            } finally {
                clearTimeout(timeout);
                inflight = null;
                this.checking = false;
                this.schedule();
            }
        },
    };
}

export function paymentCode() {
    return {
        ready: false, failed: false, copied: false,
        async draw(payload = null) {
            try {
                const canvas = this.$refs.canvas;
                const { default: qr } = await import('qrcode');
                await qr.toCanvas(canvas, payload || canvas.dataset.payload, {
                    width: 560, margin: 4, errorCorrectionLevel: 'M',
                });
                canvas.style.removeProperty('width');
                canvas.style.removeProperty('height');
                this.ready = true;
            } catch {
                this.failed = true;
            }
        },
        download() {
            if (!this.ready) return;
            const link = document.createElement('a');
            link.href = this.$refs.canvas.toDataURL('image/png');
            link.download = 'QRIS-SakuStok.png';
            link.click();
        },
        async copy() {
            const field = this.$refs.account;
            const input = field instanceof HTMLInputElement;
            const value = input ? field.value : field.textContent.trim();
            if (!value) return;
            this.failed = this.copied = false;
            try {
                await navigator.clipboard.writeText(value);
                this.copied = true;
                setTimeout(() => { this.copied = false; }, 1800);
            } catch {
                if (input) {
                    field.focus();
                    field.select();
                } else {
                    const range = document.createRange();
                    range.selectNodeContents(field);
                    const selection = window.getSelection();
                    selection?.removeAllRanges();
                    selection?.addRange(range);
                }
                this.failed = true;
            }
        },
    };
}

export function depositPopup() {
    let pending, clock, reload, proof;
    return {
        bill: null, loading: false, error: '', refreshOnClose: false, remaining: 0,
        sending: false, proofError: '',
        money(value) {
            return Number.isSafeInteger(value) ? 'Rp' + value.toLocaleString('id-ID') : '—';
        },
        get timerText() {
            const seconds = this.remaining;
            return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
                .map(n => String(n).padStart(2, '0')).join(':');
        },
        get title() {
            if (this.error) return 'Periksa riwayat deposit';
            if (!this.bill) return 'Memuat tagihan';
            return {
                paid: 'Deposit berhasil', expired: 'Tagihan kedaluwarsa', failed: 'Pembayaran gagal',
                review: 'Dalam tinjauan admin', submitted: 'Bukti sedang diperiksa',
            }[this.bill.state] || (this.bill.binance ? 'Bayar lewat Binance Pay' : !this.bill.payment ? 'Kode belum tersedia'
                : this.bill.kind === 'store' ? 'Bayar di ' + this.bill.method
                : this.bill.kind === 'wallet' ? 'Bayar dengan ' + this.bill.method
                : this.bill.kind === 'qr' ? 'Pindai QRIS untuk bayar' : 'Bayar ke Virtual Account');
        },
        async sendProof(event) {
            if (this.sending || !this.bill?.submit || this.bill.state !== 'unpaid' || !this.remaining) return;
            const id = this.bill.id;
            const request = proof = new AbortController();
            const timeout = setTimeout(() => request.abort(), 12000);
            this.sending = true;
            this.proofError = '';
            try {
                const response = await fetch(this.bill.submit, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                    headers: { Accept: 'application/json' }, signal: request.signal,
                    body: new FormData(event.currentTarget),
                });
                const data = await response.json();
                if (proof !== request || this.bill?.id !== id || this.bill?.state !== 'unpaid') return;
                if (response.ok && data.id === id && ['submitted','paid','failed','review'].includes(data.state)) {
                    this.finish(data);
                } else {
                    this.proofError = data.errors?.binance_reference?.[0]
                        || ([409, 422].includes(response.status) && data.message)
                        || 'Bukti belum dapat diperiksa. Buka riwayat sebelum mengirim ulang.';
                }
            } catch {
                if (proof === request) this.proofError = 'Koneksi terganggu. Cek status tagihan dan jangan membayar ulang.';
            } finally {
                clearTimeout(timeout);
                if (proof === request) this.sending = false;
            }
        },
        async resume(url) {
            if (this.$root.open || this.loading) return;
            if (!this.$root.showModal) return window.location.assign(url);
            this.error = '';
            this.loading = true;
            this.$root.showModal();
            const request = pending = new AbortController();
            const timeout = setTimeout(() => request.abort(), 10000);
            try {
                const response = await fetch(url, {
                    credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                    signal: request.signal, headers: { 'Accept': 'application/json' },
                });
                const data = await response.json();
                if (pending !== request) return;
                if (!response.ok || !data.id) throw new Error('Tagihan tidak tersedia');
                this.openBill(data, false);
            } catch {
                if (pending === request) this.error = 'Tagihan belum bisa dibuka. Cek status di riwayat sebelum membayar.';
            } finally {
                clearTimeout(timeout);
                if (pending === request) this.loading = false;
            }
        },
        openBill(data, fresh = true) {
            this.error = '';
            this.loading = false;
            this.proofError = '';
            this.sending = false;
            this.bill = data;
            this.refreshOnClose = fresh;
            this.remaining = data.remaining;
            if (!this.$root.open) this.$root.showModal();
            this.$root.scrollTop = 0;
            if (data.state !== 'unpaid') return this.finish(data);
            const started = Date.now();
            clearInterval(clock);
            clock = setInterval(() => {
                this.remaining = Math.max(0, data.remaining - Math.floor((Date.now() - started) / 1000));
                if (!this.remaining) clearInterval(clock);
            }, 1000);
        },
        finish(data) {
            if (!this.bill || this.bill.id !== data.id) return;
            clearInterval(clock);
            proof?.abort();
            proof = null;
            this.sending = false;
            this.bill = { ...this.bill, state: data.state, balance: data.balance, payment: null, binance: null, submit: null };
            this.refreshOnClose = true;
            this.$root.scrollTop = 0;
            if (data.state === 'paid') {
                this.$nextTick(() => this.$refs.done?.focus());
                reload = setTimeout(() => window.location.reload(), 2600);
            }
        },
        closeBill() {
            this.destroy();
            this.bill = null;
            this.loading = false;
            if (this.refreshOnClose) window.location.reload();
        },
        destroy() {
            pending?.abort();
            pending = null;
            proof?.abort();
            proof = null;
            clearInterval(clock);
            clearTimeout(reload);
        },
    };
}
