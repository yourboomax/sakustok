<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Pintasan hanya memilih kategori yang sudah dipetakan admin. Tidak mengaktifkan SKU pemasok. */
final class MemberServices
{
    public const SECTIONS = [
        'pulsa' => ['Pulsa Reguler', 'pulsa', ['pulsa', 'pulsa-reguler']],
        'transfer' => ['Pulsa Transfer', 'pulsa', ['pulsa-transfer']],
        'internasional' => ['Pulsa Internasional', 'pulsa', ['pulsa-internasional']],
        'internet' => ['Paket Internet', 'data', ['data', 'paket-internet', 'paket-data', 'internet']],
        'sms' => ['Paket SMS / Telpon', 'pulsa', ['sms', 'telp', 'paket-sms', 'paket-telepon', 'paket-sms-telpon']],
        'pln' => ['Token PLN', 'ppob', ['token-pln', 'pln', 'pln-prabayar']],
        'emoney' => ['Saldo E-Money', 'ppob', ['saldo-e-money', 'e-money', 'dompet-digital']],
        'streaming' => ['Streaming & TV', 'streaming', []],
        'game' => ['Top up Game', 'game', []],
        'voucher' => ['Voucher', 'voucher', []],
        'social' => ['Sosial Media', 'social', []],
        'digital' => ['Produk Digital', 'digital', []],
    ];

    /** Jenis kategori ini terlalu umum untuk menggambarkan isinya. */
    private const SLUG_ICONS = [
        'paket-sms-telpon' => 'sms', 'aktivasi-perdana' => 'pulsa', 'esim' => 'internasional', 'malaysia-topup' => 'internasional',
        'thailand-topup' => 'internasional', 'philippines-topup' => 'internasional', 'singapore-topup' => 'internasional',
    ];

    public static function icon(string $type, ?string $slug = null): string
    {
        if (isset(self::SLUG_ICONS[$slug ?? ''])) {
            return self::SLUG_ICONS[$slug];
        }
        foreach (self::SECTIONS as $key => [, $sectionType, $slugs]) {
            if ($type === $sectionType && in_array($slug, $slugs, true)) {
                return self::sectionIcon($type, $key);
            }
        }

        return self::sectionIcon($type, null);
    }

    private static function sectionIcon(string $type, ?string $section): string
    {
        if (in_array($section, ['transfer', 'internasional', 'sms'], true)) {
            return $section;
        }

        return match ($type) {
            'game', 'pulsa', 'data', 'streaming', 'voucher', 'social', 'digital' => $type,
            'ppob' => $section === 'emoney' ? 'dompet' : 'listrik',
            default => 'api',
        };
    }

    public static function tiles(): array
    {
        $counts = DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->whereNull('p.deleted_at')->whereNotNull('p.brand')->where('p.environment', TradingMode::guard())
            ->groupBy('c.type', 'c.slug')->get(['c.type', 'c.slug', DB::raw('COUNT(*) AS total')]);

        $tiles = [];
        $covered = [];
        $add = static function (string $type, string $title, int $count, ?string $section) use (&$tiles): void {
            $tiles[] = [
                'icon' => self::sectionIcon($type, $section),
                'title' => $title, 'count' => $count, 'params' => array_filter(['layanan' => $type, 'jenis' => $section]),
            ];
        };
        foreach (self::SECTIONS as $key => [$title, $type, $slugs]) {
            $rows = $counts->where('type', $type);
            $count = (int) ($slugs ? $rows->whereIn('slug', $slugs) : $rows)->sum('total');
            if ($count > 0 || in_array($key, ['pulsa', 'internet', 'game', 'streaming', 'voucher', 'social'], true)) {
                $add($type, $title, $count, $slugs ? $key : null);
                $covered[$type] = ($covered[$type] ?? 0) + $count;
            }
        }
        foreach (['pulsa' => 'Semua pulsa', 'data' => 'Semua paket data', 'ppob' => 'PPOB & tagihan'] as $type => $title) {
            $total = (int) $counts->where('type', $type)->sum('total');
            if ($total > ($covered[$type] ?? 0) || ($type === 'ppob' && $total === 0)) {
                $add($type, $title, $total, null);
            }
        }

        return $tiles;
    }
}
