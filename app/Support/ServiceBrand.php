<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Logo dan penulisan nama layanan untuk tampilan. Nilai merek di basis data tidak pernah diubah dari sini. */
final class ServiceBrand
{
    /** Merek yang kapitalisasinya tidak bisa ditebak dari tulisan pemasok. */
    private const NAMES = [
        'go pay' => 'GoPay', 'shopee pay' => 'ShopeePay', 'linkaja' => 'LinkAja', 'ovo' => 'OVO', 'dana' => 'DANA', 'pln' => 'PLN', 'pgn' => 'PGN',
        'xl' => 'XL', 'axis' => 'AXIS', 'tri' => 'Tri', 'by.u' => 'by.U', 'm1' => 'M1', 'xox' => 'XOX', 'digi' => 'Digi', 'yes' => 'Yes',
        'umobile' => 'U Mobile', 'tunetalk' => 'Tune Talk', 'starhub' => 'StarHub', 'my by nt' => 'my by NT', 'truemove h' => 'TrueMove H',
        'k-vision dan gol' => 'K-Vision dan GOL', 'kawan kvision' => 'Kawan K-Vision', 'wifi id' => 'WiFi.id', 'wetv' => 'WeTV',
        'playstation' => 'PlayStation', 'unipin voucher' => 'UniPin Voucher', 'touch n go' => "Touch 'n Go", 'grab' => 'Grab', 'xbox' => 'Xbox',
        'google play us region' => 'Google Play US', 'steam wallet (idr)' => 'Steam Wallet (IDR)', 'pubg mobile' => 'PUBG Mobile',
        'arena of valor' => 'Arena of Valor', 'call of duty mobile' => 'Call of Duty Mobile', 'au2 mobile' => 'AU2 Mobile', 'mu origin 3' => 'MU Origin 3', 'viu' => 'Viu', 'magic chess' => 'Magic Chess Go Go',
    ];

    /** Urutan awal pilihan layanan. Sisanya mengikuti abjad. */
    private const FEATURED = [
        'mobile legends', 'free fire', 'pubg mobile', 'valorant', 'telkomsel', 'indosat', 'xl', 'dana', 'go pay', 'pln',
        'honor of kings', 'genshin impact', 'roblox', 'magic chess', 'tri', 'axis', 'smartfren', 'by.u', 'ovo', 'shopee pay', 'linkaja',
        'free fire max', 'call of duty mobile', 'arena of valor', 'honkai star rail', 'google play indonesia', 'steam wallet (idr)',
        'garena', 'unipin voucher', 'playstation', 'razer gold', 'spotify', 'vidio', 'wetv',
    ];

    /** @var array<string, string>|null */
    private static ?array $logos = null;

    /** Path relatif dari public, atau null agar pemanggil memakai ikon kategori. */
    public static function logo(?string $brand): ?string
    {
        self::$logos ??= json_decode((string) file_get_contents(resource_path('data/service-logos.json')), true, 2, JSON_THROW_ON_ERROR);
        $file = self::$logos[self::key($brand)] ?? null;

        return $file === null ? null : 'images/layanan/'.$file.'.webp';
    }

    public static function label(?string $brand): string
    {
        $brand = Str::squish((string) $brand);

        return self::NAMES[self::key($brand)]
            ?? (preg_match('/\p{Ll}/u', $brand) === 1 ? $brand : mb_convert_case($brand, MB_CASE_TITLE, 'UTF-8'));
    }

    public static function isFeatured(?string $brand): bool
    {
        return in_array(self::key($brand), self::FEATURED, true);
    }

    /** Kunci urut: layanan pilihan lebih dahulu, lalu abjad tanpa membedakan huruf besar. */
    public static function order(?string $brand): string
    {
        $place = array_search(self::key($brand), self::FEATURED, true);

        return sprintf('%03d', $place === false ? 999 : $place).self::key(self::label($brand));
    }

    /** Nama produk tanpa merek kapital semua, misalnya "MOBILE LEGENDS 86 Diamond" menjadi "Mobile Legends 86 Diamond". */
    public static function product(string $name, ?string $brand): string
    {
        $rest = self::withoutBrand($name, $brand);

        return $rest === null ? Str::squish($name) : self::plain($brand).' '.$rest;
    }

    /** Nominal saja, untuk halaman yang judulnya sudah menyebut layanan dan wilayahnya. */
    public static function package(string $name, ?string $brand): string
    {
        $short = GameRegion::applies($brand) ? GameRegion::strip($name) : $name;
        $rest = self::withoutBrand($short, $brand);
        if ($rest !== null && self::key($brand) === 'magic chess') {
            $rest = (string) preg_replace('/^go go\s+/iu', '', $rest);
        }
        if (GameRegion::applies($brand) && ($amount = self::diamonds($rest ?? $short)) !== null) {
            return $amount;
        }

        // Sisa berupa angka saja (misalnya "10.000") tidak menjelaskan apa yang dibeli.
        return $rest !== null && preg_match('/\p{L}{2}/u', $rest) === 1 ? $rest : self::product($short, $brand);
    }

    /**
     * Pemasok mendaftarkan nominal yang sama lebih dari sekali, misalnya "5 Diamond" dan "5 Diamonds (Indonesia)".
     * Pembeli cukup melihat yang pertama dalam urutan. SKU yang sengaja dipilih tetap dipertahankan.
     *
     * @template T of array|object
     *
     * @param  iterable<T>  $items
     * @return list<T>
     */
    public static function distinct(iterable $items, ?string $selected = null): array
    {
        $packages = [];
        foreach ($items as $item) {
            $key = data_get($item, 'region').'|'.mb_strtolower(self::package(data_get($item, 'name'), data_get($item, 'brand')));
            if (! isset($packages[$key]) || ($selected !== null && data_get($item, 'sku') === $selected)) {
                $packages[$key] = $item;
            }
        }

        return array_values($packages);
    }

    /** "86 (78+8) Diamonds", "78 + 8 Diamonds", dan "86 Diamond" adalah nominal yang sama. */
    private static function diamonds(string $package): ?string
    {
        $bonus = '(?:\(\s*[\d.]+\s*\+\s*[\d.]+\s*\)\s*)?';
        if (preg_match('/\A(\d[\d.]*)\s*(?:\+\s*(\d[\d.]*)\s*)?'.$bonus.'diamonds?\s*'.$bonus.'\z/iu', trim($package), $match) !== 1) {
            return null;
        }
        $total = (int) str_replace('.', '', $match[1]) + (int) str_replace('.', '', $match[2] ?? '');

        return number_format($total, 0, ',', '.').' Diamonds';
    }

    private static function withoutBrand(string $name, ?string $brand): ?string
    {
        $name = Str::squish($name);
        $brand = Str::squish((string) $brand);
        if ($brand === '' || preg_match('/\A'.preg_quote($brand, '/').'\s+(?=\S)/iu', $name, $match) !== 1) {
            return null;
        }

        return mb_substr($name, mb_strlen($match[0]));
    }

    private static function plain(?string $brand): string
    {
        // Nama lengkap gim ini sudah ditulis pemasok setelah mereknya.
        return self::key($brand) === 'magic chess' ? 'Magic Chess' : self::label($brand);
    }

    private static function key(?string $brand): string
    {
        return mb_strtolower(Str::squish((string) $brand));
    }
}
