@php
    use App\Support\Seo;

    $jsonLd = [Seo::breadcrumb($trail)];
    if (isset($brands)) {
        $jsonLd[] = Seo::itemList($brands->all());
    }
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-seo-head :title="Seo::pageTitle($seo['title'])" :description="$seo['description']" :canonical="$canonical" :json-ld="$jsonLd" />
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-home font-sans antialiased">
    <header class="portal-hero">
        <nav class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-5 py-5 sm:px-8" aria-label="Navigasi utama">
            <a href="{{ route('home') }}"><img width="182" height="32" src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" alt="SakuStok H2H"></a>
            <div class="flex flex-wrap gap-x-5 text-sm font-semibold">
                @foreach ([route('home') => 'Beranda', route('catalog.index') => 'Katalog', route('company.page', 'produk') => 'Layanan', route('company.page', 'faq') => 'FAQ', route('company.page', 'kontak') => 'Kontak', route('docs') => 'API H2H'] as $url => $label)
                    <a href="{{ $url }}" class="py-3 hover:underline">{{ $label }}</a>
                @endforeach
            </div>
        </nav>
        <div class="mx-auto max-w-6xl px-5 py-9 sm:px-8 sm:py-12">
            <nav aria-label="Breadcrumb" class="text-sm text-teal-100">
                @foreach ($trail as $step)
                    @if (! $loop->last)
                        <a href="{{ $step['url'] }}" class="hover:underline">{{ $step['name'] }}</a> <span aria-hidden="true">/</span>
                    @else
                        <span aria-current="page">{{ $step['name'] }}</span>
                    @endif
                @endforeach
            </nav>
            <h1 class="mt-2 text-4xl font-bold tracking-tight">{{ $heading }}</h1>
        </div>
    </header>
    <main class="mx-auto min-h-[40vh] max-w-6xl space-y-8 px-5 py-12 sm:px-8">
        @isset($categories)
            <section class="space-y-4">
                <h2 class="text-xl font-bold">Kategori</h2>
                @forelse ($categories as $slug => $category)
                    <a class="block rounded-2xl border border-indigo-100 bg-white p-5 hover:border-indigo-500 sm:p-6" href="{{ route('catalog.category', $slug) }}">
                        <strong class="text-lg">{{ $category['name'] }}</strong>
                        <span class="mt-1 block text-sm text-slate-600">{{ number_format($category['total'], 0, ',', '.') }} produk siap jual</span>
                    </a>
                @empty
                    <p class="text-slate-600">Belum ada produk yang tersedia. Silakan cek kembali nanti atau hubungi <a class="font-bold text-indigo-700 underline" href="{{ route('company.page', 'kontak') }}">admin</a>.</p>
                @endforelse
            </section>
        @endisset

        @isset($brands)
            <section class="space-y-4">
                <h2 class="text-xl font-bold">Layanan {{ $category['name'] }}</h2>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                    @foreach ($brands as $entry)
                        <a class="flex min-h-16 flex-col justify-center rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm hover:border-indigo-500 hover:text-indigo-700" href="{{ $entry['url'] }}">
                            <strong class="break-words">{{ $entry['name'] }}</strong>
                            <span class="text-xs text-slate-600">{{ $entry['total'] }} produk</span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endisset

        @isset($brand)
            <section class="space-y-4">
                <h2 class="text-xl font-bold">Ringkasan {{ $brand['name'] }}</h2>
                <p class="text-slate-700">{{ $brand['name'] }} termasuk kategori {{ $brand['category'] }} dengan {{ number_format($brand['total'], 0, ',', '.') }} produk siap jual di katalog SakuStok H2H.</p>
                <ul class="grid gap-4 sm:grid-cols-2">
                    @foreach ($products as $product)
                        <li class="min-w-0 break-words rounded-xl border border-indigo-100 bg-white p-4">
                            <h3 class="font-semibold">{{ $product->name }}</h3>
                            <x-product-info :product="$product" />
                        </li>
                    @endforeach
                </ul>
                {{ $products->links() }}
                <p class="text-slate-700">Harga dan pembelian hanya tersedia setelah masuk ke panel member. Belum punya akun? <a class="font-bold text-indigo-700 underline" href="{{ route('register') }}">Daftar gratis</a> atau <a class="font-bold text-indigo-700 underline" href="{{ route('login') }}">masuk</a>.</p>
            </section>
        @endisset

        <section class="rounded-2xl border border-indigo-100 bg-white p-5 sm:p-7">
            <h2 class="text-xl font-bold">Langkah berikutnya</h2>
            <ul class="mt-3 space-y-2 text-sm text-slate-700">
                <li>Integrasi API H2H: <a class="font-bold text-indigo-700 underline" href="{{ route('docs') }}">baca dokumentasi</a>.</li>
                <li>Daftar lengkap layanan: <a class="font-bold text-indigo-700 underline" href="{{ route('company.page', 'produk') }}">halaman layanan</a>.</li>
                <li>Pertanyaan: <a class="font-bold text-indigo-700 underline" href="{{ route('company.page', 'kontak') }}">hubungi admin</a>.</li>
            </ul>
        </section>
    </main>
    <x-company-footer />
</body>
</html>
