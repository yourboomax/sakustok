<?php

namespace App\Services;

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

    public static function depositsEnabled(): bool
    {
        if (self::current() === 'mock') {
            return app()->runningUnitTests();
        }

        return self::ordersEnabled() && config('h2h.tripay.live') === true
            && filled(config('h2h.tripay.merchant')) && filled(config('h2h.tripay.key')) && filled(config('h2h.tripay.private_key'));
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
