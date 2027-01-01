<?php

namespace App\Services;

/** Kebijakan pendaftaran admin. Akun yang sudah terdaftar tetap wajib melewati tantangan kode. */
final class AdminTwoFactorPolicy
{
    public static function postponed(): bool
    {
        return config('h2h.admin_2fa_required') === 'before_deposits'
            && config('h2h.tripay.live') === false && ! TradingMode::depositActivated();
    }

    public static function required(): bool
    {
        return match (config('h2h.admin_2fa_required')) {
            false => TradingMode::transportReady() || TradingMode::depositActivated(),
            'before_deposits' => ! self::postponed(),
            default => true,
        };
    }
}
