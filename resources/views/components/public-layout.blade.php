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
<body class="portal-home font-sans antialiased">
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
