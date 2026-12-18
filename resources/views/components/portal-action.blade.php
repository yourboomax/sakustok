@props(['href' => null, 'icon', 'tone' => 'toska'])
@php
    $base = asset('images/sakustok/services/tombol');
    $tag = $href === null ? 'button' : 'a';
    $defaults = $href === null ? ['type' => 'submit'] : ['href' => $href];
@endphp
<{{ $tag }} {{ $attributes->class(['portal-action', 'portal-action-light' => $tone === 'putih'])->merge($defaults) }}
    style="--surface: url('{{ $base }}/{{ $tone }}.svg'); --over: url('{{ $base }}/{{ $tone }}-hover.svg'); --down: url('{{ $base }}/{{ $tone }}-pressed.svg'); --off: url('{{ $base }}/nonaktif.svg')">
    <span>
        <img src="{{ $base }}/ikon-{{ $icon }}.svg" width="20" height="20" alt="">
        {{ $slot }}
    </span>
</{{ $tag }}>
