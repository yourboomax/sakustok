<header class="sticky top-0 z-30 border-b border-indigo-100 bg-white/95 backdrop-blur">
    <div class="mx-auto flex h-16 max-w-screen-2xl items-center justify-between gap-3 px-4 sm:px-6">
        <div class="flex items-center gap-2">
            <button type="button" @click="menu = true" :aria-expanded="menu" aria-controls="menu-member" aria-label="Buka menu" class="inline-flex h-11 w-11 items-center justify-center rounded-xl text-indigo-800 hover:bg-indigo-50 lg:hidden">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <a href="{{ route('dashboard') }}" aria-label="Beranda panel"><x-application-logo class="block h-8 w-auto sm:h-9" /></a>
        </div>
        <div class="flex items-center gap-2 text-sm font-semibold">
            @can('active-account')
                <a href="{{ route('deposits.create') }}" class="hidden min-h-11 items-center gap-2 rounded-xl bg-indigo-50 px-3 text-indigo-900 hover:bg-indigo-100 sm:inline-flex">
                    <img src="{{ asset('images/sakustok/services/tombol/ikon-saldo.svg') }}" alt="" width="18" height="18">Isi saldo
                </a>
            @endcan
            <a href="{{ route('profile.edit') }}" class="inline-flex min-h-11 max-w-44 items-center gap-2 rounded-xl px-3 text-slate-700 hover:bg-indigo-50">
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-indigo-700 text-xs font-bold uppercase text-white" aria-hidden="true">{{ mb_substr(Auth::user()->name, 0, 1) }}</span>
                <span class="hidden truncate md:inline">{{ Auth::user()->name }}</span>
            </a>
        </div>
    </div>
</header>
<div x-cloak x-show="menu" class="fixed inset-0 z-40 lg:hidden" role="dialog" aria-modal="true" aria-label="Menu reseller">
    <button type="button" class="absolute inset-0 h-full w-full bg-slate-950/50" @click="menu = false" aria-label="Tutup menu"></button>
    <div id="menu-member" class="absolute inset-y-0 left-0 w-72 max-w-[85vw] overflow-y-auto bg-white p-4 shadow-xl">
        <div class="mb-3 flex items-center justify-between">
            <x-application-logo class="h-8 w-auto" />
            <button type="button" @click="menu = false" class="inline-flex h-11 w-11 items-center justify-center rounded-xl hover:bg-indigo-50" aria-label="Tutup menu">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <x-member-menu />
    </div>
</div>
