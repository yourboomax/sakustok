<?php

namespace App\Services\Suppliers;

use App\Support\GamePackage;
use App\Support\GameRegion;
use App\Support\ProductInputProfile;
use Illuminate\Support\Str;

/**
 * Menerjemahkan satu paket katalog Omnisaku menjadi penawaran SakuStok: merek tanpa label wilayah, kategori SakuStok,
 * dan format tujuan yang dikenal. Modalnya diteruskan apa adanya.
 */
final class OmnisakuOffer
{
    // Kode produk Omnisaku boleh memuat tanda hubung. Angka terakhir adalah nomor paket.
    public const SKU = '[A-Z0-9][A-Z0-9-]*-[1-9][0-9]*';

    /** Kategori yang sudah ada dipakai ulang, supaya alamat halaman katalog tidak berganti. */
    public const CATEGORIES = [
        'Games' => 'game', 'Voucher' => 'voucher', 'Aktivasi Voucher' => 'voucher', 'Pulsa' => 'pulsa', 'Pulsa Transfer' => 'pulsa', 'Pulsa Internasional' => 'pulsa',
        'Paket SMS & Telpon' => 'pulsa', 'Masa Aktif' => 'pulsa', 'Data' => 'data', 'PLN' => 'ppob', 'Aktivasi Perdana' => 'ppob',
        'TV' => 'streaming', 'Produk Digital' => 'digital', 'Sosial Media' => 'social',
    ];

    /** Satu layanan yang ditulis berbeda di Omnisaku. Tanpa ini tarif dan pilihan wilayahnya terpecah. */
    private const BRANDS = [
        'magic chess: go go' => 'Magic Chess', 'zenless zone zero (zzz)' => 'Zenless Zone Zero', 'smart' => 'Smartfren',
        'psn' => 'PlayStation', 'steam wallet code' => 'Steam Wallet', 'pb zepetto' => 'Point Blank', 'garena shell' => 'Garena',
        'google play us region' => 'Google Play US Region',
    ];

    /** Salah ketik yang memang ada di daftar pemasok. */
    private const TYPOS = [
        'Aktivasai ' => 'Aktivasi ', 'PerdanaTelkomsel' => 'Perdana Telkomsel', 'Diamondss' => 'Diamonds',
        'Startlight' => 'Starlight', 'Montly' => 'Monthly',
    ];

    /** Null berarti baris melanggar kontrak, jadi seluruh katalog ditolak dan harga terakhir dipertahankan. */
    public static function from(array $item): ?array
    {
        $type = $item['type'] ?? null;
        if ($type === 'sosmed') {
            return SocialOffer::from($item);
        }
        $cost = $item['unit_cost_idr'] ?? null;
        $stock = $item['stock'] ?? null;
        $region = $item['region'] ?? null;
        $version = $item['input_version'] ?? null;
        // Barang yang berasal dari pemasok lain atau dari SakuStok tidak boleh berputar kembali.
        if (! in_array($type, ['game', 'ppob', 'digital'], true) || ($item['origin'] ?? null) !== 'omnisaku' || ($item['price_unit'] ?? null) !== 'per_order'
            || ! is_int($item['variant_id'] ?? null) || $item['variant_id'] < 1 || ! is_int($cost) || $cost < 1
            || ! is_string($item['sku'] ?? null) || strlen($item['sku']) > 32 || ! preg_match('/\A'.self::SKU.'\z/', $item['sku'])
            || ! is_bool($item['available'] ?? null) || ($stock !== null && (! is_int($stock) || $stock < 0))
            || ! is_string($item['product'] ?? null) || ! is_string($item['name'] ?? null) || ! is_string($item['category'] ?? null)
            || ($region !== null && (! is_string($region) || ! preg_match('/\A[a-z]{2,8}\z/', $region)))
            || ($version !== null && (! is_string($version) || ! preg_match('/\A[0-9a-f]{64}\z/', $version)))
            || ! is_array($item['fields'] ?? null)) {
            return null;
        }
        $brand = self::brand($item['product'], $type, $region);
        [$market, $name] = self::package($item['name'], $type, $region);
        $category = self::category($item['category'], $name);
        $input = self::input($item, $brand, $category);

        return [
            'buyer_sku_code' => $item['variant_id'].':'.$item['sku'], 'product_name' => $name, 'brand' => $brand,
            'category' => $category ?? $item['category'], 'seller_name' => SupplierRegistry::LABELS[SupplierRegistry::OMNISAKU], 'price' => $cost,
            // Paket yang isian atau wilayahnya belum pasti tidak pernah dijual otomatis.
            'buyer_product_status' => $category !== null && $input !== null, 'seller_product_status' => $item['available'],
            'unlimited_stock' => $stock === null, 'stock' => $stock ?? 0,
            // region dikirim kembali persis seperti katalog. market adalah wilayah yang dilihat pembeli.
            'terms' => ['type' => $type, 'region' => $region, 'market' => $market, 'input_version' => $version,
                'nickname' => ($item['nickname_check'] ?? null) === true, 'input' => $input,
                ...array_filter(['nominal' => $type === 'game' ? self::nominal($item['nominal'] ?? null, $name, $brand) : null])],
        ];
    }

