<?php

namespace App\Support;

use App\Services\H2hPricing;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Akun Mobile Legends dan Magic Chess terkunci pada satu wilayah, tetapi sebagian pemasok mencampur paket semua
 * wilayah dalam satu merek. Gim lain memakai wilayah hanya bila katalog pemasok menyatakannya. Wilayah disimpan
 * terpisah karena nama merek juga menjadi kunci tarif, format tujuan, dan cek nama pemain.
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
        'mena' => 'Timur Tengah', 'sea' => 'Asia Tenggara', 'asia' => 'Asia', 'naeu' => 'Amerika Utara dan Eropa',
        self::UNKNOWN => 'Wilayah lain',
    ];

    private const BRANDS = ['mobile legends', 'magic chess', 'magic chess go go', 'magic chess: go go'];

    private const WORDS = [
        'indonesia' => 'id', 'malaysia' => 'my', 'singapore' => 'sg', 'singapura' => 'sg', 'philippines' => 'ph', 'filipina' => 'ph',
        'thailand' => 'th', 'global' => 'global', 'brazil' => 'br', 'brasil' => 'br', 'russia' => 'ru', 'rusia' => 'ru', 'turkey' => 'tr',
        'turki' => 'tr', 'vietnam' => 'vn', 'cambodia' => 'kh', 'myanmar' => 'mm', 'taiwan' => 'tw', 'japan' => 'jp', 'korea' => 'kr',
        'india' => 'in', 'bangladesh' => 'bd', 'pakistan' => 'pk', 'china' => 'cn', 'europe' => 'eu', 'latin america' => 'latam', 'latam' => 'latam', 'mena' => 'mena',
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

    public static function label(?string $region, ?string $brand = null): string
    {
        // Tanpa label wilayah, paket gim lain adalah paket reguler. Pada dua gim di atas artinya wilayahnya belum pasti.
        if (($region ?? self::UNKNOWN) === self::UNKNOWN && $brand !== null && ! self::applies($brand)) {
            return 'Reguler';
        }

        return self::LABELS[$region ?? self::UNKNOWN] ?? mb_strtoupper((string) $region);
    }

    /**
     * Jumlah produk per wilayah dalam urutan LABELS, Indonesia lebih dahulu. Kosong bila tidak ada pilihan wilayah.
     *
     * @return array<string, int>
     */
    public static function totals(Builder $products, string $brand): array
    {
        $totals = $products->reorder()->select('p.region', DB::raw('COUNT(*) AS total'))->groupBy('p.region')->get()
            ->mapWithKeys(fn ($row) => [$row->region ?? self::UNKNOWN => (int) $row->total])->all();

        $regions = array_replace(array_intersect_key(self::LABELS, $totals), $totals);
        if (self::applies($brand)) {
            return $regions;
        }

        // Paket reguler paling umum dibeli, jadi menjadi pilihan pertama.
        return count($regions) < 2 ? [] : array_replace(array_intersect_key($regions, [self::UNKNOWN => 0]), $regions);
    }

    /** Satu kueri untuk semua kartu. Produk reguler tidak boleh terhitung sebagai paket Indonesia. */
    public static function cards(Builder $query, array $columns, bool $split = true): Collection
    {
        $region = $split ? "CASE WHEN c.type = 'game' THEN p.region ELSE NULL END" : 'NULL';
        $rows = $query->groupBy(...$columns)
            ->when($split, fn ($query) => $query->groupByRaw($region))
            ->select($columns)->selectRaw($region.' as region, COUNT(*) AS total')->get();
        if (! $split) {
            return $rows;
        }

        $groups = $rows->groupBy(fn ($row) => ($row->slug ?? $row->type).':'.$row->brand);
        $cards = [];
        foreach ($groups as $group) {
            $first = $group->first();
            if ($group->count() === 1) {
                $first->region = null;
                $cards[] = $first;

                continue;
            }
            $byCode = $group->keyBy(fn ($row) => $row->region ?? self::UNKNOWN);
            $order = self::applies($first->brand) ? self::LABELS : [self::UNKNOWN => 'Reguler', ...self::LABELS];
            foreach (array_keys($order + $byCode->all()) as $code) {
                if ($row = $byCode->get($code)) {
                    $row->region = $code;
                    $cards[] = $row;
                }
            }
        }

        return collect($cards);
    }

    /** Buang label wilayah yang sudah tampil sebagai pilihan atau lencana tersendiri. */
    public static function strip(string $name): string
    {
        $words = implode('|', [...array_keys(self::WORDS), ...self::CODES, 'SEA', 'Asia']);

        return trim((string) preg_replace('/\s*[(\[]\s*(?:'.$words.')\s*[)\]]\s*/iu', ' ', $name));
    }

    /**
     * Wilayah yang ditulis di awal nama paket, misalnya "Latin America 100 Diamond", dan sisa namanya.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function prefix(string $name): array
    {
        return preg_match('/\A('.implode('|', array_keys(self::WORDS)).')\s+(\S.*)\z/iu', $name, $match) === 1
            ? [self::WORDS[mb_strtolower($match[1])], $match[2]] : [null, $name];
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
