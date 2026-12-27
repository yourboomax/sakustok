<?php

namespace App\Services;

use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\TripayDriver;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SharedCatalog;
use App\Services\Suppliers\SupplierRegistry;
use App\Support\DepositActivation;
use Illuminate\Support\Facades\DB;

class TradingMode
{
    public static function current(): string
    {
        return match (config('h2h.driver')) {
            'mock' => 'mock',
            'digiflazz' => config('h2h.testing') === false ? 'live' : 'testing',
            SupplierRegistry::OMNISAKU => config('partners.omnisaku.mode') === 'sandbox' ? 'testing' : 'live',
            default => throw new H2hException('99', 'Mode transaksi tidak tersedia.', 503),
        };
    }

    public static function ordersEnabled(): bool
    {
        if (SupplierRegistry::primary() === SupplierRegistry::OMNISAKU) {
            return self::transportReady() && SupplierRegistry::open(SupplierRegistry::OMNISAKU);
        }

        return self::transportReady() && (! SharedCatalog::enabled() || SharedCatalog::fresh());
    }

    public static function transportReady(): bool
    {
        if (self::current() === 'mock') {
            return app()->runningUnitTests();
        }
        if (SupplierRegistry::primary() === SupplierRegistry::OMNISAKU) {
            // Membaca katalog tidak membuka penjualan. Saklar ini tetap mati sampai pemilik menyalakannya.
            return self::current() === 'live' && config('partners.omnisaku.orders') === true && OmnisakuDriver::enabled();
        }

        return self::current() === 'live' && filled(config('h2h.username')) && filled(config('h2h.key'))
            && filled(config('h2h.callback_secret')) && (! SharedCatalog::enabled() || SharedCatalog::canSend());
    }

    /** Pembuatan tagihan baru memerlukan setidaknya satu metode aktif. */
    public static function depositsEnabled(): bool
    {
        return self::depositOpeningIssue() === null;
    }

    public static function depositOpeningIssue(): ?string
    {
        return self::depositGatewayIssue() ?? match (true) {
            ! self::depositActivated() => 'Saklar aktivasi deposit belum menyala.',
            DepositMethods::active() === [] => 'Tidak ada metode deposit aktif di TriPay.',
            default => null,
        };
    }

    /** Gerbang penerbitan tagihan, tidak berlaku untuk penyelesaian tagihan lama. */
    public static function depositProcessingEnabled(): bool
    {
        return self::depositGatewayReady() && self::depositActivated();
    }

    public static function depositGatewayReady(): bool
    {
        return self::depositGatewayIssue() === null;
    }

    /** Pemeriksaan lokal tanpa inisialisasi DB, perubahan saklar, atau panggilan gateway. */
    public static function depositGatewayIssue(): ?string
    {
        $mode = self::current();
        $simulation = $mode === 'mock' && app()->runningUnitTests() && config('h2h.tripay.live') === false;
        if (! $simulation && $mode !== 'live') {
            return 'Mode transaksi produksi belum aktif.';
        }
        $saved = DB::table('settings')->where('key', 'trading_mode')->value('value');
        if ($saved !== null && $saved !== $mode) {
            return 'Mode basis data berbeda dari mode aplikasi.';
        }

        return $simulation ? null : app(TripayDriver::class)->configurationIssue();
    }

    public static function depositActivated(bool $lock = false): bool
    {
        return DB::table('settings')->where('key', DepositActivation::SETTING)
            ->when($lock, fn ($query) => $query->sharedLock())->value('value') === DepositActivation::ON;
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
