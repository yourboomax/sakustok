@props(['title'])
@php
    $menu = [
        'index' => ['Ringkasan', 'panel'], 'monitor.index' => ['Monitoring', 'sandi'],
        'monitor.products' => ['Monitoring produk', 'panel'], 'monitor.alerts' => ['Anti-fraud', 'kunci'], 'monitor.logs' => ['Semua log', 'panduan'],
        'transactions.index' => ['Transaksi', 'panel'], 'approvals.index' => ['Persetujuan', 'kunci'],
        'deposits.index' => ['Deposit', 'saldo'], 'members.index' => ['Member', 'daftar'],
        'products.index' => ['Produk dan harga', 'panduan'], 'catalog.index' => ['Katalog pemasok', 'panel'],
        'reconciliation' => ['Rekonsiliasi', 'saldo'],
        'announcements.index' => ['Pengumuman', 'panduan'],
        'transfers.index' => ['Transfer & voucher', 'saldo'], 'tickets.index' => ['Tiket bantuan', 'panduan'],
        'inbox' => ['Company', 'panduan'], 'settings' => ['Pengaturan', 'kunci'], 'audit' => ['Log audit', 'panduan'],
    ];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $title }} · Admin SakuStok</title>
    <x-site-icons />
    @vite(['resources/css/app.css','resources/js/app.js'])
</head>
<body class="portal-panel min-h-screen font-sans antialiased" x-data="{ open: false }" @keydown.escape.window="open = false">
    <header class="sticky top-0 z-30 border-b border-indigo-100 bg-white">
        <div class="mx-auto flex h-16 max-w-screen-2xl items-center justify-between gap-3 px-4 sm:px-7">
            <a href="{{ route('admin.index') }}"><x-application-logo class="h-auto w-40 sm:w-48" /></a>
            <div class="flex items-center gap-3 text-sm font-semibold">
                <span class="hidden text-slate-600 sm:inline">{{ auth()->user()->name }}</span>
                <span class="rounded-full bg-indigo-50 px-3 py-1 text-xs text-indigo-800">Admin</span>
                <button type="button" @click="open = !open" :aria-expanded="open" aria-controls="admin-menu" class="min-h-11 px-1 lg:hidden">Menu</button>
            </div>
        </div>
    </header>
    <div class="mx-auto max-w-screen-2xl lg:grid lg:grid-cols-[245px_minmax(0,1fr)]">
        <button x-cloak x-show="open" class="fixed inset-0 z-10 bg-slate-950/50 lg:hidden" @click="open = false" aria-label="Tutup menu"></button>
        <aside id="admin-menu" class="fixed bottom-0 top-16 z-20 hidden w-64 overflow-y-auto border-r border-indigo-100 bg-white p-4 lg:sticky lg:block lg:h-[calc(100vh-4rem)] lg:w-full" :class="{'!block':open}">
            <p class="mb-3 mt-2 px-3 text-xs font-bold uppercase tracking-widest text-slate-500">Operasional</p>
            <nav class="space-y-1" aria-label="Menu admin">
                @foreach ($menu as $name => [$label, $icon])
                    <a href="{{ route('admin.'.$name) }}" @class(['flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold hover:bg-indigo-50', 'bg-indigo-100 text-indigo-900' => request()->routeIs('admin.'.($name === 'monitor.index' ? $name : str_replace('.index', '.*', $name)))])>
                        <img src="{{ asset('images/sakustok/services/tombol/ikon-'.$icon.'.svg') }}" alt="" width="19" height="19">{{ $label }}
                    </a>
                @endforeach
            </nav>
            <div class="mt-5 space-y-1 border-t pt-3 text-sm font-semibold text-slate-700">
                <a class="block rounded-xl p-3 hover:bg-indigo-50" href="{{ route('dashboard') }}">Panel member</a>
                <a class="block rounded-xl p-3 hover:bg-indigo-50" href="{{ route('home') }}">Website publik</a>
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="w-full rounded-xl p-3 text-left text-red-800 hover:bg-red-50">Keluar</button></form>
            </div>
        </aside>
        <main class="min-w-0 space-y-5 px-4 pb-28 pt-6 sm:px-7 lg:pb-12">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="break-words text-2xl font-bold tracking-tight sm:text-3xl">{{ $title }}</h1>
                <span class="rounded-lg bg-white px-3 py-2 text-xs font-bold uppercase tracking-wide text-indigo-800 ring-1 ring-indigo-100">{{ \App\Services\TradingMode::ordersEnabled() ? 'Akses transaksi terbuka' : 'Akses transaksi tertutup' }} · WIB</span>
            </div>
            @if (session('notice'))<p class="rounded-xl bg-emerald-50 p-4 text-emerald-900" role="status">{{ session('notice') }}</p>@endif
            @if ($errors->any())<div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert"><x-input-error :messages="$errors->all()" /></div>@endif
            {{ $slot }}
        </main>
    </div>
    <nav aria-label="Pintasan admin" class="fixed inset-x-0 bottom-0 z-10 grid grid-cols-5 border-t border-indigo-100 bg-white pb-[env(safe-area-inset-bottom)] text-xs font-semibold lg:hidden">
        @foreach (['index' => 'Beranda', 'transactions.index' => 'Transaksi', 'deposits.index' => 'Deposit', 'members.index' => 'Member', 'products.index' => 'Produk'] as $name => $label)
            <a href="{{ route('admin.'.$name) }}" @class(['py-5 text-center', 'rounded-t-xl bg-teal-200 text-slate-900' => request()->routeIs('admin.'.($name === 'monitor.index' ? $name : str_replace('.index', '.*', $name)))])>{{ $label }}</a>
        @endforeach
    </nav>
</body>
</html>
