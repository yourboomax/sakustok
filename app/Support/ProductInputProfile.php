<?php

namespace App\Support;

use App\Models\Product;
use App\Services\Suppliers\SupplierRegistry;

final class ProductInputProfile
{
    public const DESTINATION_PROFILES = [
        'numeric' => [
            'label' => 'Angka saja',
            'regex' => '/\A[0-9]{3,32}\z/',
            'pattern' => '[0-9]{3,32}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 081234567890',
        ],
        'alphanumeric' => [
            'label' => 'Alfanumerik (huruf, angka, _, ., -)',
            'regex' => '/\A[A-Za-z0-9][A-Za-z0-9._-]{2,31}\z/',
            'pattern' => '[A-Za-z0-9][A-Za-z0-9._\\-]{2,31}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: player_123',
        ],
        'riot_id' => [
            'label' => 'Riot ID (Nama#TAG)',
            'regex' => '/\A[A-Za-z0-9][A-Za-z0-9._-]{1,15}#[A-Za-z0-9]{2,8}\z/',
            'pattern' => '[A-Za-z0-9][A-Za-z0-9._\\-]{1,15}#[A-Za-z0-9]{2,8}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: NamaPlayer#TAG1',
        ],
        'player' => [
            'label' => 'ID pemain (huruf, angka, #, _, ., -)',
            'regex' => '/\A[A-Za-z0-9#._-]{2,64}\z/',
            'pattern' => '[A-Za-z0-9#._\\-]{2,64}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: 123456789',
        ],
        'mobile' => [
            'label' => 'Nomor HP Indonesia',
            'field' => 'Nomor HP',
            'regex' => '/\A08[1-9][0-9]{7,10}\z/',
            'pattern' => '08[1-9][0-9]{7,10}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 081234567890',
        ],
        'whatsapp' => [
            'label' => 'Nomor WhatsApp',
            'field' => 'Nomor WhatsApp',
            'regex' => '/\A08[1-9][0-9]{7,10}\z/',
            'pattern' => '08[1-9][0-9]{7,10}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 081234567890',
        ],
        'customer' => [
            'label' => 'Nomor pelanggan atau nomor HP',
            'field' => 'Nomor pelanggan atau nomor HP',
            'regex' => '/\A[0-9]{6,20}\z/',
            'pattern' => '[0-9]{6,20}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 081234567890',
        ],
        'mobile_my' => [
            'label' => 'Nomor HP Malaysia',
            'field' => 'Nomor HP Malaysia',
            'regex' => '/\A601[0-9]{8,9}\z/',
            'pattern' => '601[0-9]{8,9}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 60123456789',
        ],
        'mobile_th' => [
            'label' => 'Nomor HP Thailand',
            'field' => 'Nomor HP Thailand',
            'regex' => '/\A66[689][0-9]{8}\z/',
            'pattern' => '66[689][0-9]{8}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 66812345678',
        ],
        'mobile_ph' => [
            'label' => 'Nomor HP Filipina',
            'field' => 'Nomor HP Filipina',
            'regex' => '/\A639[0-9]{9}\z/',
            'pattern' => '639[0-9]{9}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 639171234567',
        ],
        'mobile_sg' => [
            'label' => 'Nomor HP Singapura',
            'field' => 'Nomor HP Singapura',
            'regex' => '/\A65[89][0-9]{7}\z/',
            'pattern' => '65[89][0-9]{7}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 6581234567',
        ],
        'username' => [
            'label' => 'Username akun (boleh diawali @)',
            'field' => 'Username akun',
            'regex' => '/\A@?[A-Za-z0-9._-]{2,64}\z/',
            'pattern' => '@?[A-Za-z0-9._\\-]{2,64}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: @pemain_roblox',
        ],
        'buyer' => [
            'label' => 'Email atau nama pembeli',
            'field' => 'Email atau nama pembeli',
            'regex' => '/\A[\p{L}\p{N}][\p{L}\p{N}@._+\' -]{1,99}\z/u',
            'pattern' => '[\\p{L}\\p{N}][\\p{L}\\p{N}@._+\' \\-]{1,99}',
            'inputmode' => 'email',
            'placeholder' => 'Contoh: nama@email.com',
        ],
        'social' => [
            'label' => 'Tautan atau username',
            'field' => 'Tautan atau username tujuan',
            // Panjangnya mengikuti kolom tujuan pesanan. Tanda yang tidak pernah ada di tautan biasa ditolak.
            'regex' => '/\A[^\s<>"\'`\\\\|{}\p{C}]{2,191}\z/u',
            'pattern' => '[^\\s<>"\'`\\\\\\|\\{\\}]{2,191}',
            'inputmode' => 'url',
            'placeholder' => 'Contoh: https://instagram.com/p/… atau username',
        ],
    ];

