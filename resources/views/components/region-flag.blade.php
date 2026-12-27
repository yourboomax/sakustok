@props(['code', 'size' => 20])
@php
    // Emoji bendera tidak tampil di Windows, jadi bendera digambar sendiri.
    $stripes = [
        'id' => ['#e11d2e', '#fff'], 'ru' => ['#fff', '#1d4fb8', '#d92433'], 'th' => ['#d3203a', '#fff', '#2b2f6e', '#2b2f6e', '#fff', '#d3203a'],
        'sg' => ['#e4263a', '#fff'], 'my' => ['#d8202f', '#fff', '#d8202f', '#fff', '#d8202f', '#fff'], 'ph' => ['#1746b0', '#d3203a'],
        'br' => ['#0b9a48'], 'tr' => ['#e01f2d'],
    ][$code] ?? null;
@endphp
<svg {{ $attributes->class('region-flag') }} width="{{ $size }}" height="{{ $size }}" viewBox="0 0 24 24" aria-hidden="true">
    @if ($stripes)
        <g>
            @foreach ($stripes as $color)
                <rect width="24" height="{{ round(24 / count($stripes) + .1, 2) }}" y="{{ round($loop->index * 24 / count($stripes), 2) }}" fill="{{ $color }}" />
            @endforeach
            @switch($code)
                @case('sg')<path d="M9 3a4 4 0 1 0 0 7 4.6 4.6 0 0 1 0-7Z" fill="#fff" /><circle cx="11.6" cy="6.5" r="1.4" fill="#fff" />@break
                @case('my')<path d="M0 0h13v12H0z" fill="#1c2f86" /><path d="M8 3.2a3.4 3.4 0 1 0 0 5.6 4 4 0 0 1 0-5.6Z" fill="#fbc72d" /><circle cx="9.6" cy="6" r="1.4" fill="#fbc72d" />@break
                @case('ph')<path d="M0 0l13 12L0 24z" fill="#fff" /><circle cx="4.8" cy="12" r="2.2" fill="#fbc72d" />@break
                @case('br')<path d="m12 4 10 8-10 8L2 12z" fill="#fbd12f" /><circle cx="12" cy="12" r="4" fill="#23408f" />@break
                @case('tr')<path d="M13 7.6a5.2 5.2 0 1 0 0 8.8 4.4 4.4 0 1 1 0-8.8Z" fill="#fff" /><circle cx="16.4" cy="12" r="1.5" fill="#fff" />@break
            @endswitch
        </g>
    @else
        <rect width="24" height="24" fill="#dfe9ff" />
        <path d="M12 4a8 8 0 1 0 0 16 8 8 0 0 0 0-16ZM4 12h16M12 4c-4.4 4-4.4 12 0 16 4.4-4 4.4-12 0-16Z" fill="none" stroke="#3a4fd0" stroke-width="1.5" />
    @endif
</svg>
