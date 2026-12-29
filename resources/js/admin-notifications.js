// Satu permintaan untuk lonceng dan ringkasan. Halaman tersembunyi atau ditinggal berhenti memperpanjang sesi.
export default function adminNotifications(feed, read) {
    let timer;
    let controller;
    let lastActive = Date.now();
    const idle = 15 * 60 * 1000;
    const activity = () => {
        const resume = Date.now() - lastActive >= idle;
        lastActive = Date.now();
        if (resume) refresh();
    };
    let refresh;
    const restore = (event) => {
        if (event.persisted) refresh();
    };
    return {
        open: false,
        bell: false,
        busy: false,
        ready: false,
        error: false,
        expired: false,
        unread: 0,
        latest: 0,
        seen: 0,
        items: [],
        todo: {},
        init() {
            refresh = () => this.load();
            document.addEventListener('visibilitychange', refresh);
            window.addEventListener('online', refresh);
            window.addEventListener('pageshow', restore);
            window.addEventListener('pointerdown', activity);
            window.addEventListener('keydown', activity);
            timer = setInterval(refresh, 5000);
            refresh();
        },
        destroy() {
            clearInterval(timer);
            controller?.abort();
            document.removeEventListener('visibilitychange', refresh);
            window.removeEventListener('online', refresh);
            window.removeEventListener('pageshow', restore);
            window.removeEventListener('pointerdown', activity);
            window.removeEventListener('keydown', activity);
        },
        get badge() {
            return this.unread > 99 ? '99+' : this.unread;
        },
        toggleBell() {
            this.open = false;
            this.bell = !this.bell;
            if (this.bell) this.load();
        },
        async load(mark = false) {
            if (this.busy || this.expired || document.hidden || Date.now() - lastActive >= idle) return;
            this.busy = true;
            controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const headers = { Accept: 'application/json' };
                if (mark) {
                    headers['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]').content;
                    headers['Content-Type'] = 'application/json';
                }
                const response = await fetch(mark ? read : feed, {
                    method: mark ? 'POST' : 'GET',
                    headers,
                    credentials: 'same-origin',
                    redirect: 'error',
                    cache: 'no-store',
                    signal: controller.signal,
                    body: mark ? JSON.stringify({ through: this.latest }) : undefined,
                });
                if ([401, 403, 404, 419].includes(response.status)) {
                    this.expired = true;
                    this.items = [];
                    this.unread = 0;
                    clearInterval(timer);
                    return;
                }
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (![data.seen, data.latest, data.unread].every(Number.isSafeInteger)) throw new Error();
                const items = data.items.filter(
                    (item) => typeof item.url === 'string' && new URL(item.url, location.origin).origin === location.origin
                );
                if (this.latest !== data.latest || !this.ready) this.items = items;
                this.latest = data.latest;
                this.seen = data.seen;
                this.unread = data.unread;
                this.todo = data.todo ?? {};
                this.ready = true;
                this.error = false;
            } catch {
                this.error = true;
            } finally {
                clearTimeout(timeout);
                this.busy = false;
            }
        },
    };
}
