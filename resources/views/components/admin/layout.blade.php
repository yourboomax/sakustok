@props(['title', 'description' => null])
@php
    // Semua tujuan selalu terlihat. Kunci ketiga adalah pola rute aktif, keempat adalah hitungan dari umpan notifikasi.
    $menu = [
        'Operasional' => [
            'index' => ['Ringkasan', 'home', ['index']],
            'transactions.index' => ['Transaksi', 'order', ['transactions.*']],
            'approvals.index' => ['Persetujuan', 'check', ['approvals.*'], 'approvals'],
        ],
        'Produk' => [
            'products.index' => ['Daftar produk', 'layers', ['products.index', 'products.show', 'products.create', 'products.bulk', 'products.bulk.*']],
            'pricing.index' => ['Atur margin', 'prices', ['pricing.*', 'simulation']],
            'categories.index' => ['Kategori', 'menu', ['categories.*']],
            'products.sellers' => ['Seller', 'transfer', ['products.sellers', 'products.mapping', 'sellers']],
            'products.archived' => ['Arsip produk', 'history', ['products.archived', 'products.archive.form']],
            'catalog.index' => ['Katalog pemasok', 'pages', ['catalog.*']],
        ],
        'Keuangan' => [
            'deposits.index' => ['Deposit', 'wallet', ['deposits.*', 'binance.*'], 'deposits'],
            'transfers.index' => ['Transfer & voucher', 'ticket', ['transfers.*']],
            'reconciliation' => ['Rekonsiliasi', 'bank', ['reconciliation']],
        ],
        'Member & bantuan' => [
            'members.index' => ['Member', 'people', ['members.*']],
            'tickets.index' => ['Tiket bantuan', 'chat', ['tickets.*'], 'tickets'],
            'announcements.index' => ['Pengumuman', 'bell', ['announcements.*']],
            'inbox' => ['Company', 'globe', ['inbox']],
        ],
        'Pemantauan' => [
            'monitor.index' => ['Pusat monitoring', 'pulse', ['monitor.index']],
            'monitor.products' => ['Monitoring produk', 'chart', ['monitor.products']],
            'monitor.logs' => ['Semua log', 'search', ['monitor.logs']],
            'audit' => ['Log audit', 'clock', ['audit']],
            'monitor.alerts' => ['Anti-fraud', 'shield', ['monitor.alerts', 'monitor.alerts.*'], 'fraud'],
        ],
        'Sistem' => [
            'team.index' => ['Pengguna admin', 'user', ['team.*']],
            'settings' => ['Pengaturan', 'settings', ['settings', 'retention']],
        ],
    ];
    $active = static fn (array $patterns) => request()->routeIs(array_map(static fn ($pattern) => 'admin.'.$pattern, $patterns));
    $shortcuts = ['index' => ['Beranda', 'home'], 'transactions.index' => ['Transaksi', 'order'], 'products.index' => ['Produk', 'layers'], 'pricing.index' => ['Margin', 'prices'], 'deposits.index' => ['Deposit', 'wallet']];
    $patterns = array_map(static fn ($item) => $item[2], array_merge(...array_values($menu)));
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $title }} · Admin SakuStok</title>
    <x-site-icons />
    @vite(['resources/css/app.css','resources/js/app.js'])
