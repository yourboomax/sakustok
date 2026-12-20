@props([
    'title',
    'description' => null,
    'canonical' => null,
    'type' => 'website',
    'image' => null,
    'imageAlt' => 'SakuStok H2H',
    'jsonLd' => [],
])

@php
    // URL absolut selalu dari config app.url agar canonical dan OG tidak bergantung pada host permintaan.
    $canonical = $canonical ?? \App\Support\Seo::url(request()->getPathInfo());
    // Satu-satunya aset gambar raster brand yang ada: ikon 180x180 untuk apple-touch-icon.
    $image = $image ?? \App\Support\Seo::url('images/sakustok/apple-touch-icon.png');
@endphp

<title>{{ $title }}</title>
@if ($description)
    <meta name="description" content="{{ $description }}">
@endif
<link rel="canonical" href="{{ $canonical }}">
<meta property="og:site_name" content="SakuStok H2H">
<meta property="og:locale" content="id_ID">
<meta property="og:type" content="{{ $type }}">
<meta property="og:title" content="{{ $title }}">
@if ($description)
    <meta property="og:description" content="{{ $description }}">
@endif
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:image" content="{{ $image }}">
<meta property="og:image:alt" content="{{ $imageAlt }}">
<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="{{ $title }}">
@if ($description)
    <meta name="twitter:description" content="{{ $description }}">
@endif
<meta name="twitter:image" content="{{ $image }}">
<meta name="twitter:image:alt" content="{{ $imageAlt }}">
@foreach ($jsonLd as $schema)
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endforeach
