@php
    use App\Services\MemberServices;
    use App\Support\GameRegion;
    use App\Support\Seo;

    $jsonLd = [Seo::breadcrumb($trail)];
    if (isset($brands)) {
        $jsonLd[] = Seo::itemList($brands->all());
    }
@endphp
<x-public-layout :title="Seo::pageTitle($seo['title'])" :description="$seo['description']" :$canonical :$jsonLd :$trail :$heading :$lead>
    @isset($brand)
        <x-slot:mark><x-brand-logo :brand="$brand['key']" :type="$brand['type']" size="76" /></x-slot:mark>
    @endisset
    <main class="site-width page-body">
        @isset($categories)
            @if ($categories)
                <section class="type-section">
                    <h2>Kategori</h2>
                    <div class="category-grid">
                        @foreach ($categories as $slug => $category)
                            @php($icon = MemberServices::icon($category['type'], $slug))
                            <a class="category-card" data-kind="{{ $icon }}" href="{{ route('catalog.category', $slug) }}">
                                <span class="kind-icon"><x-category-icon :type="$icon" :size="38" /></span>
                                <span class="min-w-0 flex-1 break-words">
                                    <strong>{{ $category['name'] }}</strong>
                                    <small>{{ number_format($category['total'], 0, ',', '.') }} produk</small>
                                </span>
                                <x-sks-icon name="arrow" size="18" />
                            </a>
                        @endforeach
                    </div>
                </section>
            @else
                <p>Katalog sedang diperbarui. Lihat <a href="{{ route('status') }}">status layanan</a> atau <a href="{{ route('company.page', 'kontak') }}">hubungi kami</a>.</p>
            @endif
        @endisset

        @isset($brands)
            <section class="type-section">
                <h2>{{ number_format($brands->count(), 0, ',', '.') }} layanan tersedia</h2>
                <div class="public-brand-grid">
                    @foreach ($brands as $entry)
                        <a class="brand-card" href="{{ $entry['url'] }}">
                            <x-brand-card-content :brand="$entry['brand']" :type="$category['type']" :region="$entry['region']" :total="$entry['total']" />
                        </a>
                    @endforeach
                </div>
            </section>
        @endisset

        @isset($brand)
            <section class="type-section" data-live data-live-top>
                <div class="shop-heading">
                    <h2 tabindex="-1" data-live-focus>{{ $services ? 'Layanan per 1.000' : 'Pilihan nominal' }} @if ($region) · {{ GameRegion::label($region, $brand['key']) }} @endif</h2>
                    <a class="site-text-link" href="{{ route('prices.public', array_filter(['kategori' => $brand['filter'], 'brand' => $brand['key'], 'region' => $region, 'jenis_paket' => $kind, 'tipe' => $service, 'q' => $search], fn ($value) => filled($value))) }}">Daftar harga <x-sks-icon name="arrow" size="16" /></a>
                </div>
                @if (count($regions) > 1)
                    <nav class="region-options" aria-label="Wilayah akun" data-live-links>
                        @foreach ($regions as $code => $total)
                            <a class="region-chip" href="{{ $brand['url'].'?'.http_build_query(array_filter(['region' => $code, 'jenis_paket' => $kind, 'q' => $search], fn ($value) => filled($value))) }}" rel="nofollow" @if ($region === $code) aria-current="page" @endif>
                                <x-region-flag :$code /><span>{{ GameRegion::label($code, $brand['key']) }} ({{ $total }})</span>
                            </a>
                        @endforeach
                    </nav>
                @endif
                <form class="variant-tools brand-tools" method="GET" data-live-filter>
                    @if ($region)<input type="hidden" name="region" value="{{ $region }}">@endif
                    @if ($kinds)<x-variant-kind :$kinds :$kind />@endif
                    @if ($services)<x-service-kind :$services :$service />@endif
                    <label>{{ $services ? 'Cari layanan atau kode' : 'Cari nominal atau kode' }}
                        <input name="q" type="search" maxlength="64" class="select-control" value="{{ $search }}" placeholder="Nama paket atau SKU">
                    </label>
                    <x-live-submit />
                    <span class="price-count" data-live-summary>{{ number_format($products->total(), 0, ',', '.') }} varian</span>
                </form>
                <ul class="public-product-grid">
                    @forelse ($products as $product)
                        @php($variant = \App\Support\ProductVariant::describe($product))
                        <li>
                            <span class="variant-code">{{ $product->sku }}</span>
                            <h3>{{ $variant['name'] }}</h3>
                            @if ($variant['summary'])<strong class="variant-summary">{{ $variant['summary'] }}</strong>@endif
                            <span class="directory-target">{{ $variant['target'] }}</span>
                            <x-product-detail-button :$product :$variant />
                        </li>
                    @empty
                        <li class="col-span-full">Tidak ada varian yang cocok. Ubah pencarian atau jenis paket.</li>
                    @endforelse
                </ul>
                <div data-live-links>{{ $products->links() }}</div>
            </section>
        @endisset
        <x-reseller-cta />
    </main>
</x-public-layout>
