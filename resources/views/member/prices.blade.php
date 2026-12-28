@use('App\Support\GameRegion')
@use('App\Support\ServiceBrand')
@php($categories = \App\Actions\MemberPanel::CATEGORIES)
@if (request('grup'))
    @php($categories = array_intersect_key($categories, array_flip(\App\Services\MemberInsights::categories(request('grup')))))
@endif
@php($isFrozen = auth()->user()->isFrozen())
<x-app-layout title="Daftar harga">
    <x-member-page heading="Daftar harga">
        <x-slot:actions>
            @can('reseller')<a class="sks-secondary" href="{{ route('tools.calculator') }}"><x-sks-icon name="calculator" size="17" />Kalkulator</a>@endcan
            <a class="sks-secondary" href="{{ route('prices.index', ['favorit' => 1]) }}" @if (request()->boolean('favorit')) aria-current="page" @endif>Favorit saya</a>
            @unless ($isFrozen)
                <a href="{{ route('client.csv') }}" class="sks-primary">Unduh CSV</a>
            @endunless
        </x-slot:actions>
        <x-member-level />
        <x-member-groups route="prices.index" :group="request('grup')" :counts="$counts" />
        @if (request('grup') === 'social' || request('kategori') === 'social')
            <p class="text-sm text-slate-600">Tarif sosial media dihitung per 1.000 unit. Total mengikuti jumlah pesanan dan dibulatkan ke atas dalam rupiah.</p>
        @endif
        <section class="member-card price-catalog" data-live-top>
            @if (request()->boolean('favorit'))<h2 class="mb-4 font-bold">Favorit saya</h2>@endif
            <x-price-filter :$categories :$counts :$brands :$brand :$regions :$region :$kinds :$kind :$services :$service :$search member />
            <div class="price-count" data-live-summary tabindex="-1" data-live-focus>
                <strong>{{ number_format($products->total(), 0, ',', '.') }} produk ditemukan.</strong>
                @if ($brand) {{ ServiceBrand::label($brand) }} @endif
                @if ($region) · {{ GameRegion::label($region, $brand) }} @endif
            </div>
            @unless ($ordersEnabled)
                <p class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">Pembelian belum tersedia. Harga tetap ditampilkan sebagai acuan.</p>
            @endunless
            <div class="price-rows">
                <div class="price-header" aria-hidden="true">
                    <span>Kode &amp; produk</span>
                    <span>Wilayah &amp; format tujuan</span>
                    <span>Basic · Panel</span>
                    <span>Spesial · API</span>
                    <span>Status</span>
                    @unless ($isFrozen)<span>Pilihan</span>@endunless
                </div>
                @forelse ($products as $product)
                    <article @class(['price-row', 'price-long' => $product['price'] >= 100000000])>
                        <div class="price-item">
                            <x-brand-logo :brand="$product['brand']" :type="$product['category']" size="52" />
                            <div class="price-text">
                            <code title="{{ $product['sku'] }}"><span>{{ substr($product['sku'], 0, -6) }}</span><span>{{ substr($product['sku'], -6) }}</span></code>
                            <h2 title="{{ $product['name'] }}">{{ $product['variant']['name'] }}</h2>
                            @if ($product['variant']['summary'])<strong class="variant-summary">{{ $product['variant']['summary'] }}</strong>@endif
                            <div class="flex min-w-0 flex-wrap items-center gap-x-3">
                                <span title="{{ $product['brand'] }}">{{ ServiceBrand::label($product['brand']) }}</span>
                                <x-product-detail-button :product="$product" :variant="$product['variant']" pricing />
                            </div>
                            </div>
                        </div>
                        <div class="price-target">
                            @if ($product['region'])
                                <span class="region-badge"><x-region-flag :code="$product['region']" size="14" />{{ GameRegion::label($product['region']) }}</span>
                            @else
                                <strong>{{ $product['variant']['facts']['Jenis layanan'] ?? $product['variant']['facts']['Wilayah akun'] ?? $product['variant']['facts']['Kategori'] ?? 'Produk' }}</strong>
                            @endif
                            <span>{{ $product['variant']['target'] }}</span>
                        </div>
                        @foreach (['price' => 'Basic · Panel', 'special_price' => 'Spesial · API'] as $key => $title)
                            <div @class(['price-amount', 'special-amount' => $key === 'special_price'])>
                                <span>{{ $title }}</span>
                                <strong>Rp{{ number_format($product[$key], 0, ',', '.') }}</strong>
                                @isset($product['price_unit'])<small class="block text-xs">per 1.000</small>@endisset
                            </div>
                        @endforeach
                        <span @class(['price-badge', 'is-ready' => $product['status'] === 'active'])>
                            {{ $product['status'] === 'active' ? 'Tersedia' : 'Belum dapat dipesan' }}
                        </span>
                        @unless ($isFrozen)
                            <form method="POST" action="{{ route('prices.favorite') }}" class="price-actions">
                                @csrf
                                <input type="hidden" name="sku" value="{{ $product['sku'] }}">
                                <button type="submit" name="save" value="{{ $product['favorite'] ? 0 : 1 }}"
                                        aria-pressed="{{ $product['favorite'] ? 'true' : 'false' }}" class="price-favorite"
                                        title="{{ $product['favorite'] ? 'Hapus dari favorit' : 'Simpan favorit' }}">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="{{ $product['favorite'] ? 'currentColor' : 'none' }}" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="m12 2.5 3.1 6.2 6.9 1-5 4.8 1.2 6.9-6.2-3.3-6.2 3.3L7 14.5 2 9.7l6.9-1Z"/></svg>
                                    <span>{{ $product['favorite'] ? 'Hapus dari favorit' : 'Simpan favorit' }}</span>
                                    <span class="sr-only">{{ $product['name'] }}</span>
                                </button>
                                @if ($product['status'] === 'active')
                                    <a class="sks-primary" href="{{ route('orders.create', ['sku' => $product['sku']]) }}">Beli<span class="sr-only"> {{ $product['name'] }}</span></a>
                                @endif
                            </form>
                        @endunless
                    </article>
                @empty
                    <p class="sks-empty">{{ request()->boolean('favorit') ? 'Tidak ada favorit yang cocok. Ubah filter untuk melihat produk lain.' : 'Belum ada produk pada pilihan ini. Coba nama atau SKU lain.' }}</p>
                @endforelse
            </div>
            <div class="mt-5" data-live-links>{{ $products->links() }}</div>
        </section>
    </x-member-page>
</x-app-layout>
