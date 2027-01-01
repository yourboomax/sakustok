<?php

use App\Services\Deposits\TripayChannels;
use App\Support\DepositExpiry;
use App\Support\DepositQuota;

$merchantChannels = env('TRIPAY_LIVE', false) === true;

return [
    'mlbb' => [
        'enabled' => env('MLBB_REGION_ENABLED', false),
        'username' => env('MLBB_REGION_USERNAME'),
        'secret' => env('MLBB_REGION_SECRET'),
    ],
    'member_transfers' => env('MEMBER_TRANSFERS_ENABLED', false),
    // false hanya untuk persiapan tertutup. before_deposits menunda pendaftaran sampai deposit produksi.
    'admin_2fa_required' => env('ADMIN_2FA_REQUIRED', true),
    'admin_notifications' => env('ADMIN_NOTIFICATIONS_ENABLED', env('APP_ENV') === 'production'),
    // Sumber produk dan pesanan: omnisaku, digiflazz atau mock. Nama lama tetap dibaca agar instalasi lama tidak berganti jalur.
    'driver' => env('H2H_DRIVER', env('DIGIFLAZZ_DRIVER', 'mock')),
    'catalog_driver' => env('DIGIFLAZZ_CATALOG_DRIVER', 'digiflazz'),
    'testing' => env('DIGIFLAZZ_TESTING', true),
    'username' => env('DIGIFLAZZ_USERNAME'),
    'key' => env('DIGIFLAZZ_API_KEY'),
    // Key baca-saja untuk daftar harga dan cek saldo. Transaksi tidak pernah memakainya, jadi
    // Production Key bisa menarik katalog tanpa membuka jalur belanja sebelum mode live disiapkan.
    'catalog_key' => env('DIGIFLAZZ_CATALOG_KEY'),
    'callback_secret' => env('DIGIFLAZZ_WEBHOOK_SECRET'),
    'shared_account' => env('DIGIFLAZZ_SHARED_ACCOUNT', false),
    'shared_catalog' => env('DIGIFLAZZ_SHARED_CATALOG'),
    // Terpisah dari kredensial, tagihan, callback dan saldo produksi.
    'tripay_sandbox' => [
        'enabled' => env('TRIPAY_SANDBOX_ENABLED', false),
        'merchant' => env('TRIPAY_SANDBOX_MERCHANT_CODE'),
        'key' => env('TRIPAY_SANDBOX_API_KEY'),
        'private_key' => env('TRIPAY_SANDBOX_PRIVATE_KEY'),
    ],
    'tripay' => [
        'reconcile' => env('TRIPAY_RECONCILE', false),
        'merchant' => env('TRIPAY_MERCHANT_CODE'),
        'key' => env('TRIPAY_API_KEY'),
        'private_key' => env('TRIPAY_PRIVATE_KEY'),
        'live' => env('TRIPAY_LIVE', false),
        'minimum' => (int) env('MIN_DEPOSIT', 10000),
        'expiry_minutes' => DepositExpiry::minutes(env('DEPOSIT_EXPIRY_MINUTES')),
        // Kuota tagihan deposit aktif (belum dibayar/belum kedaluwarsa) per member.
        // 0 berarti tanpa batas. Nilai negatif atau bukan angka memakai bawaan 3.
        'max_active_invoices' => DepositQuota::limit(env('DEPOSIT_MAX_ACTIVE_INVOICES')),
        'merchant_channels' => $merchantChannels,
        'methods' => $merchantChannels ? TripayChannels::METHODS : ['QRIS' => 'QRIS', 'BRIVA' => 'BRI Virtual Account', 'BNIVA' => 'BNI Virtual Account'],
    ],
    // Aturan input produk saat impor massal & validasi pesanan (khusus kategori game).
    // Pencocokan memakai exact match setelah normalisasi + daftar alias eksplisit (tanpa substring longgar).
    // Brand game yang belum terdaftar atau kategori non-auto (mis. voucher/streaming) disimpan nonaktif & terkunci untuk kurasi admin.
    'catalog_input_rules' => [
        'auto_active_categories' => ['pulsa', 'data', 'ppob'],
        'brands' => [
            'mobile legends' => [
                'aliases' => ['mobile legends: bang bang', 'mobile legends bang bang', 'mlbb'],
                'needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'numeric', 'zone_label' => 'Zone ID',
            ],
            'genshin impact' => ['needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'server', 'zone_label' => 'Server'],
            'honkai: star rail' => [
                'aliases' => ['honkai star rail', 'hsr'],
                'needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
            ],
            'zenless zone zero' => [
                'aliases' => ['zzz'],
                'needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
            ],
            'ragnarok m' => [
                'aliases' => ['ragnarok m: eternal love', 'ragnarok m eternal love'],
                'needs_zone' => true, 'input_profile' => 'alphanumeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
            ],
            'ragnarok origin' => [
                'aliases' => ['ragnarok origin global'],
                'needs_zone' => true, 'input_profile' => 'alphanumeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
            ],
            'tower of fantasy' => ['needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'server', 'zone_label' => 'Server'],
            'lifeafter' => [
                'aliases' => ['life after'],
                'needs_zone' => true, 'input_profile' => 'numeric', 'zone_profile' => 'server', 'zone_label' => 'Server',
            ],
            'valorant' => ['needs_zone' => false, 'input_profile' => 'riot_id'],
            'free fire' => [
                'aliases' => ['garena free fire'],
                'needs_zone' => false, 'input_profile' => 'numeric',
            ],
            'pubg mobile' => [
                'aliases' => ['pubgm'],
                'needs_zone' => false, 'input_profile' => 'numeric',
            ],
            'call of duty mobile' => [
                'aliases' => ['call of duty: mobile', 'cod mobile', 'codm'],
                'needs_zone' => false, 'input_profile' => 'numeric',
            ],
            'arena of valor' => [
                'aliases' => ['aov'],
                'needs_zone' => false, 'input_profile' => 'numeric',
            ],
            'higgs domino' => [
                'aliases' => ['higgs domino island'],
                'needs_zone' => false, 'input_profile' => 'numeric',
            ],
            'point blank' => [
                'aliases' => ['pb'],
                'needs_zone' => false, 'input_profile' => 'alphanumeric',
            ],
        ],
    ],
];
