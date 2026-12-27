<?php

namespace App\Services\Games;

use App\Models\Product;
use App\Models\User;
use App\Services\H2hException;
use App\Services\H2hPricing;
use App\Services\MemberNetwork;
use App\Services\TradingMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

final class MlbbRegion
{
    public const SAMPLE = ['player' => '12345678', 'zone' => '1001'];

    public function __construct(private RegionLookup $provider) {}

    public function available(): bool
    {
        return $this->provider->available();
    }

    public function example(): array
    {
        return self::SAMPLE + ['nickname' => 'Pemain Contoh', 'region' => 'Indonesia', 'country_code' => 'ID', 'simulated' => true];
    }

    public function check(User $user, string $player, string $zone): array
    {
        MemberNetwork::ensureActive($user);
        if (! preg_match('/\A[0-9]{5,12}\z/', $player) || ! preg_match('/\A[0-9]{3,5}\z/', $zone)) {
            throw new H2hException('23', 'Periksa User ID dan Server ID.');
        }
        if (! $this->available()) {
            throw new H2hException('22', 'Pemeriksaan region belum aktif. Anda bisa mencoba contoh tanpa memakai ID pelanggan.', 503);
        }
        $key = 'mlbb:'.hash('sha256', $user->id.':'.$player.':'.$zone);
        $result = Cache::remember($key, 120, function () use ($player, $zone) {
            if (RateLimiter::tooManyAttempts('mlbb:provider', 60)) {
                throw new H2hException('29', 'Batas pengecekan tercapai. Coba lagi satu menit kemudian.', 429);
            }
            RateLimiter::hit('mlbb:provider', 60);

            return $this->provider->lookup($player, $zone);
        });

        return ['player' => $player, 'zone' => $zone, 'simulated' => false] + $result;
    }

    public function brand(): ?string
    {
        return Product::where('environment', TradingMode::guard())->where('needs_zone', true)
            ->whereHas('category', fn ($q) => $q->where('type', 'game'))->whereNotNull('brand')
            ->distinct()->orderBy('brand')->pluck('brand')->first(fn ($brand) => H2hPricing::brand($brand) === 'mobile legends');
    }
}
