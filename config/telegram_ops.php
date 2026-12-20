<?php

return [
    'enabled' => env('TELEGRAM_OPS_ENABLED', false),
    'token' => env('TELEGRAM_OPS_TOKEN'),
    'chat' => env('TELEGRAM_OPS_CHAT'),
    'minimum' => env('TELEGRAM_OPS_MINIMUM_RP'),
    'fresh' => env('TELEGRAM_OPS_FRESH_MINUTES'),
    'order' => env('TELEGRAM_OPS_ORDER_MINUTES'),
    'deposit' => env('TELEGRAM_OPS_DEPOSIT_MINUTES'),
    'cooldown' => env('TELEGRAM_OPS_COOLDOWN_MINUTES'),
];
