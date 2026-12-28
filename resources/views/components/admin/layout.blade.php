@props(['title'])
@php
    $menu = [
        'Operasional' => [
            'index' => ['Ringkasan', 'home'], 'monitor.index' => ['Monitoring', 'pulse'],
            'transactions.index' => ['Transaksi', 'order'], 'approvals.index' => ['Persetujuan', 'check'],
        ],
        'Produk' => [
            'products.index' => ['Produk dan harga', 'prices'], 'monitor.products' => ['Monitoring produk', 'chart'],
            'catalog.index' => ['Katalog pemasok', 'layers'],
        ],
        'Keuangan' => [
            'deposits.index' => ['Deposit', 'wallet'], 'transfers.index' => ['Transfer & voucher', 'transfer'],
            'reconciliation' => ['Rekonsiliasi', 'bank'],
        ],
        'Member & bantuan' => [
            'members.index' => ['Member', 'people'], 'tickets.index' => ['Tiket bantuan', 'ticket'],
            'announcements.index' => ['Pengumuman', 'bell'], 'inbox' => ['Company', 'chat'],
        ],
        'Sistem' => [
            'monitor.alerts' => ['Anti-fraud', 'shield'], 'monitor.logs' => ['Semua log', 'pages'],
            'team.index' => ['Pengguna admin', 'people'],
            'audit' => ['Log audit', 'history'], 'settings' => ['Pengaturan', 'settings'],
        ],
    ];
    $current = static fn ($name) => request()->routeIs('admin.'.($name === 'monitor.index' ? $name : str_replace('.index', '.*', $name)));
    $shortcuts = ['index' => ['Beranda', 'home'], 'transactions.index' => ['Transaksi', 'order'], 'deposits.index' => ['Deposit', 'wallet'], 'members.index' => ['Member', 'people'], 'products.index' => ['Produk', 'layers']];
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
    <div class="mx-auto max-w-screen-2xl lg:grid lg:grid-cols-[245px_minmax(0,1fr)]">
        <button x-cloak x-show="open" class="fixed inset-0 z-10 bg-slate-950/50 lg:hidden" @click="open = false" aria-label="Tutup menu"></button>
        <aside id="admin-menu" class="sks-sidebar fixed bottom-0 top-16 z-20 hidden w-64 overflow-y-auto border-r border-indigo-100 bg-white p-4 lg:sticky lg:block lg:h-[calc(100vh-4rem)] lg:w-full" :class="{'!block':open}">
            <nav class="sks-nav" aria-label="Menu admin">
                @foreach ($menu as $section => $items)
                    <h2 class="nav-section">{{ $section }}</h2>
                    @foreach ($items as $name => [$label, $icon])
                        <a href="{{ route('admin.'.$name) }}" @if ($current($name)) aria-current="page" @endif>
                            <x-sks-icon :name="$icon" size="19" />{{ $label }}
                        </a>
                    @endforeach
                @endforeach
                <hr>
                <a href="{{ route('dashboard') }}"><x-sks-icon name="user" size="19" />Dashboard member</a>
                <a href="{{ route('home') }}"><x-sks-icon name="globe" size="19" />Website publik</a>
                <form method="POST" action="{{ route('logout') }}">@csrf<button><x-sks-icon name="logout" size="19" />Keluar</button></form>
            </nav>
        </aside>
        <main class="min-w-0 space-y-5 px-4 pb-28 pt-6 sm:px-7 lg:pb-12" data-live>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="break-words text-2xl font-bold tracking-tight sm:text-3xl">{{ $title }}</h1>
                <span class="access-chip"><x-sks-icon name="clock" size="15" />{{ \App\Services\TradingMode::ordersEnabled() ? 'Akses transaksi terbuka' : 'Akses transaksi tertutup' }} · WIB</span>
            </div>
            @if (session('notice'))<p class="rounded-xl bg-emerald-50 p-4 text-emerald-900" role="status">{{ session('notice') }}</p>@endif
            @if ($errors->any())<div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert"><x-input-error :messages="$errors->all()" /></div>@endif
            {{ $slot }}
        </main>
    </div>
    <nav aria-label="Pintasan admin" class="fixed inset-x-0 bottom-0 z-10 grid grid-cols-5 border-t border-indigo-100 bg-white pb-[env(safe-area-inset-bottom)] text-xs font-semibold lg:hidden">
        @foreach ($shortcuts as $name => [$label, $icon])
            <a href="{{ route('admin.'.$name) }}" class="sks-mobile-link" @if ($current($name)) aria-current="page" @endif><x-sks-icon :name="$icon" size="21" />{{ $label }}</a>
        @endforeach
    </nav>
</body>
</html>
