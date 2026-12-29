<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Pintasan hanya memilih kategori yang sudah dipetakan admin. Tidak mengaktifkan SKU pemasok. */
final class MemberServices
{
    public const SECTIONS = [
        'pulsa' => ['Pulsa Reguler', 'pulsa', ['pulsa', 'pulsa-reguler']],
        'transfer' => ['Pulsa Transfer', 'pulsa', ['pulsa-transfer']],
        'internasional' => ['Pulsa Internasional', 'pulsa', ['pulsa-internasional']],
        'internet' => ['Paket Internet', 'data', ['data', 'paket-internet', 'paket-data', 'internet']],
        'sms' => ['SMS & Telepon', 'pulsa', ['sms', 'telp', 'paket-sms', 'paket-telepon', 'paket-sms-telpon', 'paket-sms-telepon']],
        'masaaktif' => ['Masa Aktif', 'pulsa', ['masa-aktif']],
        'pln' => ['Token PLN', 'ppob', ['token-pln', 'pln', 'pln-prabayar']],
        'emoney' => ['Saldo E-Money', 'ppob', ['saldo-e-money', 'e-money', 'dompet-digital']],
        'perdana' => ['Aktivasi Perdana', 'ppob', ['aktivasi-perdana']],
        'streaming' => ['Streaming & TV', 'streaming', []],
        'game' => ['Top up Game', 'game', []],
        'voucher' => ['Voucher', 'voucher', ['voucher']],
        'aktivasi' => ['Aktivasi Voucher', 'voucher', ['aktivasi-voucher']],
        'social' => ['Sosial Media', 'social', []],
        'digital' => ['Produk Digital', 'digital', []],
    ];

    /** Kategori yang belum punya jenis sendiri tetap dapat dibuka, tanpa tercampur ke pulsa atau token. */
    private const OTHERS = [
        'pulsa-lain' => ['Pulsa lainnya', 'pulsa'], 'data-lain' => ['Paket data lainnya', 'data'],
        'ppob-lain' => ['PPOB & tagihan', 'ppob'], 'voucher-lain' => ['Voucher lainnya', 'voucher'],
    ];

    /** Tujuannya nomor HP Indonesia, jadi operator dapat dikenali dari awalan nomornya. */
    public const PHONE = ['pulsa', 'transfer', 'internet', 'sms', 'masaaktif'];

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
            'ppob' => match ($section) {
                'emoney' => 'dompet', 'perdana' => 'pulsa', default => 'listrik'
            },
            default => 'api',
        };
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return [...array_keys(self::SECTIONS), ...array_keys(self::OTHERS)];
    }

    /** Nilai saringan kategori di daftar harga: jenis utama, atau jenis utama beserta bagiannya. @return list<string> */
    public static function filters(): array
    {
        return array_map(fn (string $key) => (self::SECTIONS[$key] ?? self::OTHERS[$key])[1].'.'.$key, self::keys());
    }

    /**
     * Semua jenis layanan beserta kategori yang diwakilinya. Setiap kategori masuk tepat satu jenis.
     *
     * @param  ?Collection<int, object>  $counts  baris type, slug dan total
     * @return array<string, array{title: string, type: string, icon: string, count: int, slugs: list<string>, value: string}>
     */
    public static function tabs(?Collection $counts = null): array
    {
        $counts ??= DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->whereNull('p.deleted_at')->whereNotNull('p.brand')->where('p.environment', TradingMode::guard())
            ->groupBy('c.type', 'c.slug')->get(['c.type', 'c.slug', DB::raw('COUNT(*) AS total')]);
        $known = [];
        $tabs = [];
        foreach (self::SECTIONS as $key => [$title, $type, $slugs]) {
            $rows = $counts->where('type', $type);
            $known[$type] = [...($known[$type] ?? []), ...$slugs];
            $tabs[$key] = ['title' => $title, 'type' => $type, 'icon' => self::sectionIcon($type, $key), 'slugs' => $slugs,
                'count' => (int) ($slugs ? $rows->whereIn('slug', $slugs) : $rows)->sum('total'), 'value' => $slugs && $key !== $type ? $type.'.'.$key : $type];
        }
        foreach (self::OTHERS as $key => [$title, $type]) {
            $rows = $counts->where('type', $type)->whereNotInStrict('slug', $known[$type]);
            $tabs[$key] = ['title' => $title, 'type' => $type, 'icon' => self::sectionIcon($type, null),
                'slugs' => $rows->pluck('slug')->all() ?: [null], 'count' => (int) $rows->sum('total'), 'value' => $type.'.'.$key];
        }

        return $tabs;
    }

    /** Tautan pulsa lama selalu berarti pulsa reguler, tidak pernah paket telepon atau masa aktif. */
    public static function defaultSection(string $type, string $brand, array $tabs): ?string
    {
        if (isset($tabs[$type])) {
            return $tabs[$type]['slugs'] ? $type : null;
        }
        if ($type === 'data') {
            return 'internet';
        }
        $available = array_filter($tabs, fn ($tab) => $tab['type'] === $type && $tab['count'] > 0);
        if ($brand !== '' && count($available) > 1) {
            $slugs = DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')->whereNull('p.deleted_at')
                ->where('p.environment', TradingMode::current())->where('c.type', $type)->where('p.brand', $brand)->distinct()->pluck('c.slug')->all();
            $available = array_filter($available, fn ($tab) => array_intersect($tab['slugs'], $slugs));
        }

        return array_key_first($available);
    }

    public static function priceFilter(string $type, string $slug): string
    {
        foreach (self::SECTIONS as $key => [, $group, $slugs]) {
            if ($group === $type && (! $slugs || in_array($slug, $slugs, true))) {
                return $key === $type ? $type : $type.'.'.$key;
            }
        }

        return isset(self::OTHERS[$type.'-lain']) ? $type.'.'.$type.'-lain' : $type;
    }

    /** Pilihan kategori di daftar harga: nilai, nama, dan jumlah. @return array{?string, list<string>, ?string} jenis utama, kategori, nilai terpilih */
    public static function resolve(?string $value, string $brand, array $tabs): array
    {
        [$type, $key] = array_pad(explode('.', (string) $value, 2), 2, null);
        if ($type === '') {
            return [null, [], null];
        }
        $key ??= self::defaultSection($type, $brand, $tabs);
        $tab = $tabs[$key ?? ''] ?? null;

        return $tab === null ? [$type, [], $type] : [$type, $tab['slugs'], $tab['value']];
    }

    public static function tiles(): array
    {
        $tiles = [];
        foreach (self::tabs() as $key => $tab) {
            if ($tab['count'] > 0 || in_array($key, ['pulsa', 'internet', 'game', 'streaming', 'voucher'], true)) {
                $tiles[] = ['icon' => $tab['icon'], 'title' => $tab['title'], 'count' => $tab['count'],
                    'params' => array_filter(['layanan' => $tab['type'], 'jenis' => $tab['slugs'] ? $key : null])];
            }
        }
        if (! array_filter($tiles, fn (array $tile) => $tile['params']['layanan'] === 'ppob')) {
            $tiles[] = ['icon' => self::sectionIcon('ppob', null), 'title' => self::OTHERS['ppob-lain'][0], 'count' => 0, 'params' => ['layanan' => 'ppob']];
        }

        return $tiles;
    }
}
