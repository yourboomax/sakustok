@props(['price', 'per' => false])
@php($rupiah = static fn ($value) => $value === null ? 'Belum ada' : 'Rp'.number_format($value, 0, ',', '.'))
<dl class="admin-prices">
    <div><dt>Basic</dt><dd>{{ $rupiah($price?->price) }}</dd></div>
    <div><dt>Spesial</dt><dd>{{ $rupiah($price?->special_price ?? $price?->price) }}</dd></div>
    @if ($per)<div><dt class="sr-only">Satuan</dt><dd class="!font-normal">/ 1.000</dd></div>@endif
</dl>
