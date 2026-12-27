<?php

namespace App\Support;

/** Informasi satu varian. Jangan pinjam bonus atau syarat dari SKU lain meski totalnya sama. */
final class ProductVariant
{
    private const NUMBER = '(?:[1-9]\d{0,2}(?:\.\d{3}){1,3}|[1-9]\d{0,9})';

    /** Hanya paket biasa yang boleh disatukan menurut total. Pass, bundel dan bonus bersyarat tetap terpisah. */
    public static function diamonds(string $package): ?array
    {
        $number = self::NUMBER;
        $pair = "(?<base>$number)\\s*\\+\\s*(?<bonus>$number)(?:\\s*bonus)?";
        $split = "\\(\\s*$pair\\s*\\)";
        $value = static fn (string $text) => (int) str_replace('.', '', $text);
        $package = trim($package);
        foreach (["(?<total>$number)\\s*diamonds?\\s*$split", "(?<total>$number)\\s*$split\\s*diamonds?", "$pair\\s*diamonds?", "(?<total>$number)\\s*diamonds?"] as $pattern) {
            if (preg_match('/\A'.$pattern.'\z/iu', $package, $match) !== 1) {
                continue;
            }
            $base = isset($match['base']) ? $value($match['base']) : null;
            $bonus = isset($match['bonus']) ? $value($match['bonus']) : null;
            $total = isset($match['total']) ? $value($match['total']) : $base + $bonus;
            if ($base !== null && $total !== $base + $bonus) {
                return null;
            }

            return compact('total', 'base', 'bonus');
        }

        return null;
    }

    public static function describe(array|object $product, ?array $profile = null): array
    {
        $brand = data_get($product, 'brand');
        $category = data_get($product, 'category');
        $name = data_get($product, 'name');
        $region = data_get($product, 'region');
        $package = ServiceBrand::package($name, $brand);
        $profile ??= ProductInputProfile::resolve($category, $brand, data_get($product, 'input_profile'), data_get($product, 'zone_profile'), data_get($product, 'zone_label'));
        $target = $profile['destination']['field'] ?? ($category === 'game' ? 'User ID' : 'ID tujuan atau nomor HP');
        $zone = data_get($product, 'needs_zone') ? $profile['zone_label'] : null;
        $format = $target.($zone ? ' + '.$zone : '');
        $facts = [
            'Kategori' => CategoryLabel::TYPES[$category] ?? null,
            'Layanan' => ServiceBrand::label($brand),
            'Wilayah akun' => $region || GameRegion::applies($brand) ? GameRegion::label($region, $brand) : null,
            'Paket' => $package,
        ];
        $summary = null;
        $condition = null;
        if ($category === 'game') {
            $first = preg_match('/\bfirst\s*(?:top\s*up|recharge|purchase)\b/iu', $package) === 1;
            $raw = GameRegion::strip($name);
            $raw = preg_replace('/\A'.preg_quote((string) $brand, '/').'\s+/iu', '', $raw);
            $raw = preg_replace('/\A(?:go go\s+|first\s*(?:top\s*up|recharge|purchase)\s+)|\s+(?:\d+x\s+bonus\s+)?first\s*(?:top\s*up|recharge|purchase)\z/iu', '', $raw);
            $diamonds = self::diamonds($raw);
            if ($diamonds === null && GameRegion::applies($brand) && preg_match('/\A[\d.]+\s*\+\s*[\d.]+\s*bonus\z/iu', $raw)) {
                $diamonds = self::diamonds($raw.' Diamonds');
            }
            if ($diamonds !== null) {
                $facts['Total diamond'] = self::format($diamonds['total']);
                if ($diamonds['bonus'] !== null) {
                    $facts['Diamond utama'] = self::format($diamonds['base']);
                    $facts['Bonus diamond'] = self::format($diamonds['bonus']);
                    $summary = $facts['Diamond utama'].' + '.$facts['Bonus diamond'].' bonus';
                } elseif (GameRegion::applies($brand)) {
                    $facts['Rincian bonus'] = 'Hanya total diamond yang tercantum.';
                }
            } elseif ($units = self::gameUnits($raw)) {
                $facts += $units;
                $summary = $units['Isi paket'];
            }
            if ($first) {
                $condition = 'Khusus top up pertama. Periksa kelayakan akun di dalam game sebelum membeli. Bonus tambahan mengikuti ketentuan game.';
            } elseif (preg_match('/\b(?:weekly diamond pass|wdp)\b/i', $package)) {
                $facts['Jenis paket'] = 'Weekly Diamond Pass';
                $condition = 'Pass mingguan, bukan pengisian diamond sekaligus.';
            } elseif (preg_match('/\b(?:member(?:ship)?|pass|bundle)\b/i', $package, $match)) {
                $facts['Jenis paket'] = ucfirst($match[0]);
            }
        }
        if (in_array($category, ['data', 'voucher', 'pulsa', 'ppob', 'digital', 'streaming'], true)) {
            if (preg_match_all('/\b\d+(?:[.,]\d+)?\s*(?:GB|MB|TB)\b/iu', $name, $amounts)) {
                $facts['Kuota tercantum'] = implode(' · ', $amounts[0]);
            }
            if (preg_match_all('/\b\d+\s*(?:hari|minggu|bulan|tahun)\b/iu', $name, $terms) === 1) {
                $facts['Masa berlaku'] = mb_strtolower($terms[0][0]);
                $summary = 'Masa berlaku '.$facts['Masa berlaku'];
            }
            if ($category === 'pulsa' && preg_match_all('/\b[\d.]+\s*(?:menit|SMS)\b/iu', $name, $quotas)) {
                $facts['Telepon atau SMS'] = implode(' · ', $quotas[0]);
            }
            if ($category === 'digital' && preg_match('/\b\d+ perangkat\b/iu', $name, $devices)) {
                $facts['Perangkat'] = $devices[0];
            }
            if ($category === 'digital') {
                $condition = 'Buka data produk dari detail pesanan setelah transaksi berhasil.';
            }
        }
        $facts['Format tujuan'] = $format;
        if ($zone !== null) {
            $facts['Wajib diisi'] = $target.' dan '.$zone.' di kolom terpisah.';
        } elseif ($profile['destination']['label'] !== $target) {
            $facts['Ketentuan input'] = $profile['destination']['label'];
        }

        return ['name' => $package, 'summary' => $summary, 'target' => $format,
            'condition' => $condition, 'facts' => array_filter($facts, fn ($text) => filled($text))];
    }

