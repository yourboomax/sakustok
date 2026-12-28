<?php

namespace App\Services\Suppliers;

use App\Services\H2hPricing;
use App\Support\SocialInput;
use App\Support\SocialService;

/**
 * Menerjemahkan satu paket sosial media Omnisaku menjadi baris siap jual. Modalnya per 1.000 dan diteruskan apa adanya.
 *
 * Paket yang syaratnya tidak pasti, menyesatkan pihak lain, atau tidak dapat dipesan lewat API ditahan dengan alasannya.
 */
final class SocialOffer
{
    public const REASONS = [
        'platform' => 'platform belum dikenal', 'input' => 'isian belum dikenal', 'quantity' => 'rentang jumlah tidak valid', 'price' => 'harga di luar batas',
        'review' => 'ulasan atau rating buatan', 'instruction' => 'petunjuk wajibnya tidak tersedia', 'prohibited' => 'layanan yang tidak dijual', 'identity' => 'memuat kontak atau identitas pemasok',
    ];

    /** Merugikan akun atau orang lain, atau dilarang syarat merchant dan hukum. Pesan massal, data dan akun juga tidak dijual. */
    private const PROHIBITED = '/\b(?:dis\s?likes?|down\s?votes?|angry|marah|sad|sedih|negati(?:ve|f)|reports?|lapor(?:an|kan)?|unlikes?|ban|takedown)\b|[👎😡😠🤬😢😭😞😔☹]'
        .'|crypto|kripto|bitcoin|binance|coinmarketcap|coingec?ko|opensea|\bnft|\bweb3\b|\bdefi\b|only\s?fans|fansly|\badult\b|\bporn|\bnsfw\b|\bxxx\b|🔞|gambling|\bcasino|\bbetting\b|\bjudi\b|\btogel\b'
        .'|\bfake\s+(?:chat|dm)|\bmass\s+(?:dm|message|publication)|\bscrap(?:e|er|ing)\b|\bdiscord\s*-?\s*token|\breferral\s+code|\bpolitic/iu';

    /** Nama paket tampil ke pembeli, jadi kontak dan identitas pemasok tidak boleh ikut. */
    private const IDENTITY = '~https?://|www\.|\bwa\.me|\bt\.me/|(?:\+62|\b08)\d{8,}|omnisaku|digiflazz|vip\s*payment|buzzer\s*panel|\bsmm\b~iu';

    /** Petunjuk ini ada di deskripsi pemasok yang tidak ikut di katalog, atau meminta konfirmasi di luar pesanan. */
    private const INSTRUCTION = '/read\s*(?:the\s*)?(?:desc|note)|baca\s*desk|check\s*(?:the\s*)?desc|\bimportant\b|\bwajib\b|konfirmasi|\btickets?\b|\btest(?:ing|\s*server)?\b|\buji\b|\bdummy\b/iu';

