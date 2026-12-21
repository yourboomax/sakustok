<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="robots" content="noindex,nofollow">
        <title>{{ $attributes->get('title', 'Panel member') }} · SakuStok H2H</title>
        <x-site-icons />
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="portal-panel min-h-screen font-sans antialiased" x-data="{ menu: false }" @keydown.escape.window="menu = false">
        @include('layouts.navigation')
        <div class="mx-auto grid max-w-screen-2xl lg:grid-cols-[240px_minmax(0,1fr)]">
            <x-member-sidebar />
            <main class="min-w-0 pb-24 lg:pb-10">
                @cannot('active-account')
                    <aside role="status" class="mx-4 mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950 sm:mx-6">
                        <strong>Akun dibekukan. Panel dalam mode baca-saja.</strong>
                        <p>Transaksi baru, pembayaran deposit dan akses API dinonaktifkan. Anda tetap bisa melihat riwayat, mengubah kata sandi, mengelola verifikasi dua langkah dan mencabut kunci API.</p>
                        <a class="font-semibold underline" href="{{ route('company.page', 'kontak') }}">Hubungi dukungan untuk meninjau pembekuan dan memulihkan akses.</a>
                        Jangan berikan kata sandi, kode verifikasi atau kunci API.
                    </aside>
                @endcannot
                {{ $slot }}
            </main>
        </div>
        @php($bottom = ['dashboard' => ['Beranda', 'dashboard'], 'orders.create' => ['Beli', 'orders.create'], 'deposits.create' => ['Deposit', 'deposits.*'], 'orders.history' => ['Riwayat', 'orders.history'], 'profile.edit' => ['Akun', 'profile.*']])
        @cannot('active-account')
            @php($bottom = ['dashboard' => ['Beranda', 'dashboard'], 'mutations.index' => ['Mutasi', 'mutations.index'], 'deposits.history' => ['Deposit', 'deposits.history'], 'orders.history' => ['Riwayat', 'orders.*'], 'profile.edit' => ['Akun', 'profile.*']])
        @endcannot
        <nav aria-label="Navigasi panel seluler" class="fixed inset-x-0 bottom-0 z-20 grid grid-cols-5 border-t border-slate-200 bg-white pb-[env(safe-area-inset-bottom)] text-xs font-semibold text-slate-700 shadow-lg lg:hidden">
            @foreach ($bottom as $route => [$label, $pattern])
                <a href="{{ route($route) }}" @class(['py-4 text-center hover:text-indigo-800', 'rounded-t-xl bg-gradient-to-b from-[#83e4d5] to-[#31c1ae] text-[#0a1938] shadow-[inset_0_-3px_0_#097c76]' => request()->routeIs($pattern)]) @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    </body>
</html>
