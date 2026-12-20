<?php

return [
    // Daftar IP/CIDR reverse proxy tepercaya (dipisah koma). Kosong = tidak percaya proxy mana pun; wildcard ditolak.
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    // Honeypot dan jeda waktu form publik. Dimatikan hanya di suite tes yang tidak menguji fitur ini.
    'bot_guard' => (bool) env('BOT_GUARD_ENABLED', true),

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET_KEY'),
    ],

    // Detik minimum sejak form dibuka sampai dikirim. Manusia hampir tidak pernah lebih cepat dari ini.
    'min_seconds' => [
        'register' => 3,
        'login' => 1,
        'forgot' => 2,
        'reset' => 2,
        'contact' => 3,
        'newsletter' => 1,
        'testimonial' => 3,
    ],

    'disposable_domains' => [
        '10minutemail.com', '20minutemail.com', 'dispostable.com', 'emailondeck.com', 'fakeinbox.com',
        'getairmail.com', 'getnada.com', 'guerrillamail.com', 'guerrillamail.net', 'guerrillamailblock.com',
        'harakirimail.com', 'mailcatch.com', 'maildrop.cc', 'mailinator.com', 'mailnesia.com', 'mintemail.com',
        'moakt.com', 'mohmal.com', 'mytemp.email', 'sharklasers.com', 'spamgourmet.com', 'temp-mail.io',
        'temp-mail.org', 'tempail.com', 'tempmail.com', 'tempmail.dev', 'tempmailo.com', 'tempr.email',
        'throwawaymail.com', 'trashmail.com', 'trashmail.de', 'yopmail.com', 'yopmail.net', 'emailfake.com',
        'tmpmail.org', 'tmail.ws', 'burnermail.io', 'inboxkitten.com', 'mailpoof.com', 'linshiyouxiang.net',
    ],
];
