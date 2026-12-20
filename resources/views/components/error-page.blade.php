@props(['code' => '500', 'title' => 'Terjadi kesalahan', 'message' => 'Permintaan Anda belum dapat diproses.'])
@php
    $seo = ['title' => $title, 'description' => $message];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <x-seo-head :title="\App\Support\Seo::pageTitle($title)" :description="$message" />
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-home font-sans antialiased">
    <header class="portal-hero">
        <nav class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-5 py-5 sm:px-8" aria-label="Navigasi utama">
            <a href="{{ route('home') }}"><img width="182" height="32" src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" alt="SakuStok H2H"></a>
            <div class="flex flex-wrap gap-x-5 text-sm font-semibold">
                @foreach ([route('home') => 'Beranda', route('catalog.index') => 'Katalog', route('company.page', 'kontak') => 'Kontak', route('docs') => 'API H2H'] as $url => $label)
                    <a href="{{ $url }}" class="py-3 hover:underline">{{ $label }}</a>
                @endforeach
            </div>
        </nav>
        <div class="mx-auto max-w-6xl px-5 py-9 sm:px-8 sm:py-12">
            <p class="text-sm font-semibold uppercase tracking-widest text-teal-100">Galat {{ $code }}</p>
            <h1 class="mt-2 text-4xl font-bold tracking-tight">{{ $title }}</h1>
        </div>
    </header>
    <main class="mx-auto min-h-[40vh] max-w-3xl px-5 py-12 sm:px-8">
        <section class="rounded-2xl border border-indigo-100 bg-white p-6 sm:p-8">
            <p class="text-slate-700">{{ $message }}</p>
            <div class="mt-5 flex flex-wrap gap-3">
                <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('home') }}" class="inline-flex min-h-11 items-center rounded-xl bg-indigo-700 px-4 text-sm font-semibold text-white hover:bg-indigo-800">Kembali</a>
                <a href="{{ route('home') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-200 hover:bg-indigo-50">Beranda</a>
                <a href="{{ route('company.page', 'kontak') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-200 hover:bg-indigo-50">Hubungi admin</a>
            </div>
            @if ($code === '429')
                <p class="mt-4 text-sm text-slate-600">Tunggu sebentar sebelum mencoba lagi.</p>
            @elseif ($code === '419')
                <p class="mt-4 text-sm text-slate-600">Sesi halaman kedaluwarsa. Muat ulang halaman lalu kirim ulang formulir.</p>
            @elseif ($code === '503')
                <p class="mt-4 text-sm text-slate-600">Layanan sedang dalam pemeliharaan. Coba lagi nanti.</p>
            @endif
        </section>
    </main>
    <footer class="mx-auto max-w-6xl px-5 pb-10 text-sm text-slate-600 sm:px-8">
        <p>SakuStok H2H · <a class="font-semibold text-indigo-700 underline" href="{{ route('home') }}">Beranda</a> · <a class="font-semibold text-indigo-700 underline" href="{{ route('docs') }}">API H2H</a></p>
        <p class="mt-1">Butuh bantuan? Kirim pesan lewat <a class="font-semibold text-indigo-700 underline" href="{{ route('company.page', 'kontak') }}">halaman kontak</a>.</p>
    </footer>
</body>
</html>
