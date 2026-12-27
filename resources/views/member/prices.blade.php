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
        @if (request('grup') === 'social')
            <p class="text-sm text-slate-600">Harga berlaku per paket. Cek nominal dan format ID tujuan di detail produk sebelum memesan.</p>
        @endif
        <section class="member-card price-catalog">
            @if (request()->boolean('favorit'))<h2 class="mb-4 font-bold">Favorit saya</h2>@endif
            <form method="GET" @class(['price-filter', 'has-region' => $regions]) data-live-filter>
                @if (request('grup'))<input type="hidden" name="grup" value="{{ request('grup') }}">@endif
                @if (request()->boolean('favorit'))<input type="hidden" name="favorit" value="1">@endif
                <label>Kategori
                    <select name="kategori" class="select-control">
                        <option value="">Semua</option>
                        @foreach ($categories as $type => $label)
                            @continue(empty($counts[$type]) && request('kategori') !== $type)
                            <option value="{{ $type }}" @selected(request('kategori') === $type)>{{ $label }} ({{ number_format($counts[$type] ?? 0, 0, ',', '.') }})</option>
                        @endforeach
                    </select>
                </label>
                <label>Layanan
                    <select name="brand" class="select-control">
                        <option value="">Semua</option>
                        @foreach ($brands as $name)<option value="{{ $name }}" @selected($brand === $name)>{{ ServiceBrand::label($name) }}</option>@endforeach
                    </select>
                </label>
                @if ($regions)
                    <label>Wilayah akun
                        <select name="region" class="select-control">
                            <option value="">Semua</option>
                            @foreach ($regions as $code => $total)<option value="{{ $code }}" @selected($region === $code)>{{ GameRegion::label($code, $brand) }} ({{ $total }})</option>@endforeach
                        </select>
                    </label>
                @endif
                <label>Cari produk
                    <x-text-input type="search" name="q" class="select-control" maxlength="64" :value="request('q')" placeholder="Nama / SKU" />
                </label>
                <x-live-submit />
            </form>
            <div class="my-3 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
                <p data-live-summary>{{ number_format($products->total(), 0, ',', '.') }} produk ditemukan.</p>
                <a class="inline-flex min-h-10 items-center font-semibold text-indigo-800 hover:underline" href="{{ route('prices.index') }}">Atur ulang filter</a>
            </div>
            @unless ($ordersEnabled)
                <p class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">Pembelian belum tersedia. Harga tetap ditampilkan sebagai acuan.</p>
            @endunless
            <div class="price-rows">
                <div class="price-header" aria-hidden="true">
                    <span>Kode &amp; produk</span>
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
                            <h2 title="{{ $product['name'] }}">{{ ServiceBrand::product($product['name'], $product['brand']) }}</h2>
                            <div class="flex min-w-0 flex-wrap items-center gap-x-3">
                                <span title="{{ $product['brand'] }}">{{ ServiceBrand::label($product['brand']) }}</span>
                                @if ($product['region'])<span class="region-badge"><x-region-flag :code="$product['region']" size="14" />{{ GameRegion::label($product['region']) }}</span>@endif
                                <x-product-detail-button :product="$product" :pricing="true" />
                            </div>
                            </div>
                        </div>
                        @foreach (['price' => 'Basic · Panel', 'special_price' => 'Spesial · API'] as $key => $title)
                            <div @class(['price-amount', 'special-amount' => $key === 'special_price'])>
                                <span>{{ $title }}</span>
                                <strong>Rp{{ number_format($product[$key], 0, ',', '.') }}</strong>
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
                                    <a class="sks-primary" href="{{ route('orders.create', ['sku' => $product['sku']]) }}#nominal">Beli<span class="sr-only"> {{ $product['name'] }}</span></a>
                                @endif
                            </form>
                        @endunless
                    </article>
                @empty
                    <p class="sks-empty">{{ request()->boolean('favorit') ? 'Tidak ada favorit yang cocok. Ubah filter untuk melihat produk lain.' : 'Belum ada produk pada pilihan ini. Coba nama atau SKU lain.' }}</p>
                @endforelse
            </div>
            <div class="mt-5">{{ $products->links() }}</div>
        </section>
    </x-member-page>
</x-app-layout>