</head>
<body class="portal-panel admin-panel min-h-screen font-sans antialiased" x-data="adminNotifications(@js(route('admin.notifications.index', absolute: false)), @js(route('admin.notifications.read', absolute: false)))"
      @keydown.escape.window="open = false; bell = false">
    <header class="sticky top-0 z-30 border-b border-indigo-100 bg-white/95 backdrop-blur">
        <div class="mx-auto flex h-16 max-w-screen-2xl items-center justify-between gap-3 px-4 sm:px-7">
            <a href="{{ route('admin.index') }}"><x-application-logo class="h-auto w-32 sm:w-48" /></a>
            <div class="flex min-w-0 items-center gap-2 text-sm font-semibold sm:gap-3">
                <span class="hidden max-w-48 truncate text-slate-600 sm:inline">{{ auth()->user()->name }}</span>
                <span class="hidden sm:inline-flex"><span class="admin-chip"><x-sks-icon name="shield" size="15" /> Admin</span></span>
                <div class="sm:relative" @click.outside="bell = false">
                    <button type="button" class="admin-bell" @click="toggleBell()" :aria-expanded="bell" aria-controls="admin-feed" aria-label="Notifikasi admin">
                        <x-sks-icon name="bell" size="22" />
                        <span x-cloak x-show="unread" x-text="badge"></span>
                    </button>
                    <section id="admin-feed" role="dialog" aria-label="Notifikasi admin" x-show="bell" x-cloak x-trap="bell" class="admin-feed-popover">
                        <x-admin.notifications />
                    </section>
                </div>
                <button type="button" @click="bell = false; open = !open" :aria-expanded="open" aria-controls="admin-menu" class="inline-flex min-h-11 items-center gap-2 px-1 lg:hidden"><x-sks-icon name="menu" />Menu</button>
            </div>
        </div>
    </header>
    <div class="mx-auto max-w-screen-2xl lg:grid lg:grid-cols-[222px_minmax(0,1fr)]">
        <button x-cloak x-show="open" class="fixed inset-0 z-10 bg-slate-950/50 lg:hidden" @click="open = false" aria-label="Tutup menu"></button>
        <aside id="admin-menu" class="sks-sidebar fixed bottom-0 top-16 z-20 hidden w-72 max-w-[86vw] overflow-y-auto border-r border-indigo-100 bg-white p-4 lg:sticky lg:block lg:h-[calc(100vh-4rem)] lg:w-full" :class="{'!block':open}">
            <div x-data="menuFinder" x-id="['menu-results']" class="menu-finder" @keydown.escape="if (query) { $event.stopPropagation(); clear() }">
                <div class="menu-search" x-cloak>
                    <x-sks-icon name="search" size="17" />
                    <input x-ref="filter" type="search" aria-label="Cari menu" placeholder="Cari menu" x-model="query" :aria-controls="$id('menu-results')"
                           maxlength="60" autocomplete="off" spellcheck="false" @keydown.enter.prevent="follow" @keydown.down.prevent="first">
                    <button type="button" aria-label="Hapus pencarian menu" x-show="query" @click="clear"><x-sks-icon name="close" size="17" /></button>
                </div>
                <nav x-cloak :hidden="!query.trim()" :id="$id('menu-results')" aria-label="Hasil pencarian menu" class="menu-results" x-ref="results"
                     @keydown.down.prevent="step(1)" @keydown.up.prevent="step(-1)">
                    <p x-text="matches.length ? matches.length + ' menu ditemukan' : 'Menu tidak ditemukan. Coba kata lain.'" role="status"></p>
                    <template x-for="entry in matches" :key="entry.href">
                        <a :href="entry.href"><small x-text="entry.parent"></small><span x-text="entry.label"></span></a>
                    </template>
                </nav>
                <nav class="sks-nav" aria-label="Menu admin" x-ref="navigation" :hidden="Boolean(query.trim())">
                    @foreach ($menu as $section => $items)
                        <h2 class="nav-section">{{ $section }}</h2>
                        @foreach ($items as $name => $item)
                            <a href="{{ route('admin.'.$name) }}" data-group="{{ $section }}" @if ($active($item[2])) aria-current="page" @endif>
                                <x-sks-icon :name="$item[1]" size="19" /><span data-label>{{ $item[0] }}</span>
                                @isset($item[3])
                                    <span x-cloak x-show="todo.{{ $item[3] }} > 0" class="admin-count"><span x-text="todo.{{ $item[3] }} > 99 ? '99+' : todo.{{ $item[3] }}"></span><span class="sr-only"> perlu tindakan</span></span>
                                @endisset
                            </a>
                        @endforeach
                    @endforeach
                    <hr>
                    <a href="{{ route('dashboard') }}" data-group="Akun"><x-sks-icon name="home" size="19" /><span data-label>Dashboard member</span></a>
                    <a href="{{ route('home') }}" data-group="Akun"><x-sks-icon name="globe" size="19" /><span data-label>Website publik</span></a>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button><x-sks-icon name="logout" size="19" />Keluar</button></form>
                </nav>
                <template x-ref="more">
                    <a href="{{ route('admin.products.create') }}" data-group="Produk">Tambah produk</a>
                    <a href="{{ route('admin.products.bulk') }}" data-group="Produk">Aksi massal produk</a>
                    <a href="{{ route('admin.simulation') }}" data-group="Produk">Kalkulator harga</a>
                    <a href="{{ route('admin.sellers') }}" data-group="Produk">Bandingkan pemasok</a>
                    <a href="{{ route('admin.catalog.review') }}" data-group="Produk">Kurasi kategori</a>
                    <a href="{{ route('admin.members.create') }}" data-group="Member & bantuan">Tambah member</a>
                    <a href="{{ route('admin.deposits.activation') }}" data-group="Keuangan">Aktivasi deposit</a>
                    <a href="{{ route('admin.binance.index') }}" data-group="Keuangan">Binance Pay</a>
                    <a href="{{ route('admin.settings') }}#tarif-deposit" data-group="Sistem">Tarif deposit</a>
                    <a href="{{ route('admin.settings') }}#metode-deposit" data-group="Sistem">Metode deposit</a>
                    <a href="{{ route('admin.retention') }}" data-group="Sistem">Retensi log</a>
                </template>
            </div>
        </aside>
        <main class="min-w-0 space-y-5 px-4 pb-28 pt-6 sm:px-7 lg:pb-12" data-live>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="break-words text-2xl font-bold tracking-tight sm:text-3xl">{{ $title }}</h1>
                    @if ($description)<p class="mt-1 max-w-2xl break-words text-sm leading-6 text-slate-600">{{ $description }}</p>@endif
                </div>
                @isset($actions)
                    <div class="flex flex-wrap gap-2">{{ $actions }}</div>
                @else
                    <span class="access-chip"><x-sks-icon name="clock" size="15" />{{ \App\Services\TradingMode::ordersEnabled() ? 'Akses transaksi terbuka' : 'Akses transaksi tertutup' }} · WIB</span>
                @endisset
            </div>
            @if (session('notice'))<p class="rounded-xl bg-emerald-50 p-4 text-emerald-900" role="status">{{ session('notice') }}</p>@endif
            @if ($errors->any())<div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert"><x-input-error :messages="$errors->all()" /></div>@endif
            {{ $slot }}
        </main>
    </div>
    <nav aria-label="Pintasan admin" class="fixed inset-x-0 bottom-0 z-10 grid grid-cols-5 border-t border-indigo-100 bg-white pb-[env(safe-area-inset-bottom)] text-xs font-semibold lg:hidden">
        @foreach ($shortcuts as $name => [$label, $icon])
            <a href="{{ route('admin.'.$name) }}" class="sks-mobile-link" @if ($active($patterns[$name])) aria-current="page" @endif><x-sks-icon :name="$icon" size="21" />{{ $label }}</a>
        @endforeach
    </nav>
</body>
</html>
