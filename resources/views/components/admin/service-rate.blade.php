@props(['product'])
<p class="rounded-lg bg-indigo-50 p-3 text-sm text-indigo-950">
    <strong>{{ \App\Support\SocialService::TYPES[$product->service] ?? 'Sosial Media' }} · Modal, harga, dan margin per 1.000 unit</strong>
    <span class="block">Jumlah {{ number_format($product->min_qty, 0, ',', '.') }}–{{ number_format($product->max_qty, 0, ',', '.') }} unit per pesanan.
        @if ($product->extra_input)Isian wajib: {{ \App\Support\SocialInput::FIELDS[$product->extra_input]['label'] ?? 'Periksa isian' }}.@endif
    </span>
</p>