    public const ZONE_PROFILES = [
        'numeric' => [
            'label' => 'Zone angka',
            'regex' => '/\A[0-9]{1,12}\z/',
            'pattern' => '[0-9]{1,12}',
            'inputmode' => 'numeric',
            'placeholder' => 'Contoh: 1234',
        ],
        'server' => [
            'label' => 'Server ID (huruf, angka, _, -)',
            'regex' => '/\A[A-Za-z0-9][A-Za-z0-9_-]{0,19}\z/',
            'pattern' => '[A-Za-z0-9][A-Za-z0-9_\\-]{0,19}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: os_asia atau 1001',
        ],
        'game_zone' => [
            'label' => 'Zona atau server (huruf, angka, _, ., -)',
            'regex' => '/\A[A-Za-z0-9._-]{1,32}\z/',
            'pattern' => '[A-Za-z0-9._\\-]{1,32}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: 1234',
        ],
        'full_name' => [
            'label' => 'Nama lengkap atau display name',
            'regex' => '/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,49}\z/',
            'pattern' => '[A-Za-z0-9][A-Za-z0-9 ._\\-]{0,49}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: Budi Santoso',
        ],
    ];

    /** Pola pemasok dan format SakuStok yang seluruh nilainya pasti diterima pola itu. */
    private const DESTINATION_PATTERNS = [
        '^[A-Za-z0-9#._\-]{2,64}$' => 'player', '^@?[A-Za-z0-9._\-]{2,64}$' => 'username', '^[0-9]{6,20}$' => 'customer',
        '^08[1-9][0-9]{7,10}$' => 'mobile', '^601[0-9]{8,9}$' => 'mobile_my', '^66[689][0-9]{8}$' => 'mobile_th',
        '^639[0-9]{9}$' => 'mobile_ph', '^65[89][0-9]{7}$' => 'mobile_sg',
    ];

    private const ZONE_PATTERNS = ['^[A-Za-z0-9._\-]{1,32}$' => 'game_zone', '^[A-Za-z0-9 ._\-]{1,50}$' => 'full_name'];

    /**
     * Format tujuan dari katalog pemasok. Gim yang sudah punya aturan sendiri memakai aturan yang lebih ketat.
     * Null berarti polanya belum dikenal, jadi pemanggil menahan produknya.
     *
     * @param  array{label: string, pattern?: ?string}  $target
     * @param  array{label: string, pattern?: ?string}|null  $zone
     * @return array{needs_zone: bool, input_profile: string, zone_profile: ?string, zone_label: ?string}|null
     */
    public static function forFields(string $game, array $target, ?array $zone): ?array
    {
        $destination = self::DESTINATION_PATTERNS[$target['pattern'] ?? ''] ?? null;
        $zoneProfile = self::ZONE_PATTERNS[$zone['pattern'] ?? ''] ?? null;
        if ($destination === null || ($zone !== null && $zoneProfile === null)) {
            return null;
        }
        $rule = $destination === 'player' ? self::forOffer($game, 'game') : null;
        if ($rule !== null && $rule['curated'] && $rule['needs_zone'] === ($zone !== null) && $zoneProfile !== 'full_name') {
            return array_diff_key($rule, ['curated' => true]);
        }

        return [
            'needs_zone' => $zone !== null,
            // Kode voucher gim dikirim ke nomor ini, walaupun polanya sama dengan ID pemain.
            'input_profile' => $destination === 'player' && $target['label'] === 'Nomor WhatsApp' ? 'whatsapp' : $destination,
            'zone_profile' => $zoneProfile,
            'zone_label' => $zone === null ? null : ($zone['label'] === 'Nama Lengkap' ? 'Nama lengkap' : mb_substr($zone['label'], 0, 40)),
        ];
    }

    /**
     * Tentukan aturan input dan status kurasi dari brand dan tipe kategori saat impor katalog.
     * Aturan brand game hanya berlaku untuk kategori 'game' dengan exact match + alias eksplisit.
     * Produk/kategori yang belum memiliki aturan jelas akan dikunci nonaktif untuk kurasi admin.
     *
     * @return array{curated: bool, needs_zone: bool, input_profile: ?string, zone_profile: ?string, zone_label: ?string}
     */
    public static function forOffer(string $brand, ?string $categoryType): array
    {
        if ($categoryType === 'game') {
            $brandRule = self::matchBrand($brand);
            if ($brandRule !== null) {
                return [
                    'curated' => true,
                    'needs_zone' => (bool) ($brandRule['needs_zone'] ?? false),
                    'input_profile' => self::validDestinationKey($brandRule['input_profile'] ?? null) ?? 'numeric',
                    'zone_profile' => ($brandRule['needs_zone'] ?? false)
                        ? (self::validZoneKey($brandRule['zone_profile'] ?? null) ?? 'server')
                        : null,
                    'zone_label' => ($brandRule['needs_zone'] ?? false)
                        ? ($brandRule['zone_label'] ?? 'Zone / Server ID')
                        : null,
                ];
            }
        }

        // Harga jual produk digital ditentukan admin, jadi tidak pernah langsung aktif.
        if ($categoryType === 'digital') {
            return ['curated' => false, ...self::forSupplier(SupplierRegistry::OMNISAKU, $brand)];
        }

        $autoCategories = config('h2h.catalog_input_rules.auto_active_categories', ['pulsa', 'data', 'ppob']);
        if ($categoryType !== null && in_array($categoryType, $autoCategories, true)) {
            return [
                'curated' => true,
                'needs_zone' => false,
                'input_profile' => 'numeric',
                'zone_profile' => null,
                'zone_label' => null,
            ];
        }

        return [
            'curated' => false,
            'needs_zone' => false,
            'input_profile' => null,
            'zone_profile' => null,
            'zone_label' => null,
        ];
    }