    /**
     * Null berarti baris melanggar kontrak, jadi seluruh katalog ditolak dan harga terakhir dipertahankan.
     */
    public static function from(array $item): ?array
    {
        $cost = $item['unit_cost_idr'] ?? null;
        $version = $item['input_version'] ?? null;
        $stock = $item['stock'] ?? null;
        [$min, $max] = [$item['min_qty'] ?? null, $item['max_qty'] ?? null];
        if (($item['type'] ?? null) !== 'sosmed' || ($item['origin'] ?? null) !== 'omnisaku' || ($item['price_unit'] ?? null) !== 'per_1000'
            || ! is_int($item['variant_id'] ?? null) || $item['variant_id'] < 1 || ! is_int($cost) || $cost < 1
            || ! is_string($item['sku'] ?? null) || strlen($item['sku']) > 32 || ! preg_match('/\A'.OmnisakuOffer::SKU.'\z/', $item['sku'])
            || ! is_bool($item['available'] ?? null) || ($stock !== null && (! is_int($stock) || $stock < 0)) || ($min !== null && ! is_int($min)) || ($max !== null && ! is_int($max))
            || ! is_string($item['product'] ?? null) || ! is_string($item['name'] ?? null) || ! is_string($item['category'] ?? null)
            || ! array_key_exists('input_version', $item) || ! array_key_exists('region', $item) || $item['region'] !== null
            || ($version !== null && (! is_string($version) || ! preg_match('/\A[0-9a-f]{64}\z/', $version))) || ! is_array($item['fields'] ?? null)) {
            return null;
        }
        $extra = self::extra($item['fields']);
        $text = SocialService::describe($item['category'], $item['product'], $item['name']);
        $raw = $item['product'].' | '.$item['name'];
        $plain = SocialService::plain((string) preg_replace('/[\p{Cf}\p{Mn}]/u', '', $raw));
        $hidden = preg_replace('/[^a-z]/', '', strtolower($plain));

        $held = match (true) {
            ! isset(SocialService::PLATFORMS[$item['category']]) => 'platform',
            $extra === false || ($item['input_kind'] ?? null) !== 'text' || ($item['nickname_check'] ?? null) !== false
                || $stock !== null || $version === null => 'input',
            $min === null || $max === null || $min < 1 || $max < $min || $max > SocialInput::MAX_QUANTITY => 'quantity',
            $cost > H2hPricing::MAX_PRICE || H2hPricing::line($cost, $min) > H2hPricing::MAX_PRICE => 'price',
            $text['type'] === null || preg_match('/\b(?:ratings?|ulasan|testimoni|reviews?|5 stars?)\b/iu', $plain) => 'review',
            ! filled($text['name']) || preg_match('~\b(?:dummy|demo|login|password|otp)\b~iu', $plain) => 'prohibited',
            preg_match('/omnisaku|digiflazz|vipp?ayment|buzzerpanel|sakustok/', $hidden)
                || preg_match('~@\w|\b(?:hubungi|kontak|contact|reseller)\b~iu', $plain) => 'identity',
            // Emoji diperiksa pada nama asli karena sudah dibuang dari nama bersih.
            preg_match(self::PROHIBITED, $plain) === 1 || preg_match(self::PROHIBITED, $raw) === 1 => 'prohibited',
            preg_match(self::INSTRUCTION, $plain) === 1 => 'instruction',
            preg_match(self::IDENTITY, $plain) === 1 => 'identity',
            default => null,
        };
        $input = ['needs_zone' => false, 'input_profile' => 'social', 'zone_profile' => null, 'zone_label' => null,
            'service' => $text['type'], 'min_qty' => $min, 'max_qty' => $max, 'extra_input' => $extra];

        return [
            'buyer_sku_code' => $item['variant_id'].':'.$item['sku'], 'product_name' => $held ? 'Paket ditahan: '.self::REASONS[$held] : $text['name'],
            'brand' => SocialService::PLATFORMS[$item['category']] ?? 'Platform lain', 'category' => 'Sosial Media',
            'seller_name' => SupplierRegistry::LABELS[SupplierRegistry::OMNISAKU], 'price' => $cost,
            'buyer_product_status' => $held === null, 'seller_product_status' => $item['available'], 'unlimited_stock' => true, 'stock' => 0,
            'terms' => ['type' => 'sosmed', 'region' => null, 'market' => null, 'input_version' => $version, 'nickname' => false,
                'input' => $held ? null : $input, 'held' => $held],
        ];
    }

    /** @return string|false|null null bila tidak ada isian tambahan, false bila isiannya belum dikenal */
    private static function extra(array $fields): string|false|null
    {
        $known = [];
        foreach ($fields as $field) {
            $name = is_array($field) ? ($field['name'] ?? null) : null;
            if (! in_array($name, ['target', 'quantity', 'extra_data'], true) || isset($known[$name]) || ($field['required'] ?? null) !== true
                || ($field['options'] ?? null) !== null || ! is_string($field['label'] ?? null)) {
                return false;
            }
            $known[$name] = $field;
        }
        if (! isset($known['target'], $known['quantity']) || ($known['target']['pattern'] ?? null) !== null || ($known['quantity']['pattern'] ?? null) !== '^[0-9]+$'
            || ($known['extra_data']['pattern'] ?? null) !== null) {
            return false;
        }
        $extra = $known['extra_data']['label'] ?? null;

        return $extra === null || isset(SocialInput::FIELDS[$extra]) ? $extra : false;
    }
}
