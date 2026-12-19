<?php

return [
    'driver' => env('DIGIFLAZZ_DRIVER', 'mock'),
    'catalog_driver' => env('DIGIFLAZZ_CATALOG_DRIVER', 'digiflazz'),
    'testing' => env('DIGIFLAZZ_TESTING', true),
    'username' => env('DIGIFLAZZ_USERNAME'),
    'key' => env('DIGIFLAZZ_API_KEY'),
    // Key baca-saja untuk daftar harga dan cek saldo. Transaksi tidak pernah memakainya, jadi
    // Production Key bisa menarik katalog tanpa membuka jalur belanja sebelum mode live disiapkan.
    'catalog_key' => env('DIGIFLAZZ_CATALOG_KEY'),
    'callback_secret' => env('DIGIFLAZZ_WEBHOOK_SECRET'),
    'tripay' => [
        'merchant' => env('TRIPAY_MERCHANT_CODE'),
        'key' => env('TRIPAY_API_KEY'),
        'private_key' => env('TRIPAY_PRIVATE_KEY'),
        'live' => env('TRIPAY_LIVE', false),
        'minimum' => (int) env('MIN_DEPOSIT', 10000),
        'methods' => ['QRIS' => 'QRIS', 'BRIVA' => 'BRI Virtual Account', 'BNIVA' => 'BNI Virtual Account'],
    ],
];