    /** Jangan menambahkan angka dari bundel dua barang atau dari pengali durasi. */
    private static function gameUnits(string $name): ?array
    {
        $n = '('.self::NUMBER.')';
        $unit = '(UC|Golds?|Tokens?|Ingots|Delta Coins|Platinum|Genesis Crystals|Jades?|Bonds|Crystals|Gems|Vouchers?|Lunites|Eggy Coins|Opals|Oneiric Shard|Big Cat Coins|Gold Seal|Heart Diamonds|Keys|Robux|VP|Coins|Wild Cores|Shells|CP|Points)';
        $number = fn ($s) => (int) str_replace('.', '', $s);
        $total = null;
        if (preg_match("/\\A$n $unit \\($n\\s*\\+\\s*$n(?: bonus)?\\)\\z/iu", $name, $m)) {
            [, $total, $label, $base, $extra] = $m;
        } elseif (preg_match("/\\A$n \\($n\\s*\\+\\s*$n\\) $unit(?: - Garena)?\\z/iu", $name, $m)) {
            [, $total, $base, $extra, $label] = $m;
        } elseif (preg_match("/\\A$n \\($n $unit\\s*\\+\\s*$n bonus\\)\\z/iu", $name, $m)) {
            [, $total, $base, $label, $extra] = $m;
        } elseif (preg_match("/\\A$n\\s*\\+\\s*$n $unit\\z/iu", $name, $m)) {
            [, $base, $extra, $label] = $m;
        } elseif (preg_match("/\\A$n $unit\\s*\\+\\s*$n (?:bonus|\\2)\\z/iu", $name, $m)) {
            [, $base, $label, $extra] = $m;
        } else {
            return null;
        }
        $sum = $number($base) + $number($extra);
        if ($total !== null && $number($total) !== $sum) {
            return null;
        }

        return ['Isi paket' => self::format($sum).' '.$label, 'Rincian' => self::format($number($base)).' + '.self::format($number($extra)).(stripos($name, 'bonus') !== false ? ' bonus' : '')];
    }

    public static function format(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
