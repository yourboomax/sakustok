<?php

// Hanya untuk akun luar negeri yang kelayakannya telah diperiksa pengelola.
// Tidak pernah memakai kredensial API, kunci privat atau kredensial gateway lain.
return [
    'enabled' => env('BINANCE_PAY_ENABLED', false),
    'members' => env('BINANCE_PAY_MEMBER_IDS', ''),
    'pay_id' => env('BINANCE_PAY_ID', ''),
    'account' => env('BINANCE_PAY_ACCOUNT_NAME', ''),
    'minutes' => env('BINANCE_PAY_QUOTE_MINUTES', '30'),
    'spread' => env('BINANCE_PAY_SPREAD_PERCENT', '2'),
];