    /**
     * Format yang sudah pasti dari pemasok pelengkap. Null berarti admin memilihnya di halaman produk.
     *
     * @return array{needs_zone: bool, input_profile: string, zone_profile: ?string, zone_label: ?string}|null
     */
    public static function forSupplier(string $source, string $brand): ?array
    {
        return match (true) {
            $source === SupplierRegistry::OMNISAKU => ['needs_zone' => false, 'input_profile' => 'buyer', 'zone_profile' => null, 'zone_label' => null],
            // VIP meminta username dan nama tampilan sebagai dua isian terpisah.
            $source === SupplierRegistry::VIP && preg_match('/via\s*user\s*name/i', $brand) === 1 => ['needs_zone' => true,
                'input_profile' => 'username', 'zone_profile' => 'full_name', 'zone_label' => 'Nama lengkap'],
            default => null,
        };
    }

    /**
     * Resolusi aturan validasi akhir untuk satu produk (atau fallback aman bila SKU belum ada).
     *
     * @return array{
     *   input_profile: string,
     *   destination: array{label: string, regex: string, pattern: string, inputmode: string, placeholder: string},
     *   zone_profile: string,
     *   zone: array{label: string, regex: string, pattern: string, inputmode: string, placeholder: string},
     *   zone_label: string
     * }
     */
    public static function forProduct(?Product $product): array
    {
        if ($product === null) {
            return self::build('alphanumeric', 'server', 'Zone / Server ID');
        }

        // Hindari lazy-loading tersembunyi bila caller belum memuat relasi category.
        $categoryType = $product->relationLoaded('category') ? $product->getRelation('category')?->type : null;

        return self::resolve($categoryType, $product->brand, $product->input_profile, $product->zone_profile, $product->zone_label);
    }

    /** Katalog memakai baris datar, tetapi petunjuknya harus mengikuti validasi pesanan yang sama. */
    public static function resolve(?string $categoryType, ?string $brand, ?string $input, ?string $zone, ?string $label): array
    {
        $brandRule = $categoryType === 'game' ? self::matchBrand((string) $brand) : null;
        $destinationKey = self::validDestinationKey($input)
            ?? self::validDestinationKey($brandRule['input_profile'] ?? null)
            ?? ($categoryType === 'game' || $categoryType === null ? 'alphanumeric' : 'numeric');
        $zoneKey = self::validZoneKey($zone)
            ?? self::validZoneKey($brandRule['zone_profile'] ?? null)
            ?? 'server';
        $zoneLabel = filled($label) ? $label : (string) ($brandRule['zone_label'] ?? 'Zone ID');

        return self::build($destinationKey, $zoneKey, $zoneLabel);
    }

    public static function destinationOptions(): array
    {
        return array_map(fn (array $item) => $item['label'], self::DESTINATION_PROFILES);
    }

    public static function zoneOptions(): array
    {
        return array_map(fn (array $item) => $item['label'], self::ZONE_PROFILES);
    }

    private static function build(string $destinationKey, string $zoneKey, string $zoneLabel): array
    {
        return [
            'input_profile' => $destinationKey,
            'destination' => self::DESTINATION_PROFILES[$destinationKey],
            'zone_profile' => $zoneKey,
            'zone' => self::ZONE_PROFILES[$zoneKey],
            'zone_label' => $zoneLabel,
        ];
    }

    private static function normalizeBrand(string $brand): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $brand) ?? $brand));
    }

    private static function matchBrand(string $brand): ?array
    {
        $normalized = self::normalizeBrand($brand);
        if ($normalized === '') {
            return null;
        }
        $rules = config('h2h.catalog_input_rules.brands', []);
        foreach ($rules as $name => $rule) {
            if ($normalized === self::normalizeBrand((string) $name)) {
                return $rule;
            }
            foreach ($rule['aliases'] ?? [] as $alias) {
                if ($normalized === self::normalizeBrand((string) $alias)) {
                    return $rule;
                }
            }
        }

        return null;
    }

    private static function validDestinationKey(?string $key): ?string
    {
        return $key !== null && isset(self::DESTINATION_PROFILES[$key]) ? $key : null;
    }

    private static function validZoneKey(?string $key): ?string
    {
        return $key !== null && isset(self::ZONE_PROFILES[$key]) ? $key : null;
    }
}
