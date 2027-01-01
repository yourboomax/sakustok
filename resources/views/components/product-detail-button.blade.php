@props(['product', 'variant', 'pricing' => false])
@php
    $sku = data_get($product, 'sku');
    $name = data_get($product, 'name');
    $memberPrice = data_get($product, 'price');
    $unit = data_get($product, 'min_qty') ? ' / 1.000' : '';
@endphp
<div x-data class="product-detail">
    <button type="button" class="detail-button" @click="$refs.detail.showModal()" aria-haspopup="dialog">
        Detail<span class="sr-only"> {{ $name }} · {{ $sku }}</span>
    </button>
    <dialog x-ref="detail" aria-label="Informasi {{ $name }}" class="variant-sheet m-auto max-h-[88dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl bg-white text-left text-sm text-slate-900 backdrop:bg-slate-950/55">
        <div class="variant-title">
            <x-brand-logo :brand="data_get($product, 'brand')" :type="data_get($product, 'category')" size="48" />
            <div><span>Detail produk</span><h3>{{ $name }}</h3></div>
            <button type="button" aria-label="Tutup detail" @click="$refs.detail.close()"><x-sks-icon name="close" /></button>
        </div>
        <div x-data="copyField" class="variant-sku">
            <div><span>Kode produk</span><code x-ref="value">{{ $sku }}</code></div>
            <button type="button" class="inline-flex min-h-11 items-center gap-2 text-xs font-bold text-indigo-800" @click="copy">
                <x-sks-icon name="copy" size="16" />
                <span aria-live="polite" x-text="status === 'copied' ? 'Tersalin' : (status === 'failed' ? 'Salin manual' : 'Salin kode')">Salin kode</span>
            </button>
        </div>
        <dl class="variant-facts">
            @foreach ($variant['facts'] as $key => $text)
                <div><dt>{{ $key }}</dt><dd>{{ $text }}</dd></div>
            @endforeach
            @if ($memberPrice !== null)
                <div><dt>Status</dt><dd>{{ data_get($product, 'status') === 'active' ? 'Tersedia' : 'Belum dapat dipesan' }}</dd></div>
                <div><dt>Basic · Panel</dt><dd>Rp{{ number_format($memberPrice, 0, ',', '.') }}{{ $unit }}</dd></div>
                @if ($pricing)
                    <div><dt>Spesial · API</dt><dd>Rp{{ number_format($product['special_price'], 0, ',', '.') }}{{ $unit }}</dd></div>
                @endif
            @endif
        </dl>
        @if ($variant['condition'])<p class="variant-warning">{{ $variant['condition'] }}</p>@endif
        <x-product-info :product="$product" />
        @if ($pricing)
            @can('reseller')
                <a class="sks-secondary mt-4 w-full" href="{{ route('tools.calculator', ['sku' => $sku]) }}"><x-sks-icon name="calculator" size="17" />Hitung harga jual</a>
            @endcan
        @elseif ($memberPrice === null)
            <a class="sks-secondary mt-4 w-full" href="{{ route('prices.index', ['q' => $sku]) }}">@guest Masuk untuk melihat harga @else Lihat harga produk @endguest</a>
        @endif
        <button type="button" class="sks-primary mt-3 w-full" @click="$refs.detail.close()">Tutup</button>
    </dialog>
</div>
