@props(['href', 'icon', 'tone' => 'toska'])
@php($base = asset('images/sakustok/services/tombol'))
<a href="{{ $href }}" {{ $attributes->class(['portal-action']) }}
   style="--surface: url('{{ $base }}/{{ $tone }}.svg'); --over: url('{{ $base }}/{{ $tone }}-hover.svg'); --down: url('{{ $base }}/{{ $tone }}-pressed.svg')">
    <span>
        <img src="{{ $base }}/ikon-{{ $icon }}.svg" width="20" height="20" alt="">
        {{ $slot }}
    </span>
</a>
