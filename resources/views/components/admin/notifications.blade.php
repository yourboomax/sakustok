@props(['panel' => false])
<div class="admin-activity" @if ($panel) data-activity-panel @endif>
    <div class="flex flex-wrap items-center justify-between gap-1 px-4 py-3">
        <h2 class="flex items-center gap-2 text-base font-bold">
            @if ($panel)<x-sks-icon name="pulse" size="20" />Aktivitas terbaru @else Notifikasi @endif
        </h2>
        @unless ($panel)
            <button type="button" aria-label="Tutup notifikasi" @click="bell = false" class="order-last grid h-10 w-10 place-items-center rounded-xl hover:bg-indigo-50">
                <x-sks-icon name="close" size="18" />
            </button>
        @endunless
        <template x-if="unread > 0">
            <button type="button" @click="load(true)" :disabled="busy"
                class="min-h-10 rounded-lg px-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-60">{{ $panel ? 'Tandai semua dibaca' : 'Tandai dibaca' }}</button>
        </template>
    </div>
    <p class="sr-only" role="status" x-text="ready && !expired ? badge + ' notifikasi belum dibaca' : ''"></p>
    <p x-cloak x-show="expired" class="p-4 text-sm text-amber-900">Sesi berakhir. Masuk lagi untuk melihat notifikasi.</p>
    <p x-cloak x-show="error && !expired" class="p-4 text-sm text-amber-900">Pembaruan terputus. Mencoba lagi secara otomatis.</p>
    <p x-show="!ready && !error && !expired" class="px-4 pb-4 text-sm text-slate-600">Memuat aktivitas…</p>
    <p x-cloak x-show="ready && !items.length && !error && !expired" class="px-4 pb-4 text-sm text-slate-600">Belum ada notifikasi. Aktivitas baru akan tampil otomatis.</p>
    <ul x-cloak x-show="items.length" class="admin-feed-list">
        <template x-for="item in {{ $panel ? 'items.slice(0, 4)' : 'items' }}" :key="item.id">
            <li>
                <a :href="item.url" :class="{ 'is-unread': item.id > seen }">
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold" x-text="item.title"></span>
                        <span class="mt-1 block text-xs text-slate-600" x-text="item.reference + ' · ' + item.time"></span>
                    </span>
                    <span class="text-sm font-bold tabular-nums" x-show="item.value" x-text="item.value"></span>
                    <span x-show="item.id > seen" class="sr-only">Belum dibaca</span>
                </a>
            </li>
        </template>
    </ul>
    <div class="flex flex-wrap items-center justify-between gap-1 border-t border-slate-100 px-4 py-2">
        <span class="text-xs text-slate-600">Diperbarui setiap 5 detik</span>
        @if ($panel)
            <button type="button" class="min-h-10 text-sm font-semibold text-indigo-700 hover:underline" @click.stop="toggleBell()">Buka notifikasi</button>
        @else
            <a class="inline-flex min-h-10 items-center text-sm font-semibold text-indigo-700 hover:underline" href="{{ route('admin.team.index') }}#email" @click="bell = false">Atur email</a>
        @endif
    </div>
</div>
