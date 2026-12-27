@props(['brand', 'type' => null, 'size' => 48])
@php($file = \App\Support\ServiceBrand::logo($brand))
{{-- Nama layanan selalu ditulis di sebelahnya, jadi gambar tidak dibacakan dua kali. --}}
<span {{ $attributes->class(['brand-logo', 'is-icon' => $file === null]) }} style="--logo: {{ (int) $size }}px" aria-hidden="true">
    @if ($file)
        <img src="{{ asset($file) }}" alt="" width="{{ (int) $size }}" height="{{ (int) $size }}" loading="lazy" decoding="async">
    @else
        <x-category-icon :type="$type ? \App\Services\MemberServices::icon($type) : 'catalog'" :size="(int) round($size * .64)" />
    @endif
</span>
