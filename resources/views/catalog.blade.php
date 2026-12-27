@php
    use App\Services\MemberServices;
    use App\Support\GameRegion;
    use App\Support\Seo;
    use App\Support\ServiceBrand;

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
                            <x-brand-logo :brand="$entry['brand']" :type="$category['type']" size="60" />
                            <strong>{{ $entry['name'] }}</strong>
                            <small>{{ number_format($entry['total'], 0, ',', '.') }} produk</small>
                        </a>
                    @endforeach
                </div>
            </section>
        @endisset

        @isset($brand)
            <section class="type-section">
                <h2>Pilihan nominal</h2>
                @if (count($regions) > 1)
                    <nav class="region-options" aria-label="Wilayah akun">
                        @foreach (array_keys($regions) as $code)
                            <a class="region-chip" href="{{ $brand['url'].'?region='.$code }}" rel="nofollow" @if ($region === $code) aria-current="page" @endif>
                                <x-region-flag :$code /><span>{{ GameRegion::label($code, $brand['key']) }}</span>
                            </a>
                        @endforeach
                    </nav>
                @endif
                <ul class="public-product-grid">
                    @foreach ($products as $product)
                        <li>
                            <h3>{{ ServiceBrand::package($product->name, $product->brand) }}</h3>
                            <x-product-detail-button :$product />
                        </li>
                    @endforeach
                </ul>
                {{ $products->links() }}
            </section>
        @endisset
        <x-reseller-cta />
    </main>
</x-public-layout>
