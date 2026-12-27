<?php

namespace App\Services;

use App\Support\GameRegion;
use App\Support\ProductVariant;
use App\Support\ServiceBrand;
use Illuminate\Database\Query\Builder;

final class VariantFilter
{
    public const KINDS = [
        'diamond' => 'Diamond reguler', 'bonus' => 'Diamond dengan rincian bonus',
        'first' => 'Top up pertama', 'pass' => 'Pass, member & bundel',
    ];

    /** Penyaringan sebelum paginasi. Sebagian nominal seperti 86 hanya tertulis sebagai 78 + 8. */
    public static function apply(Builder $query, ?string $brand, ?string $kind, ?string $search): void
    {
        $search = trim((string) $search);
        if (GameRegion::applies($brand)) {
            if ($kind === null && $search === '') {
                return;
            }
            $ids = [];
            $rows = (clone $query)->reorder()->select('p.id', 'p.name', 'p.sku', 'p.brand')->cursor();
            foreach ($rows as $row) {
                if (self::matches($row->name, $row->brand, $row->sku, $kind, $search)) {
                    $ids[] = $row->id;
                }
            }
            $query->whereIntegerInRaw('p.id', $ids);

            return;
        }
        if ($search !== '') {
            $term = '%'.strtr(self::alias($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(p.sku) LIKE ? ESCAPE '!' OR LOWER(p.name) LIKE ? ESCAPE '!' OR LOWER(p.brand) LIKE ? ESCAPE '!')", [$term, $term, $term]);
        }
    }

    public static function matches(string $name, ?string $brand, string $sku, ?string $kind, string $search): bool
    {
        $package = ServiceBrand::package($name, $brand);
        $first = preg_match('/\bfirst\s*(?:top\s*up|recharge|purchase)\b/iu', $package) === 1;
        $diamond = ProductVariant::diamonds($package);
        $match = match ($kind) {
            'diamond' => $diamond !== null,
            'bonus' => $diamond !== null && str_contains($name, '+'),
            'first' => $first,
            'pass' => ! $first && preg_match('/\b(?:pass|wdp|bundle|membership|member)\b/iu', $name) === 1,
            default => true,
        };
        if (! $match || $search === '') {
            return $match;
        }
        $plain = fn (string $text) => str_replace(['.', ' '], '', mb_strtolower($text));
        $search = self::alias($search);
        if ($diamond && preg_match('/\A[\d.]+\z/', $search)) {
            return (string) $diamond['total'] === $plain($search) || $sku === $search;
        }

        return str_contains($plain($brand.' '.$package.' '.$name.' '.$sku), $plain($search));
    }

    private static function alias(string $search): string
    {
        return match (mb_strtolower($search)) {
            'mlbb' => 'mobile legends', 'wdp' => 'weekly diamond pass',
            default => mb_strtolower($search),
        };
    }
}
