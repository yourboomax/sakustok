@props(['siteName' => null, 'plain' => false])
@php
    $page = request()->route('page');
    $links = [
        [route('company.page', 'produk'), 'Produk', request()->routeIs('catalog.*', 'products.type') || $page === 'produk'],
        [route('company.page', 'keunggulan'), 'Keunggulan', $page === 'keunggulan'],
        [route('prices.public'), 'Daftar harga', request()->routeIs('prices.public')],
        [route('docs'), 'Dokumentasi API', request()->routeIs('docs', 'docs.topic')],
        [route('company.page', 'faq'), 'Bantuan', $page === 'faq'],
        [route('company.page', 'kontak'), 'Kontak', $page === 'kontak'],
    ];
    // Halaman galat tidak membaca sesi, karena sesi bisa jadi penyebab galatnya.
    $member = ! $plain && auth()->check();
@endphp
<header class="site-head" x-data="{ expanded: false }" @keydown.escape.window="if (expanded) { expanded = false; $refs.toggle.focus() }"
        @click.outside="expanded = false" @focusin.window="if (!$el.contains($event.target)) expanded = false">
    <nav class="site-width" aria-label="Navigasi utama">
        <a href="{{ route('home') }}" aria-label="Beranda SakuStok" class="site-logo">
            <img width="560" height="100" src="{{ asset('images/sakustok/sakustok-h2h.svg') }}" alt="{{ $siteName ?? 'SakuStok H2H' }}">
        </a>
        <button type="button" class="site-hamburger" aria-label="Menu navigasi" aria-controls="site-links" x-ref="toggle"
                @click="expanded = !expanded" :aria-expanded="expanded">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M4 6h16M4 12h16M4 18h16" :d="expanded ? 'M5 5L19 19M19 5L5 19' : 'M4 6h16M4 12h16M4 18h16'" />
            </svg>
        </button>
        <div id="site-links" class="site-links" :class="{ 'is-open': expanded }" @click="expanded = false">
            @foreach ($links as [$url, $label, $active])
                <a href="{{ $url }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            @unless ($member)
                <a class="site-register-mobile" href="{{ route('register') }}">Daftar gratis</a>
            @endunless
        </div>
        <div class="site-auth">
            @if ($member)
                <a class="sks-primary" href="{{ route('dashboard') }}">Dashboard <x-sks-icon name="arrow" size="16" /></a>
            @else
                <a href="{{ route('login') }}" class="site-login">Masuk</a>
                <a href="{{ route('register') }}" class="sks-primary">Daftar gratis</a>
            @endif
        </div>
    </nav>
</header>
