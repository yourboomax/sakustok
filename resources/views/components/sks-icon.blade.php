@props(['name', 'size' => 20])
@php
    $paths = [
        'ticket' => 'M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4V5Zm12 0v3m0 3v2m0 3v3',
        'people' => 'M15 21v-2a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v2M8.5 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM16 4a4 4 0 0 1 0 7m1 3a6 6 0 0 1 5 6',
        'calculator' => 'M5 2h14v20H5zM8 6h8M9 11h.2m2.8 0h.2m2.8 0h.2M9 15h.2m2.8 0h.2m2.8 0h.2M9 18h.2m2.8 0h.2m2.8 0h.2',
        'globe' => 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0ZM2 12h20M12 2c-6 5-6 15 0 20 6-5 6-15 0-20Z',
        'home' => 'M3 10 12 3l9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z',
        'order' => 'M4 8h16l-1 13H5L4 8Zm4 1V6a4 4 0 1 1 8 0v3',
        'award' => 'M6 4h12v5a6 6 0 1 1-12 0V4Zm0 2H2v1c0 3 2 5 5 5m11-6h4v1c0 3-2 5-5 5m-5 3v5m-4 0h8',
        'history' => 'M3 4v5h5M3 9a9 9 0 1 1 1 8m8-10v5l4 2',
        'qr' => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h3v3h-3zM21 14v4m-7 3h3m4 0h-.1M6.5 6.5h.1m10.9 0h.1m-11.1 11h.1',
        'bank' => 'm3 8 9-5 9 5v1H3zM5 12v6m5-6v6m4-6v6m5-6v6M3 21h18',
        'wallet' => 'M20 9V7H5a2 2 0 0 1 0-4h12v4M3 5v14a2 2 0 0 0 2 2h15v-5m1-5h-5a2.5 2.5 0 0 0 0 5h5zM17 13.5h.1',
        'bell' => 'M5 10a7 7 0 0 1 14 0c0 4 1 5 2 7H3c1-2 2-3 2-7Zm4 10a4 4 0 0 0 6 0',
        'prices' => 'M4 3h8l10 10-9 9-10-10V4a1 1 0 0 1 1-1Zm4 6a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z',
        'chart' => 'M3 3v18h18M8 16v-4m5 4V6m5 10V9',
        'pages' => 'M12 6C9 4 5 4 2 5v14c4-1 7-1 10 1 3-2 6-2 10-1V5c-3-1-7-1-10 1v14',
        'pulse' => 'M2 12h5l3-9 4 18 3-9h5',
        'api' => 'm7 7-5 5 5 5m10-10 5 5-5 5M14 4l-4 16',
        'key' => 'M13 13a6 6 0 1 0-2-2L3 19v3h4v-3h3v-3h1zM17 7h.1',
        'user' => 'M16.5 7.5a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM3.5 21a8.5 7 0 0 1 17 0',
        'logout' => 'M9 4H3v16h6m-1-8h13m-5-5 5 5-5 5',
        'shield' => 'm12 2 9 4v5c0 6-6 10-9 11-3-1-9-5-9-11V6l9-4Zm-4 10 3 3 5-6',
        'transfer' => 'M3 8h17l-4-4m5 12H4l4 4',
        'down' => 'm6 9 6 6 6-6',
        'arrow' => 'M3 12h18m-7-7 7 7-7 7',
        'check' => 'm5 12 4.5 4.5L19 7',
        'plus' => 'M12 4v16M4 12h16',
        'search' => 'M18 10.5a7.5 7.5 0 1 1-15 0 7.5 7.5 0 1 1 15 0ZM16 16l5 5',
        'eye' => 'M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Zm13 0a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
        'eye-off' => 'M3 3l18 18M10 5c7-2 12 7 12 7s-1 2-3 4M6 7a21 21 0 0 0-4 5s5 9 14 6',
        'premium' => 'M3 6l4 2 5-5 5 5 4-2-2 11H5L3 6Zm2 15h14',
        'chat' => 'M21 11.5a9 9 0 0 1-9 9c-1.5 0-2.8-.3-4-.9l-5 1.5 1.5-5a9 9 0 1 1 16.5-4.6ZM8 10h8m-8 4h5',
        'layers' => 'm2 7 10-5 10 5-10 5L2 7Zm0 5 10 5 10-5M2 17l10 5 10-5',
        'devices' => 'M12 17H3a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2M10 17v3m-4 0h6M16 10h5a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-5a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1ZM18.5 18h.1',
        'clock' => 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0ZM12 7v5l3 2',
        'copy' => 'M8 8h13v13H8zM16 4V3H3v13h1',
    ];
@endphp
<svg {{ $attributes->merge(['class' => 'shrink-0']) }} width="{{ $size }}" height="{{ $size }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    <path d="{{ $paths[$name] }}" />
</svg>
