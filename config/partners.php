<?php

return [
    'omnisaku' => [
        'mode' => env('OMNISAKU_MODE', 'off'),
        // Direktori privat tempat panel owner Omnisaku menulis berkas kunci. Isinya tidak pernah disalin ke sini.
        'directory' => env('OMNISAKU_KEYS'),
        // Katalog dapat dibaca lebih dahulu. Pesanan nyata dibuka terpisah setelah worker dan saldo siap.
        'orders' => env('OMNISAKU_ORDERS_ENABLED', false),
    ],
    'vip' => [
        'enabled' => env('VIPRESELLER_ENABLED', false),
        'id' => env('VIPRESELLER_API_ID'),
        'key' => env('VIPRESELLER_API_KEY'),
        'tier' => env('VIPRESELLER_PRICE_TIER', 'auto'),
        // Kode cek nama yang sudah dipakai Omnisaku. Merek lain tidak ditebak.
        'nickname' => [
            'mobile legends' => 'mobile-legends', 'free fire' => 'free-fire', 'pubg mobile' => 'pubgm', 'valorant' => 'valorant',
            'genshin impact' => 'genshin-impact', 'honkai: star rail' => 'honkai-star-rail', 'point blank' => 'pointblank',
        ],
    ],
];
