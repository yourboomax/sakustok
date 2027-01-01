<?php

namespace App\Services;

use App\Support\GamePackage;
use App\Support\ServiceBrand;
use Illuminate\Database\Query\Builder;

/** Pencarian dan jenis paket yang sama untuk katalog publik, daftar harga dan halaman beli. */
final class VariantFilter
{
    public const KINDS = [
        'reguler' => 'Nominal reguler', 'bonus' => 'Nominal dengan bonus',
        'first' => 'Top up pertama', 'pass' => 'Pass, member & paket lain',
    ];

    private const ALIASES = [
        'mlbb' => 'mobile legends', 'ml' => 'mobile legends', 'ff' => 'free fire', 'mcgg' => 'magic chess', 'wdp' => 'weekly diamond pass',
    ];

    /** Penyaringan sebelum paginasi. Nominal seperti 86 sering hanya tertulis sebagai 78 + 8, jadi isi paket satu gim dibaca satu per satu. */
    public static function apply(Builder $query, ?string $brand, ?string $kind, ?string $search): void
    {
        $search = trim((string) $search);
        if ($kind === null && $search === '') {
            return;
        }
        if ($brand === null) {
            self::text($query, $search);

            return;
        }
        $ids = [];
        foreach (self::games($query)->cursor() as $row) {
            if (self::matches($row, $kind, $search)) {
                $ids[] = $row->id;
            }
        }
        // Satu layanan dapat menjual top up dan voucher sekaligus. Voucher tidak memiliki jenis paket.
        $query->where(fn (Builder $query) => $query->whereIntegerInRaw('p.id', $ids)
            ->when($kind === null, fn (Builder $query) => $query->orWhere(function (Builder $query) use ($search) {
                self::text($query->whereRaw("COALESCE(c.type, '') <> 'game'"), $search);
            })));
    }

    /** Baris paket gim pada kueri katalog, tanpa kolom harga. */
    public static function games(Builder $query): Builder
    {
        return (clone $query)->reorder()->where('c.type', 'game')->select('p.id', 'p.name', 'p.sku', 'p.brand', 'p.nominal', 'c.type as category');
    }

    /**
     * Jenis paket yang benar-benar memisahkan isi daftar. Kosong bila semua paketnya sejenis.
     *
     * @return list<string>
     */
    public static function kinds(iterable $products): array
    {
        $total = 0;
        $counts = array_fill_keys(array_keys(self::KINDS), 0);
        foreach ($products as $product) {
            $total++;
            foreach (data_get($product, 'category') === 'game' ? self::groups(GamePackage::of($product)) : [] as $kind) {
                $counts[$kind]++;
            }
        }

        return array_keys(array_filter($counts, fn (int $count) => $count > 0 && $count < $total));
    }

    public static function matches(array|object $product, ?string $kind, string $search): bool
    {
        $package = data_get($product, 'category') === 'game' ? GamePackage::of($product) : null;
        if ($kind !== null && ($package === null || ! in_array($kind, self::groups($package), true))) {
            return false;
        }
        $plain = fn (?string $text) => str_replace(['.', ','], '', mb_strtolower((string) $text));
        $brand = data_get($product, 'brand');
        $sku = $plain(data_get($product, 'sku'));
        $name = $plain(implode(' ', [$brand, ServiceBrand::label($brand), $package?->label, data_get($product, 'name')]));
        foreach (self::words($search) as $word) {
            $word = $plain($word);
            // "86" berarti nominal 86, bukan 386 atau 860. Nomor pada SKU gim juga bukan nominal.
            $found = $package !== null && ctype_digit($word)
                ? in_array($word, [$sku, (string) $package->total, (string) $package->base], true) || preg_match('/(?<!\d)'.$word.'(?!\d)/', $name) === 1
                : str_contains($name, $word) || str_contains($sku, $word);
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function groups(GamePackage $package): array
    {
        return match (true) {
            $package->first => ['first'],
            $package->total === null && ! $package->currencies => ['pass'],
            $package->bonus > 0 || $package->unstated => ['reguler', 'bonus'],
            default => ['reguler'],
        };
    }

    /** Setiap kata boleh cocok di SKU, nama, atau layanan. "free fire 70" menemukan paket yang namanya hanya "70 Diamonds". */
    private static function text(Builder $query, string $search): void
    {
        foreach (self::words($search) as $word) {
            $number = str_replace(['.', ','], '', $word);
            $term = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            ctype_digit($number) && strlen($number) <= 10 ? self::number($query, $number)
                : $query->whereRaw("(LOWER(p.sku) LIKE ? ESCAPE '!' OR LOWER(p.name) LIKE ? ESCAPE '!' OR LOWER(p.brand) LIKE ? ESCAPE '!')", [$term, $term, $term]);
        }
    }

    /** Pada gim "86" adalah nominal yang utuh. Pada pulsa dan voucher "100" juga menemukan 100.000. */
    private static function number(Builder $query, string $number): void
    {
        $name = "REPLACE(p.name, '.', '')";
        $spaced = "REPLACE(REPLACE(REPLACE($name, '(', ' '), ')', ' '), '+', ' ')";
        $query->where(fn (Builder $query) => $query->where('p.sku', $number)
            ->orWhereRaw("(COALESCE(c.type, '') <> 'game' AND $name LIKE ?)", ['%'.$number.'%'])
            ->orWhereRaw("(c.type = 'game' AND ($spaced LIKE ? OR $spaced LIKE ? OR $spaced LIKE ?))", [$number.' %', '% '.$number.' %', '% '.$number])
            ->orWhere('p.nominal->total', (int) $number));
    }

    /** "86 diamonds" dan "86diamonds" dibaca sama. @return list<string> */
    private static function words(string $search): array
    {
        $search = (string) preg_replace('/(?<![\p{L}\d.,-])(\d[\d.,]*)(?=(?:diamonds?|uc|gb|mb)\b)/iu', '$1 ', mb_strtolower($search));

        return array_map(fn (string $word) => self::ALIASES[$word] ?? $word, array_slice(preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY), 0, 8));
    }
}
