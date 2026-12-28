<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class H2hPricing
{
    /** Layanan yang dijual per jumlah menyimpan modal, margin dan harganya untuk satuan ini. */
    public const UNIT = 1000;

    /** Batas nilai satu pesanan. */
    public const MAX_PRICE = 10_000_000_000;

    /** Kunci tarif untuk semua merek yang tidak punya tarif sendiri. */
    public const ALL = '*';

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

    /** @return array{basic_bps: int, special_bps: int}|null tarif merek, lalu tarif semua produk */
    public static function rule(array $rules, string $brand): ?array
    {
        return $rules[self::brand($brand)] ?? $rules[self::ALL] ?? null;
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

    /**
     * Begitu tarif persen berlaku, harga murni modal ditambah persen. Margin rupiah lama ikut dinolkan,
     * karena bila tersisa seller yang sah akan dianggap melampaui batas harga.
     */
    public static function quote(string $brand, int $cost, int $minimum, array $rules): array
    {
        $rule = self::rule($rules, $brand);
        if ($rule === null) {
            return ['price' => self::price($cost, $minimum, 0), 'markup_bps' => 0, 'special_bps' => 0, 'special_price' => null];
        }
        if ($rule['special_bps'] > $rule['basic_bps']) {
            throw new H2hException('23', 'Tarif Spesial tidak boleh lebih tinggi dari Basic.');
        }

        return [
            'price' => self::price($cost, 0, $rule['basic_bps']), 'markup_bps' => $rule['basic_bps'],
            'special_bps' => $rule['special_bps'], 'special_price' => self::price($cost, 0, $rule['special_bps']), 'min_margin' => 0,
        ];
    }

    /**
     * Harga baru untuk SKU yang sudah ada. Merek dapat berganti nama di pemasok, dan nama barunya belum tentu
     * punya tarif. Persentase terakhir dipertahankan supaya harganya tidak jatuh ke modal.
     */
    public static function reprice(ProductPrice $price, string $brand, int $cost, array $rules): array
    {
        if (self::rule($rules, $brand) === null && $price->markup_bps > 0) {
            $rules = [self::ALL => ['basic_bps' => $price->markup_bps, 'special_bps' => $price->special_bps]];
        }

        return self::quote($brand, $cost, $price->min_margin, $rules);
    }

    /** Persentase tanpa nol di belakang koma, misalnya 3% atau 2,25%. */
    public static function label(int $points): string
    {
        return rtrim(rtrim(self::percent($points), '0'), ',').'%';
    }

    public function options(): array
    {
        $mode = TradingMode::current();
        $brands = Product::where('environment', $mode)->whereNotNull('brand')->distinct()->orderBy('brand')
            ->pluck('brand')->filter()->mapWithKeys(fn ($name) => [self::brand($name) => $name])->all();

        return ['pricingBrands' => $brands, 'pricingRules' => self::rules($mode)];
    }

    /** @return array{basic_bps: int, special_bps: int} */
    public static function rates(string $basic, string $special): array
    {
        $rates = ['basic_bps' => self::points($basic), 'special_bps' => self::points($special)];
        if ($rates['special_bps'] > $rates['basic_bps']) {
            throw new H2hException('23', 'Tarif Spesial tidak boleh lebih tinggi dari Basic.');
        }

        return $rates;
    }

    public function configure(User $admin, string $brand, string $basic, string $special): void
    {
        $rates = self::rates($basic, $special);
        $this->save($admin, $brand, $rates);
    }

    /** Merek kembali memakai tarif semua produk. Tanpa tarif itu harganya akan jatuh ke modal, jadi ditolak. */
    public function remove(User $admin, string $brand): void
    {
        $this->save($admin, $brand, null);
    }

    private function save(User $admin, string $brand, ?array $rates): void
    {
        $brand = $brand === self::ALL ? self::ALL : self::brand($brand);
        if ($brand === '' || mb_strlen($brand) > 100) {
            throw new H2hException('23', 'Pilih merek dari katalog.');
        }
        DB::transaction(function () use ($admin, $brand, $rates) {
            AdminAudit::authorize($admin);
            $mode = TradingMode::guard();
            $key = ['environment' => $mode, 'brand' => $brand];
            $before = DB::table('h2h_brand_markups')->where($key)->lockForUpdate()->first();
            if ($rates === null) {
                if (! $before || $brand === self::ALL) {
                    throw new H2hException('21', 'Tarif merek ini sudah tidak ada.');
                }
                $default = DB::table('h2h_brand_markups')->where(['environment' => $mode, 'brand' => self::ALL])->sharedLock()->exists();
                if (! $default) {
                    throw new H2hException('22', 'Isi margin semua produk dahulu. Tanpa itu, harga merek ini tidak punya persentase.');
                }
                DB::table('h2h_brand_markups')->where($key)->delete();
            } else {
                if (! $before && $brand !== self::ALL && ! isset($this->options()['pricingBrands'][$brand])) {
                    throw new H2hException('23', 'Pilih merek dari katalog.');
                }
                DB::table('h2h_brand_markups')->updateOrInsert($key, [
                    ...$rates, 'updated_at' => now(), 'created_at' => $before?->created_at ?? now(),
                ]);
            }
            $old = $before ? ['basic_bps' => (int) $before->basic_bps, 'special_bps' => (int) $before->special_bps] : [];
            AdminAudit::record($admin, $rates === null ? 'pricing.brand_removed' : 'pricing.brand_updated', 'h2h_brand_markup',
                $before?->id ?? (int) DB::table('h2h_brand_markups')->where($key)->value('id'), [...$key, ...$old], [...$key, ...($rates ?? [])]);
        }, 3);
    }
}
