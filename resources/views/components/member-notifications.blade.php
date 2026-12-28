<div class="sks-alerts" x-data="memberNotifications(@js(route('member.notifications')), @js(request()->routeIs('dashboard')))" x-cloak
     @keydown.escape="if (visible) { visible = false; $refs.bell.focus() }" @click.outside="visible = false"
     @focusin.window="if (!$el.contains($event.target)) visible = false">
    <button type="button" x-ref="bell" class="sks-alerts-trigger relative" aria-label="Notifikasi" @click="toggle"
            aria-controls="sks-notifications" :aria-expanded="visible">
        <x-sks-icon name="bell" />
        <span x-show="unread" class="absolute right-1 top-1 h-3 w-3 rounded-full border-2 border-white bg-rose-600" aria-hidden="true"></span>
        <span x-show="unread" class="sr-only" role="status">Ada notifikasi baru</span>
    </button>
    <section x-show="visible" id="sks-notifications" class="sks-alerts-pop" aria-labelledby="sks-notification-title">
        <div class="flex items-center justify-between gap-3 border-b px-4 py-2">
            <h2 class="font-bold" id="sks-notification-title">Notifikasi</h2>
            <button type="button" @click="visible = false; $refs.bell.focus()" class="sks-alerts-trigger" aria-label="Tutup notifikasi">
                <x-sks-icon name="plus" class="rotate-45" />
            </button>
        </div>
        <div class="sks-alerts-list" :aria-busy="busy">
            <p class="p-4 text-slate-600" role="status" x-show="error || !items.length"
               x-text="busy ? 'Memuat notifikasi…' : error ? 'Notifikasi belum bisa dimuat. Coba lagi nanti.' : 'Belum ada notifikasi.'"></p>
            <template x-for="item in items" :key="item.url">
                <a :href="item.url">
                    <span class="sks-alert-icon" aria-hidden="true">
                        @foreach (['wallet', 'chat', 'bell', 'order'] as $icon)
                            <span x-show="item.icon === '{{ $icon }}'"><x-sks-icon :name="$icon" size="17" /></span>
                        @endforeach
                    </span>
                    <div class="min-w-0">
                        <strong x-text="item.title"></strong>
                        <span class="block text-xs font-medium text-slate-600" x-text="item.label + ' · ' + item.time"></span>
                    </div>
                </a>
            </template>
        </div>
        <a class="flex min-h-12 items-center justify-center border-t px-4 text-sm font-bold text-indigo-700 hover:bg-indigo-50"
           href="{{ route('member.information') }}">Pusat Informasi</a>
    </section>
</div>
