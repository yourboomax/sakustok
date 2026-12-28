@props(['brand', 'type', 'region' => null, 'total'])
<x-brand-logo :$brand :$type size="60" />
<span class="brand-name">
    {{ \App\Support\ServiceBrand::label($brand) }}
    @if ($region)
        <span class="card-market">
            <x-region-flag :code="$region" size="17" />
            <span>{{ \App\Support\GameRegion::label($region, $brand) }}</span>
        </span>
    @endif
</span>
<small>{{ number_format($total, 0, ',', '.') }} produk</small>
