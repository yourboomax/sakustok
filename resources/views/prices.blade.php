@use('App\Support\Seo')
@use('App\Support\ServiceBrand')
@use('App\Support\GameRegion')
@use('App\Support\ProductVariant')
@php
    $seo = Seo::companyPage('harga');
    $trail = [['name' => 'Beranda', 'url' => Seo::url('/')], ['name' => $seo['title'], 'url' => Seo::url('harga')]];
@endphp
<x-public-layout :title="Seo::pageTitle($seo['title'])" :description="$seo['description']" :canonical="Seo::url('harga')"
    :json-ld="[Seo::breadcrumb($trail)]" :$trail :heading="$seo['title']" :$company
    lead="Pilih layanan dan periksa isi tiap paket. Masuk ke akun Anda untuk melihat harga Basic dan Spesial dalam rupiah.">
    <x-slot:actions>
        <a class="sks-primary" href="{{ route('prices.index') }}">Masuk untuk melihat harga <x-sks-icon name="arrow" size="17" /></a>
    </x-slot:actions>
    <main class="site-width page-body">
        <section class="price-catalog public-prices" data-live data-live-top>
            @php($filters = array_filter(['kategori' => $category, 'brand' => $brand, 'region' => $region, 'jenis_paket' => $kind, 'tipe' => $service, 'q' => $search], fn ($value) => filled($value)))
            <div class="shop-heading">
                <h2 tabindex="-1" data-live-focus>{{ $brand ? ServiceBrand::label($brand) : 'Cari produk' }}@if ($region) · {{ GameRegion::label($region, $brand) }}@endif</h2>
                <a href="{{ route('prices.index', $filters) }}" class="site-text-link">Lihat harga pilihan ini <x-sks-icon name="arrow" size="16" /></a>
            </div>
            <x-price-filter :$categories :$counts :$brands :$brand :$regions :$region :$kinds :$kind :$services :$service :$search />
            <p class="price-count" data-live-summary>{{ number_format($products->total(), 0, ',', '.') }} produk ditemukan.</p>
            <div class="directory-list">
                <div class="directory-head" aria-hidden="true"><span>Produk &amp; kode</span><span>Wilayah / kategori</span><span>Format tujuan</span><span>Rincian</span></div>
                @forelse ($products as $product)
                    @php($variant = ProductVariant::describe($product))
                    <article class="directory-entry">
                        <div class="price-item">
                            <x-brand-logo :brand="$product->brand" :type="$product->category" size="46" />
                            <div class="price-text">
                                <span class="variant-code">{{ ServiceBrand::label($product->brand) }} · {{ $product->sku }}</span>
                                <h3>{{ $variant['name'] }}</h3>
                                @if ($variant['summary'])<strong class="variant-summary">{{ $variant['summary'] }}</strong>@endif
                            </div>
                        </div>
                        @if ($product->region)
                            <span class="region-badge"><x-region-flag :code="$product->region" size="16" />{{ GameRegion::label($product->region) }}</span>
                        @else
                            <span>{{ $variant['facts']['Jenis layanan'] ?? $variant['facts']['Wilayah akun'] ?? $categories[$product->category] }}</span>
                        @endif
                        <span class="directory-target">{{ $variant['target'] }}</span>
                        <x-product-detail-button :$product :$variant />
                    </article>
                @empty
                    <p class="sks-empty">Tidak ada produk yang cocok. Coba nominal lain atau atur ulang filter.</p>
                @endforelse
            </div>
            <div class="mt-5" data-live-links>{{ $products->links() }}</div>
        </section>
        <section class="shop-levels" aria-labelledby="level-heading">
            <h2 id="level-heading">Harga mana yang berlaku untuk Anda?</h2>
            <div>
                <article>
                    <h3><x-sks-icon name="devices" /> Basic</h3>
                    <p>Harga untuk semua pembelian lewat web, baik untuk kebutuhan sendiri maupun pelanggan Anda. Pesanan API pertama juga memakai harga Basic.</p>
                    <a href="{{ route('register') }}" class="site-text-link">Daftar gratis <x-sks-icon name="arrow" size="16" /></a>
                </article>
                <article>
                    <h3><x-sks-icon name="award" /> Spesial</h3>
                    <p>Satu pesanan API Production yang berhasil membuka harga Spesial untuk pesanan API berikutnya. Saat saldo terpotong untuk pesanan web, level kembali ke Basic meski pesanan kemudian gagal. Hanya admin yang bisa memulihkannya.</p>
                    <a href="{{ route('docs.topic', 'profile') }}" class="site-text-link">Pelajari harga API <x-sks-icon name="arrow" size="16" /></a>
                </article>
            </div>
        </section>
    </main>
</x-public-layout>
