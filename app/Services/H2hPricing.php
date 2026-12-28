<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class H2hPricing
{
    /** Layanan yang dijual per jumlah menyimpan modal, margin dan harganya untuk satuan ini. */
    public const UNIT = 1000;

    /** Batas nilai satu pesanan. */
    public const MAX_PRICE = 10_000_000_000;

    /**
     * Nilai untuk jumlah tertentu, dibulatkan ke atas dalam rupiah. Tanpa jumlah, nilainya sudah untuk satu pesanan.
     * Perkaliannya dipecah agar jumlah terbesar tetap muat di integer.
     */
    public static function line(int $unit, ?int $quantity): int
    {
        return $quantity === null ? $unit
            : $unit * intdiv($quantity, self::UNIT) + intdiv($unit * ($quantity % self::UNIT) + self::UNIT - 1, self::UNIT);
    }

    /** Bagian harga yang sebanding dengan modal yang kembali, dibulatkan ke bawah. Hasil kali penuhnya dapat melampaui integer. */
    public static function share(int $price, int $returned, int $cost): int
    {
        if ($price <= 0 || $price > self::MAX_PRICE || $cost <= 0 || $cost > self::MAX_PRICE || $returned < 0 || $returned > $cost) {
            throw new H2hException('23', 'Nilai pengembalian di luar batas.');
        }
        $high = $price * intdiv($returned, 100_000);

        return intdiv($high, $cost) * 100_000 + intdiv(($high % $cost) * 100_000 + $price * ($returned % 100_000), $cost);
    }

    public static function brand(string $name): string
    {
        $normalized = mb_strtolower(Str::squish($name));
        $aliases = config('h2h.catalog_input_rules.brands.mobile legends.aliases', []);

        return in_array($normalized, $aliases, true) ? 'mobile legends' : $normalized;
    }

    /** Satu kali baca per sinkronisasi atau batch impor. Tidak ada harga ritel di sini. */
    public static function rules(string $environment): array
    {
        return DB::table('h2h_brand_markups')->where('environment', $environment)
            ->orderBy('brand')->get()->mapWithKeys(fn ($rule) => [$rule->brand => [
                'basic_bps' => (int) $rule->basic_bps, 'special_bps' => (int) $rule->special_bps,
            ]])->all();
    }

    public static function points(string $percent): int
    {
        if (! preg_match('/\A(?:[0-9]{1,2}(?:[.,][0-9]{1,2})?|100(?:[.,]0{1,2})?)\z/D', $percent)) {
            throw new H2hException('23', 'Isi persentase 0 sampai 100 dengan maksimal dua angka desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '.', $percent)), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function percent(int $points): string
    {
        return intdiv($points, 100).','.str_pad((string) ($points % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function price(int $cost, int $minimum, int $points): int
    {
        if ($cost < 0 || $cost > self::MAX_PRICE || $points < 0 || $points > 10_000 || $minimum > self::MAX_PRICE) {
            throw new H2hException('23', 'Modal atau aturan harga di luar batas.');
        }

        return $cost + max($minimum, intdiv($cost * $points + 9999, 10000));
    }

    /** Batas aman juga berlaku untuk seller cadangan dan biaya yang berubah sesudah order. */
    public static function ceiling(int $price, int $minimum, int $points): int
    {
        if ($price <= 0 || $price > self::MAX_PRICE || $points < 0 || $points > 10_000) {
            return 0;
        }

        return min($price - max(0, $minimum), intdiv($price * 10000, 10000 + $points));
    }

    /** Setara dengan ceiling() tanpa pembagian pecahan pada SQL. Alias hanya dari kode. */
    public static function coveredSql(string $alias = 'pp', bool $special = false): string
    {
        $price = self::priceSql($alias, $special);
        $points = $special ? "CASE WHEN {$alias}.special_price IS NOT NULL AND {$alias}.special_price <= {$alias}.price THEN {$alias}.special_bps ELSE {$alias}.markup_bps END" : "{$alias}.markup_bps";

        return "s.cost <= ($price) - CASE WHEN {$alias}.min_margin > 0 THEN {$alias}.min_margin ELSE 0 END"
            ." AND ($points) BETWEEN 0 AND 10000 AND ($price) BETWEEN 1 AND 10000000000"
            ." AND s.cost * (10000 + ($points)) <= ($price) * 10000";
    }

    public static function priceSql(string $alias, bool $special): string
    {
        return $special
            ? "CASE WHEN {$alias}.special_price <= {$alias}.price THEN {$alias}.special_price ELSE {$alias}.price END"
            : "{$alias}.price";
    }

    public static function quote(string $brand, int $cost, int $minimum, array $rules): array
    {
        $rule = $rules[self::brand($brand)] ?? null;
        $basic = $rule['basic_bps'] ?? 0;
        $special = $rule['special_bps'] ?? 0;
        if ($special > $basic) {
            throw new H2hException('23', 'Tarif Spesial tidak boleh lebih tinggi dari Basic.');
        }

        return [
            'price' => self::price($cost, $minimum, $basic), 'markup_bps' => $basic,
            'special_bps' => $special, 'special_price' => $rule ? self::price($cost, $minimum, $special) : null,
        ];
    }

    public function options(): array
    {
        $mode = TradingMode::current();
        $brands = Product::where('environment', $mode)->whereNotNull('brand')->distinct()->orderBy('brand')
            ->pluck('brand')->filter()->mapWithKeys(fn ($name) => [self::brand($name) => $name])->all();

        return ['pricingBrands' => $brands, 'pricingRules' => self::rules($mode)];
    }

    public function configure(User $admin, string $brand, string $basic, string $special): void
    {
        $rates = ['basic_bps' => self::points($basic), 'special_bps' => self::points($special)];
        if ($rates['special_bps'] > $rates['basic_bps']) {
            throw new H2hException('23', 'Tarif Spesial tidak boleh lebih tinggi dari Basic.');
        }
        $brand = self::brand($brand);
        if ($brand === '' || mb_strlen($brand) > 100) {
            throw new H2hException('23', 'Pilih merek dari katalog.');
        }
        DB::transaction(function () use ($admin, $brand, $rates) {
            AdminAudit::authorize($admin);
            $mode = TradingMode::guard();
            $key = ['environment' => $mode, 'brand' => $brand];
            $before = DB::table('h2h_brand_markups')->where($key)->lockForUpdate()->first();
            if (! $before && ! isset($this->options()['pricingBrands'][$brand])) {
                throw new H2hException('23', 'Pilih merek dari katalog.');
            }
            if ($rates['basic_bps'] === 0) {
                DB::table('h2h_brand_markups')->where($key)->delete();
            } else {
                DB::table('h2h_brand_markups')->updateOrInsert($key, [
                    ...$rates, 'updated_at' => now(), 'created_at' => $before?->created_at ?? now(),
                ]);
            }
            AdminAudit::record($admin, 'pricing.brand_updated', 'h2h_brand_markup',
                $before?->id ?? (int) DB::table('h2h_brand_markups')->where($key)->value('id'),
                [...$key, 'basic_bps' => (int) ($before?->basic_bps ?? 0), 'special_bps' => (int) ($before?->special_bps ?? 0)], [...$key, ...$rates]);
        }, 3);
    }
}
