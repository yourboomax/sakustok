@props([
    'title',
    'description',
    'canonical' => null,
    'jsonLd' => [],
    'heading' => null,
    'lead' => null,
    'trail' => [],
    'siteName' => null,
    'company' => null,
    'plain' => false,
])
{{-- Kerangka semua halaman publik. Halaman galat memakai plain supaya tetap tampil saat basis data atau sesi bermasalah. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0f1833">
    @if ($plain)
        <meta name="robots" content="noindex,nofollow">
    @endif
    <x-seo-head :$title :$description :$canonical :$jsonLd />
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
@php
    // Fragmen pada tautan lama tidak pernah sampai ke server. Tujuan pengganti dibatasi pada rute yang dikenal.
    $legacy = match (true) {
        request()->routeIs('home') => [
            'layanan' => route('company.page', 'produk'), 'produk' => route('company.page', 'produk'),
            'keunggulan' => route('company.page', 'keunggulan'), 'harga' => route('prices.public'),
            'cara-kerja' => route('company.page', 'cara-kerja'), 'integrasi' => route('docs'),
            'faq' => route('company.page', 'faq'), 'kontak' => route('company.page', 'kontak'), 'testimoni' => route('company.page', 'testimoni'),
        ],
        request()->route('page') === 'produk' => collect(\App\Support\CategoryLabel::TYPES)->map(fn ($label, $type) => route('products.type', $type)),
        request()->routeIs('docs') => collect(\App\Support\Seo::DOC_TOPICS)->map(fn ($label, $key) => route('docs.topic', $key)),
        default => [],
    };
@endphp
<body class="portal-home font-sans antialiased" @if ($legacy) data-legacy-links="{{ json_encode($legacy, JSON_UNESCAPED_SLASHES) }}" @endif>
    {{ $notice ?? '' }}
    <x-site-header :$siteName :$plain />
    @if ($heading)
        <div class="page-head">
            <div class="site-width">
                @if ($trail)
                    <nav aria-label="Breadcrumb">
                        @foreach ($trail as $step)
                            @if (! $loop->last)
                                <a href="{{ $step['url'] }}">{{ $step['name'] }}</a><span aria-hidden="true">/</span>
                            @else
                                <span aria-current="page">{{ $step['name'] }}</span>
                            @endif
                        @endforeach
                    </nav>
                @endif
                <div class="page-title">
                    {{ $mark ?? '' }}
                    <div class="min-w-0">
                        <h1>{{ $heading }}</h1>
                        @if ($lead)
                            <p>{{ $lead }}</p>
                        @endif
                    </div>
                    {{ $actions ?? '' }}
                </div>
            </div>
        </div>
    @endif
    {{ $slot }}
    <x-site-footer :$company :$plain />
</body>
</html>
