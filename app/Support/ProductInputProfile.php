<?php

namespace App\Support;

use App\Models\Product;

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
            'pattern' => '[A-Za-z0-9][A-Za-z0-9._-]{2,31}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: player_123',
        ],
        'riot_id' => [
            'label' => 'Riot ID (Nama#TAG)',
            'regex' => '/\A[A-Za-z0-9][A-Za-z0-9._-]{1,15}#[A-Za-z0-9]{2,8}\z/',
            'pattern' => '[A-Za-z0-9][A-Za-z0-9._-]{1,15}#[A-Za-z0-9]{2,8}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: NamaPlayer#TAG1',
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
            'pattern' => '[A-Za-z0-9][A-Za-z0-9_-]{0,19}',
            'inputmode' => 'text',
            'placeholder' => 'Contoh: os_asia atau 1001',
        ],
    ];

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
        $brandRule = $categoryType === 'game' ? self::matchBrand((string) $product->brand) : null;
        $destinationKey = self::validDestinationKey($product->input_profile)
            ?? self::validDestinationKey($brandRule['input_profile'] ?? null)
            ?? ($categoryType === 'game' || $categoryType === null ? 'alphanumeric' : 'numeric');
        $zoneKey = self::validZoneKey($product->zone_profile)
            ?? self::validZoneKey($brandRule['zone_profile'] ?? null)
            ?? 'server';
        $zoneLabel = filled($product->zone_label)
            ? (string) $product->zone_label
            : (string) ($brandRule['zone_label'] ?? 'Zone ID');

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