    /** Kolom produk yang mengikuti kontrak pemasok. Nama, merek dan harga jual tetap milik SakuStok. */
    public static function attributes(array $terms): array
    {
        return [...$terms['input'], 'region' => $terms['market'], 'nominal' => $terms['nominal'] ?? null];
    }

    /** Rincian nominal hanya untuk tampilan, jadi bentuk yang keliru diabaikan tanpa menahan harga dan status paketnya. */
    private static function nominal(mixed $nominal, string $name, string $brand): ?array
    {
        $amount = fn (string $key, int $least) => is_int($nominal[$key] ?? null) && $nominal[$key] >= $least && $nominal[$key] <= 9_999_999_999;
        $valid = is_array($nominal) && $amount('total', 1) && $amount('base', 1) && $amount('bonus', 0)
            && is_string($nominal['unit'] ?? null) && in_array($nominal['source'] ?? null, ['name', 'equivalent'], true);

        return GamePackage::read($name, $brand, $valid ? $nominal : null)->nominal();
    }

    private static function brand(string $product, string $type, ?string $region): string
    {
        $brand = Str::squish($product);
        if ($type === 'ppob') {
            $brand = (string) preg_replace('/\A(?:Paket Data|Paket Lainnya|Telepon dan SMS|Pulsa Internasional|Pulsa Transfer|Pulsa|Token)\s+(?=\S)/iu', '', $brand);
        }
        if ($type === 'game') {
            $brand = (string) preg_replace('/\AVoucher\s+(?=\S)/iu', '', $brand);
            $brand = $region === null ? $brand : GameRegion::strip($brand);
            $brand = $region === 'global' ? (string) preg_replace('/(?<=\S)\s+Global\z/iu', '', $brand) : $brand;
        }

        return self::BRANDS[mb_strtolower($brand)] ?? $brand;
    }

    /** @return array{0: ?string, 1: string} wilayah untuk pembeli dan nama paket tanpa label wilayah */
    private static function package(string $name, string $type, ?string $region): array
    {
        $name = self::tidy($name);
        if ($type !== 'game') {
            return [null, $name];
        }
        $name = $region === null ? $name : GameRegion::strip($name);
        [$written, $rest] = GameRegion::prefix($name);
        // Sebagian paket regional hanya menulis wilayahnya di nama. "Global Pass" tetap nama paket, bukan wilayah.
        $regional = $written !== null && ($written === $region || ($region === null && preg_match('/\A\d/', $rest) === 1));

        return $regional ? [$written, $rest] : [$region, $name];
    }

    /** "51+5" dan "51 + 5", atau "1GB" dan "1 GB", ditulis dengan satu cara supaya nominal yang sama terlihat sama. */
    private static function tidy(string $name): string
    {
        return (string) preg_replace(['/(?<=\d)\s*\+\s*(?=\d|Bonus\b)/iu', '/(?<=\d)Hr\b/u', '/(?<=\d)(?=(?:GB|MB|Hari)(?:[\s\/),]|\z))/u'],
            [' + ', ' Hari', ' '], strtr(Str::squish($name), self::TYPOS));
    }

    private static function category(string $category, string $name): ?string
    {
        return match ($category) {
            'topup-game' => 'Games',
            'voucher-game', 'voucher-digital' => 'Voucher',
            'pulsa-reguler' => 'Pulsa',
            'pulsa-transfer' => 'Pulsa Transfer',
            'pulsa-internasional' => 'Pulsa Internasional',
            'paket-internet' => 'Data',
            'paket-telepon' => 'Paket SMS & Telpon',
            'token-pln' => 'PLN',
            'streaming-tv' => 'TV',
            'digital' => 'Produk Digital',
            // Omnisaku mengumpulkan empat layanan operator dalam satu kelompok.
            'paket-lainnya', 'voucher-operator' => match (true) {
                preg_match('/\Aaktivasi perdana\b/iu', $name) === 1 => 'Aktivasi Perdana',
                preg_match('/\Aaktivasi voucher\b/iu', $name) === 1 => 'Aktivasi Voucher',
                preg_match('/\b(?:tambah masa|masa aktif)\b/iu', $name) === 1 => 'Masa Aktif',
                default => 'Voucher',
            },
            default => null,
        };
    }

    /** @return array{needs_zone: bool, input_profile: string, zone_profile: ?string, zone_label: ?string}|null */
    private static function input(array $item, string $brand, ?string $category): ?array
    {
        // Diamond terkunci pada wilayah akun. Tanpa wilayah yang pasti pembeli dapat menerima paket yang salah.
        if ($category === null || ($category === 'Games' && GameRegion::applies($brand) && $item['region'] === null)) {
            return null;
        }
        $fields = [];
        foreach ($item['fields'] as $field) {
            $name = is_array($field) ? ($field['name'] ?? null) : null;
            if (! in_array($name, ['target', 'target_zone'], true) || ($field['required'] ?? null) !== true
                || ($field['options'] ?? null) !== null || ! is_string($field['label'] ?? null)) {
                return null;
            }
            $fields[$name] = $field;
        }
        if (! isset($fields['target'])) {
            return null;
        }
        if ($item['type'] === 'digital') {
            return ProductInputProfile::forSupplier(SupplierRegistry::OMNISAKU, $brand);
        }

        return ProductInputProfile::forFields($category === 'Games' ? $brand : '', $fields['target'], $fields['target_zone'] ?? null);
    }
}
