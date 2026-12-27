<header class="sticky top-0 z-30 border-b border-indigo-100 bg-white/95 backdrop-blur">
    <div class="mx-auto flex h-16 max-w-screen-2xl items-center justify-between gap-3 px-4 sm:px-6">
        <div class="flex min-w-0 items-center gap-2">
            <button type="button" @click="menu = true" x-ref="menuTrigger" :aria-expanded="menu" aria-controls="menu-member" aria-label="Buka menu" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-indigo-800 hover:bg-indigo-50 lg:hidden">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <a href="{{ route('dashboard') }}" aria-label="Beranda panel" class="min-w-0"><x-application-logo class="block h-auto w-[134px] sm:w-[176px]" /></a>
        </div>
        <div class="flex shrink-0 items-center gap-1.5 text-sm font-semibold sm:gap-3">
            @if (auth()->user()->role !== 'admin' && auth()->user()->hasVerifiedEmail())
                <a class="sks-head-api" href="{{ route('credentials.index') }}" aria-label="Pengaturan API"><x-sks-icon name="key" size="17" /><span class="hidden md:inline">Pengaturan</span> API</a>
            @endif
            @can('active-account')
                <a href="{{ route('deposits.create') }}" class="hidden min-h-11 items-center gap-2 whitespace-nowrap rounded-xl bg-indigo-50 px-3 text-indigo-900 hover:bg-indigo-100 sm:inline-flex">
                    <img src="{{ asset('images/sakustok/services/tombol/ikon-saldo.svg') }}" alt="" width="18" height="18">Isi saldo
                </a>
            @endcan
            @if (auth()->user()->role === 'member' && auth()->user()->hasVerifiedEmail())
                <x-member-notifications />
            @endif
            <div x-data="{ profile: false }" class="relative" @click.outside="profile = false"
                 @keydown.escape="if (profile) { profile = false; $refs.avatar.focus() }"
                 @focusin.window="if (!$el.contains($event.target)) profile = false">
                <button type="button" class="flex min-h-11 items-center gap-2 rounded-full px-1 hover:bg-slate-50"
                        :aria-expanded="profile" aria-controls="account-menu" aria-label="Menu profil" x-ref="avatar" @click="profile = !profile">
                    <span class="sks-avatar" aria-hidden="true">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>
                    <span class="hidden min-w-0 text-left min-[900px]:block">
                        <span class="block max-w-36 truncate text-xs font-bold">{{ auth()->user()->name }}</span>
                        <span class="text-[11px] text-slate-600">{{ auth()->user()->role === 'admin' ? 'Admin' : (auth()->user()->isSpecial() ? 'Spesial' : 'Basic') }}</span>
                    </span>
                    <x-sks-icon name="down" size="15" class="hidden sm:block" />
                </button>
                <div id="account-menu" class="sks-profile-menu" x-cloak x-show="profile">
                    <div class="border-b border-slate-100 px-3 pb-3 pt-2">
                        <p class="break-words font-bold">{{ auth()->user()->name }}</p>
                        <p class="mt-1 break-all text-xs font-medium text-slate-600">{{ auth()->user()->email }}</p>
                    </div>
                    <a href="{{ route('profile.edit') }}"><x-sks-icon name="user" size="18" />Edit Profile</a>
                    @if (auth()->user()->role !== 'admin' && auth()->user()->hasVerifiedEmail())
                        <a href="{{ route('credentials.index') }}"><x-sks-icon name="key" size="18" />Pengaturan API</a>
                    @endif
                    <a href="{{ route('member.sessions') }}"><x-sks-icon name="devices" size="18" />Akses Login</a>
                    @if (auth()->user()->hasVerifiedEmail())
                        <a href="{{ route('mutations.index') }}"><x-sks-icon name="transfer" size="18" />Mutasi</a>
                        <a href="{{ route('member.activity') }}"><x-sks-icon name="history" size="18" />Aktivitas Login</a>
                    @endif
                    <form method="POST" action="{{ route('logout') }}" class="border-t border-slate-100">
                        @csrf
                        <button type="submit"><x-sks-icon name="logout" size="18" />Keluar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</header>
<div x-cloak x-show="menu" x-trap.inert.noscroll="menu" @resize.window.debounce.100ms="if (window.innerWidth >= 1024) menu = false" class="fixed inset-0 z-40 lg:hidden" role="dialog" aria-modal="true" aria-label="Menu reseller">
    <button type="button" tabindex="-1" class="absolute inset-0 h-full w-full bg-slate-950/50" @click="menu = false" aria-label="Tutup menu"></button>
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
