@props(['siteName' => null])
@php
    $home = request()->routeIs('home');
    $links = [
        [route('home'), 'Beranda', $home],
        [($home ? '' : route('home')).'#layanan', 'Produk', request()->routeIs('catalog.*') || request()->route('page') === 'produk'],
        [($home ? '' : route('home')).'#cara-kerja', 'Cara kerja', false],
        [route('docs'), 'API H2H', request()->routeIs('docs')],
        [$home ? '#faq' : route('company.page', 'faq'), 'FAQ', request()->route('page') === 'faq'],
        [$home ? '#kontak' : route('company.page', 'kontak'), 'Kontak', request()->route('page') === 'kontak'],
    ];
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
            @guest <a class="site-register-mobile" href="{{ route('register') }}">Daftar gratis</a> @endguest
        </div>
        <div class="site-auth">
            @auth
                <a class="sks-primary" href="{{ route('dashboard') }}">Panel member <x-sks-icon name="arrow" size="16" /></a>
            @else
                <a href="{{ route('login') }}" class="site-login">Masuk</a>
                <a href="{{ route('register') }}" class="sks-primary">Daftar gratis <x-sks-icon name="arrow" size="16" /></a>
            @endauth
        </div>
    </nav>
</header>
