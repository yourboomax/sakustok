<?php

namespace App\Support;

use App\Services\H2hPricing;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Akun Mobile Legends dan Magic Chess terkunci pada satu wilayah, tetapi pemasok mencampur paket semua wilayah
 * dalam satu merek. Wilayah disimpan terpisah karena nama merek juga menjadi kunci tarif, format tujuan, dan
 * cek nama pemain.
 */
final class GameRegion
{
    /** Paket yang wilayahnya belum pasti tetap tampil, tetapi tidak disatukan dengan paket Indonesia. */
    public const UNKNOWN = 'lain';

    public const LABELS = [
        'id' => 'Indonesia', 'my' => 'Malaysia', 'sg' => 'Singapura', 'ph' => 'Filipina', 'th' => 'Thailand',
        'global' => 'Global', 'br' => 'Brasil', 'ru' => 'Rusia', 'tr' => 'Turki', 'vn' => 'Vietnam', 'kh' => 'Kamboja',
        'mm' => 'Myanmar', 'tw' => 'Taiwan', 'jp' => 'Jepang', 'kr' => 'Korea', 'in' => 'India', 'bd' => 'Bangladesh',
        'pk' => 'Pakistan', 'cn' => 'Tiongkok', 'us' => 'Amerika Serikat', 'eu' => 'Eropa', 'latam' => 'Amerika Latin',
        'mena' => 'Timur Tengah', self::UNKNOWN => 'Wilayah lain',
    ];

    private const BRANDS = ['mobile legends', 'magic chess', 'magic chess go go', 'magic chess: go go'];

    private const WORDS = [
        'indonesia' => 'id', 'malaysia' => 'my', 'singapore' => 'sg', 'singapura' => 'sg', 'philippines' => 'ph', 'filipina' => 'ph',
        'thailand' => 'th', 'global' => 'global', 'brazil' => 'br', 'brasil' => 'br', 'russia' => 'ru', 'rusia' => 'ru', 'turkey' => 'tr',
        'turki' => 'tr', 'vietnam' => 'vn', 'cambodia' => 'kh', 'myanmar' => 'mm', 'taiwan' => 'tw', 'japan' => 'jp', 'korea' => 'kr',
        'india' => 'in', 'bangladesh' => 'bd', 'pakistan' => 'pk', 'china' => 'cn', 'europe' => 'eu', 'latam' => 'latam', 'mena' => 'mena',
    ];

    /** Kode dua huruf hanya dibaca bila ditulis kapital, agar "in" atau "my" dalam kalimat tidak dianggap negara. */
    private const CODES = ['ID', 'MY', 'SG', 'PH', 'TH', 'BR', 'RU', 'TR', 'VN', 'KH', 'TW', 'JP', 'KR', 'BD', 'US', 'EU'];

    /** Digiflazz menolak akun Indonesia untuk kode ini walaupun namanya tidak menyebut wilayah. */
    private const UNCERTAIN_SKUS = ['mlweek'];

    public static function applies(?string $brand): bool
    {
        return in_array(H2hPricing::brand((string) $brand), self::BRANDS, true);
    }

    /** Null berarti gim tidak dipisah per wilayah atau wilayah paketnya belum pasti. */
    public static function detect(?string $brand, string $name, string $sku = ''): ?string
    {
        if (! self::applies($brand)) {
            return null;
        }
        $regions = self::markers($name);
        if ($regions !== []) {
            return count($regions) === 1 ? $regions[0] : null;
        }

        // Paket tanpa label adalah paket Indonesia. Modalnya sama dengan paket berlabel Indonesia pada nominal yang sama.
        return in_array(mb_strtolower($sku), self::UNCERTAIN_SKUS, true) || preg_match('/\bcek\b/iu', $name) === 1 ? null : 'id';
    }

    public static function label(?string $region): string
    {
        return self::LABELS[$region ?? self::UNKNOWN] ?? mb_strtoupper((string) $region);
    }

    /**
     * Jumlah produk per wilayah dalam urutan LABELS, Indonesia lebih dahulu.
     *
     * @return array<string, int>
     */
    public static function totals(Builder $products): array
    {
        $totals = $products->reorder()->select('p.region', DB::raw('COUNT(*) AS total'))->groupBy('p.region')->get()
            ->mapWithKeys(fn ($row) => [$row->region ?? self::UNKNOWN => (int) $row->total])->all();

        return array_replace(array_intersect_key(self::LABELS, $totals), $totals);
    }

    /** Buang label wilayah yang sudah tampil sebagai pilihan atau lencana tersendiri. */
    public static function strip(string $name): string
    {
        $words = implode('|', array_keys(self::WORDS));

        return trim((string) preg_replace('/\s*[(\[]\s*(?:'.$words.')\s*[)\]]\s*/iu', ' ', $name));
    }

    /** @return list<string> */
    private static function markers(string $name): array
    {
        preg_match_all('/\b('.implode('|', array_keys(self::WORDS)).')\b/u', mb_strtolower($name), $words);
        preg_match_all('/\b('.implode('|', self::CODES).')\b/u', $name, $codes);

        return array_values(array_unique([
            ...array_map(fn (string $word) => self::WORDS[$word], $words[1]),
            ...array_map(mb_strtolower(...), $codes[1]),
        ]));
    }
}
