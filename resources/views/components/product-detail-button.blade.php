@props(['product', 'pricing' => false])
@if ($pricing || filled(data_get($product, 'notes')) || filled(data_get($product, 'description')) || filled(data_get($product, 'process_estimate')))
    <div x-data class="product-detail">
        <button type="button" class="detail-button" @click="$refs.detail.showModal()" aria-haspopup="dialog">
            Detail<span class="sr-only"> {{ data_get($product, 'name') }}</span>
        </button>
        <dialog x-ref="detail" aria-label="Informasi {{ data_get($product, 'name') }}" class="m-auto max-h-[85dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl bg-white p-6 text-left text-sm text-slate-900 backdrop:bg-slate-950/55">
            <h3 class="mb-3 break-words text-base font-bold">{{ data_get($product, 'name') }}</h3>
            @if ($pricing)
                <p class="mb-3 break-words text-slate-600">{{ $product['brand'] }}</p>
                <div x-data="copyField" class="mb-4 rounded-xl bg-indigo-50 px-3 pb-3 pt-1">
                    <div class="flex flex-wrap items-center justify-between gap-1">
                        <span class="font-semibold">Kode produk</span>
                        <button type="button" class="inline-flex min-h-11 items-center gap-2 text-xs font-bold text-indigo-800" @click="copy">
                            <x-sks-icon name="copy" size="16" />
                            <span aria-live="polite" x-text="status === 'copied' ? 'Tersalin' : (status === 'failed' ? 'Salin manual' : 'Salin kode')">Salin kode</span>
                        </button>
                    </div>
                    <code x-ref="value" class="block select-all break-all text-sm font-semibold text-indigo-950">{{ $product['sku'] }}</code>
                </div>
                <dl class="mb-4 space-y-2 text-sm">
                    @foreach (['price' => 'Basic · Panel', 'special_price' => 'Spesial · API'] as $field => $name)
                        <div class="flex flex-wrap justify-between gap-x-2">
                            <dt>{{ $name }}</dt>
                            <dd class="font-bold tabular-nums">Rp{{ number_format($product[$field], 0, ',', '.') }}</dd>
                        </div>
                    @endforeach
                </dl>
                @can('reseller')
                    <a class="sks-secondary mb-4 w-full" href="{{ route('tools.calculator', ['sku' => $product['sku']]) }}"><x-sks-icon name="calculator" size="17" />Hitung harga jual</a>
                @endcan
            @endif
            <x-product-info :product="$product" />
            <button type="button" class="sks-primary mt-5 w-full" @click="$refs.detail.close()">Tutup</button>
        </dialog>
    </div>
@endif
