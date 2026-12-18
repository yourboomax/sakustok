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

    public static function guard(): string
    {
        $mode = self::current();
        if (app()->isProduction() && $mode === 'mock') {
            throw new H2hException('99', 'Mode demo dilarang di lingkungan produksi.', 503);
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
            $saved = DB::table('settings')->where('key', 'trading_mode')->value('value');
        }
        if ($modeClass((string) $saved) !== $modeClass($mode) || $modeClass($mode) === 'invalid') {
            throw new H2hException('99', 'Basis data dibuka dengan mode transaksi berbeda.', 503);
        }

        return $mode;
    }
}
