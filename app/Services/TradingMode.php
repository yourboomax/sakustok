<?php

namespace App\Services;

use App\Services\Deposits\DepositMethods;
use Illuminate\Support\Facades\DB;

class TradingMode
{
    public static function current(): string
    {
        return match (config('h2h.driver')) {
            'mock' => 'mock',
            'digiflazz' => config('h2h.testing') === false ? 'live' : 'testing',
            default => throw new H2hException('99', 'Mode transaksi tidak tersedia.', 503),
        };
    }

    public static function ordersEnabled(): bool
    {
        if (self::current() === 'mock') {
            return app()->runningUnitTests();
        }

        return self::current() === 'live' && filled(config('h2h.username')) && filled(config('h2h.key'))
            && filled(config('h2h.callback_secret'));
    }

    /** Pembuatan tagihan baru memerlukan setidaknya satu metode aktif. */
    public static function depositsEnabled(): bool
    {
        return self::depositProcessingEnabled() && DepositMethods::active() !== [];
    }

    /** Rekonsiliasi tagihan lama tetap berjalan saat semua metode baru dinonaktifkan. */
    public static function depositProcessingEnabled(): bool
    {
        return self::depositGatewayReady() && self::depositActivated();
    }

    /** Syarat mode dan kredensial TriPay saja, tanpa melihat saklar aktivasi. */
    public static function depositGatewayReady(): bool
    {
        if (self::current() === 'mock') {
            return app()->runningUnitTests();
        }

        if (! in_array(self::current(), ['live', 'testing'], true)) {
            return false;
        }

        return config('h2h.tripay.live') === true
            && filled(config('h2h.tripay.merchant')) && filled(config('h2h.tripay.key')) && filled(config('h2h.tripay.private_key'));
    }

    /**
     * Saklar aktivasi deposit dari admin; bawaan mati bila belum pernah diatur.
     * Kunci `deposit_test_activation` hanya dipakai skrip uji proses anak agar keadaan
     * induk yang belum commit bisa ditiru; tidak diisi dari lingkungan produksi.
     */
    public static function depositActivated(): bool
    {
        return (app()->runningUnitTests() && config('h2h.deposit_test_activation') === true)
            || DB::table('settings')->where('key', \App\Support\DepositActivation::SETTING)->value('value') === \App\Support\DepositActivation::ON;
    }

    public static function guard(): string
    {
        $mode = self::current();
        if (app()->isProduction() && $mode === 'mock') {
            throw new H2hException('99', 'Driver mock dilarang di lingkungan produksi.', 503);
        }
        $saved = DB::table('settings')->where('key', 'trading_mode')->value('value');
        $modeClass = static fn (string $value) => match ($value) {
            'mock' => 'simulation',
            'testing' => 'test',
            'live' => 'live',
            default => 'invalid',
        };
        if ($saved === null) {
            DB::table('settings')->insertOrIgnore(['key' => 'trading_mode', 'value' => $mode]);
            $saved = DB::table('settings')->where('key', 'trading_mode')->sharedLock()->value('value');
        }
        if ($modeClass((string) $saved) !== $modeClass($mode) || $modeClass($mode) === 'invalid') {
            throw new H2hException('99', 'Basis data dibuka dengan mode transaksi berbeda.', 503);
        }

        return $mode;
    }
}
