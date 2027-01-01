<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Isi satu paket gim: nominal utama, bonus, satuan, syarat dan pengalinya.
 * Angka tidak pernah ditebak. Rincian yang jumlahnya tidak cocok atau satuannya berbeda dibiarkan seperti tertulis.
 */
final readonly class GamePackage
{
    private const NUMBER = '(?:0|[1-9]\d{0,2}(?:[.,]\d{3})+|[1-9]\d{0,9})';

    /** Satu sampai empat kata. "Bonus" dan "Instant" bukan bagian dari nama mata uang gim. */
    private const UNIT = "(?!(?:bonus|extra|x)\\b)\\p{L}[\\p{L}'-]*(?:\\s(?!instant\\b)\\p{L}[\\p{L}'-]*){0,3}";

    private const FIRST = '\bfirst\s*(?:top\s*up|recharge|purchase)\b';

    /** Angka di dekat kata ini adalah durasi atau isi bundel, bukan jumlah mata uang gim. */
    private const NOT_CURRENCY = '/\b(?:pass|member\w*|bundle|\w*pack\w*|card|kartu|days?|hari|week\w*|minggu\w*|month\w*|bulan\w*|years?|tahun|premium|level|set|box|paket)\b/iu';

    private function __construct(
        /** Judul paket. Nominal reguler yang sama selalu ditulis dengan cara yang sama. */
        public string $label,
        public ?int $total = null,
        public ?int $base = null,
        public ?int $bonus = null,
        public ?string $unit = null,
        /** Jumlah paket pada nama berpengali seperti "x 5". Nominal di atas berlaku untuk satu paket. */
        public int $times = 1,
        /** Khusus top up pertama, jadi tidak setara dengan paket reguler bertotal sama. */
        public bool $first = false,
        /** Rincian berasal dari paket setara karena nama asli SKU ini hanya menyebut total. */
        public bool $equivalent = false,
        /** Ada bonus, tetapi jumlahnya tidak tertulis. */
        public bool $unstated = false,
        /** @var list<string> isi gabungan yang satuannya berbeda dan tidak boleh dijumlahkan */
        public array $contents = [],
        /** Seluruh isi gabungan adalah mata uang gim, misalnya "300 Crystals + 30 Diamonds". */
        public bool $currencies = false,
    ) {}

    /** @param array|object $product baris produk dengan nama, merek, dan rincian dari pemasok bila ada */
    public static function of(array|object $product): self
    {
        $nominal = data_get($product, 'nominal');

        return self::read((string) data_get($product, 'name'), data_get($product, 'brand'), is_string($nominal) ? json_decode($nominal, true) : $nominal);
    }

    /** @param array{base: int, bonus: int, unit: string, source: string}|null $nominal dipakai hanya bila cocok dengan total pada nama */
    public static function read(string $name, ?string $brand, ?array $nominal = null): self
    {
        $title = ServiceBrand::package($name, $brand);
        $first = preg_match('/'.self::FIRST.'/iu', $title) === 1;
        $text = Str::squish((string) preg_replace('/(?:\d+x\s+bonus\s+)?'.self::FIRST.'/iu', ' ', $title));
        $times = 1;
        if (preg_match('/\A(.+?)\s*\bx\s?([2-9]|[1-9]\d)\z/iu', $text, $match) === 1) {
            [$text, $times] = [$match[1], (int) $match[2]];
        }
        // Ada nama di sumber yang tertulis "+.100". Jumlahnya tetap harus cocok dengan total sebelum dipakai.
        $text = self::scaled(str_replace('+.', '+ ', $text));
        $found = self::amounts($text);
        if ($found === null) {
            [$contents, $currencies] = self::contents($text);

            return new self($title, first: $first, contents: $contents, currencies: $currencies);
        }
        [$total, $base, $bonus] = [$found['total'], $found['base'], $found['bonus']];
        // Dua gim ini hanya menjual diamond, dan sebagian namanya tidak menulis satuannya.
        $unit = $found['unit'] === null && GameRegion::applies($brand) ? 'Diamonds' : $found['unit'];
        $single = ! $first && $times === 1 && ! $found['unstated'];
        $agrees = $single && $nominal !== null && $unit !== null && $total === $nominal['base'] + $nominal['bonus']
            && self::singular($nominal['unit']) === self::singular($unit);
        // Rincian yang tertulis pada SKU ini tidak pernah ditimpa rincian lain.
        if ($agrees && $base === null) {
            [$base, $bonus] = [$nominal['base'], $nominal['bonus']];
        }
        // Bonus sebesar nominal utamanya adalah promo sekali pakai, jadi judulnya tidak disamakan dengan paket reguler.
        $regular = $single && $unit !== null && ($base === null || $bonus < $base);

        return new self($regular ? $found['lead'].self::format($total).' '.$unit.$found['tail'] : $title, $total, $base, $bonus, $unit, $times, $first,
            $agrees && $nominal['source'] === 'equivalent' && $nominal['base'] === $base, $found['unstated']);
    }

    /**
     * Rincian untuk disimpan. Paket bersyarat, berpengali dan bundel hanya dijelaskan oleh namanya.
     * Urutan kuncinya mengikuti JSON MySQL, supaya nilai yang sama tidak dianggap berubah saat sinkron.
     */
    public function nominal(): ?array
    {
        return $this->bonus === null || $this->unit === null || $this->first || $this->times > 1 ? null : [
            'base' => $this->base, 'unit' => $this->unit, 'bonus' => $this->bonus, 'total' => $this->total,
            'source' => $this->equivalent ? 'equivalent' : 'name',
        ];
    }

    /** Rincian pada baris katalog untuk API. Nama hanya dibaca bila rinciannya belum pernah disimpan. */
    public static function stored(object $row): ?array
    {
        $nominal = match (true) {
            $row->category !== 'game' => null,
            $row->nominal !== null => json_decode($row->nominal, true),
            default => str_contains($row->name, '+') ? self::of($row)->nominal() : null,
        };

        return $nominal === null ? null : array_replace(['total' => 0, 'base' => 0, 'bonus' => 0, 'unit' => ''], $nominal);
    }

    public function summary(): ?string
    {
        $split = match (true) {
            $this->bonus === null => null,
            $this->bonus === 0 => 'Tanpa bonus',
            default => self::format($this->base).' + '.self::format($this->bonus).' bonus',
        };

        return $split !== null && $this->times > 1 ? $this->times.' paket × ('.$split.')' : $split;
    }

    /** @return array<string, string> */
    public function facts(): array
    {
        if ($this->total === null) {
            return $this->contents === [] ? [] : ['Isi paket' => implode(' dan ', $this->contents)];
        }
        $amount = fn (int $value) => trim(self::format($value).' '.$this->unit).($this->times > 1 ? ' per paket' : '');

        return [
            ...match (true) {
                $this->unstated => ['Nominal utama' => $amount($this->total), 'Bonus' => 'Ada. Jumlahnya tidak tercantum pada paket ini.'],
                $this->bonus === null => ['Nominal' => $amount($this->total)],
                default => ['Nominal utama' => $amount($this->base), 'Bonus' => $this->bonus === 0 ? 'Tanpa bonus' : $amount($this->bonus),
                    'Total' => $amount($this->total)],
            },
            ...($this->times > 1 ? ['Jumlah paket' => (string) $this->times] : []),
            ...($this->equivalent ? ['Dasar rincian' => 'Paket setara pada game dan wilayah yang sama.'] : []),
        ];
    }

    /** Pembanding nominal kembar. "400 Gold" dan "400 Golds" adalah paket yang sama. */
    public function key(): string
    {
        return self::singular($this->label);
    }

    public static function format(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }

    /** @return array{lead: string, tail: string, total: int, base: ?int, bonus: ?int, unit: ?string, unstated: bool}|null */
    private static function amounts(string $text): ?array
    {
        [$n, $u] = [self::NUMBER, self::UNIT];
        $split = "(?<base>$n)\\s*\\+\\s*(?<bonus>$n)";
        $extra = '(?:\s*(?:bonus|extra)\b)?';
        $lead = '(?<lead>(?:[^\d(+]*\s)?)';
        $tail = '(?<tail>\s+-\s+\p{L}+|\s+instant)?';
        $patterns = match (true) {
            ! str_contains($text, '+') => ["$lead(?<total>$n)\\s*(?<unit>$u)$tail"],
            str_contains($text, '(') => [
                "$lead(?<total>$n)\\s*(?<unit>$u)\\s*\\(\\s*$split$extra\\s*\\)$tail",
                "$lead(?<total>$n)\\s*\\(\\s*$split$extra\\s*\\)\\s*(?<unit>$u)$tail",
                "$lead(?<total>$n)\\s*\\(\\s*(?<base>$n)\\s*(?<unit>$u)\\s*\\+\\s*(?<bonus>$n)$extra\\s*\\)$tail",
            ],
            default => [
                "$lead$split$extra\\s*(?<unit>$u)$tail",
                "$lead(?<base>$n)\\s*(?<unit>$u)\\s*\\+\\s*(?<bonus>$n)\\s*(?:bonus|extra|\\k<unit>)$tail",
                "$lead$split\\s*bonus",
                "$lead(?<total>$n)\\s*(?:(?<unit>$u)\\s*)?\\+\\s*(?<open>bonus)(?:\\s*(?<after>$u))?",
            ],
        };
        foreach ($patterns as $pattern) {
            if (preg_match('/\A'.$pattern.'\z/iu', $text, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                continue;
            }
            $base = isset($match['base']) ? self::number($match['base']) : null;
            $bonus = isset($match['bonus']) ? self::number($match['bonus']) : null;
            $total = isset($match['total']) ? self::number($match['total']) : $base + $bonus;
            $unit = $match['unit'] ?? $match['after'] ?? null;
            if ($total === 0 || $base === 0 || ($base !== null && $base + $bonus !== $total)
                || ($base === null && preg_match(self::NOT_CURRENCY, $match['lead'].' '.$unit) === 1)) {
                return null;
            }

            return ['lead' => $match['lead'], 'tail' => $match['tail'] ?? '', 'total' => $total, 'base' => $base, 'bonus' => $bonus,
                'unit' => $unit === null ? null : self::unit($unit), 'unstated' => isset($match['open'])];
        }

        return null;
    }

    /** @return array{0: list<string>, 1: bool} isi gabungan dua barang, dan apakah keduanya mata uang gim */
    private static function contents(string $text): array
    {
        $parts = preg_split('/\s*\+\s+/u', $text);
        $numbered = 0;
        foreach ($parts as $index => $part) {
            $amount = self::amounts($part);
            if (substr_count($part, '(') !== substr_count($part, ')') || ($amount === null && preg_match('/\A\d/', $part) === 1)) {
                return [[], false];
            }
            $numbered += $amount === null ? 0 : 1;
            $parts[$index] = $amount === null ? $part : $amount['lead'].self::format($amount['total']).' '.$amount['unit'];
        }

        return count($parts) === 2 && $numbered > 0 ? [$parts, $numbered === 2] : [[], false];
    }

    /** "3 Million + 60 Thousand Zeny" memakai satu satuan yang ditulis dengan dua skala. */
    private static function scaled(string $text): string
    {
        return (string) preg_replace_callback('/(?<![\d.,])(\d{1,4})(?:\.(\d))?\s+(million|thousand)\b/iu', fn (array $match) => $match[1].($match[2] ?: '0')
            .str_repeat('0', mb_strtolower($match[3]) === 'million' ? 5 : 2), $text);
    }

    private static function number(string $digits): int
    {
        return (int) str_replace(['.', ','], '', $digits);
    }

    private static function unit(string $unit): string
    {
        $unit = Str::squish($unit);

        return match (true) {
            preg_match('/\Adiamonds?\z/iu', $unit) === 1 => 'Diamonds',
            preg_match('/\p{Lu}/u', $unit) === 1 => $unit,
            default => Str::title($unit),
        };
    }

    private static function singular(string $text): string
    {
        return (string) preg_replace('/(?<=\p{L}{2})s\z/u', '', mb_strtolower(Str::squish($text)));
    }
}
