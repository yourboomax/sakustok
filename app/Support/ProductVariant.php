<?php

namespace App\Support;

/** Informasi satu varian. Rincian SKU lain hanya dipakai bila pemasok menyatakan paketnya setara. */
final class ProductVariant
{
    /** Nama paket tanpa merek. Nominal gim ditulis seragam supaya paket yang sama terlihat sama. */
    public static function name(array|object $product): string
    {
        return data_get($product, 'category') === 'game' ? GamePackage::of($product)->label
            : ServiceBrand::package(data_get($product, 'name'), data_get($product, 'brand'));
    }

    public static function describe(array|object $product, ?array $profile = null): array
    {
        $brand = data_get($product, 'brand');
        $category = data_get($product, 'category');
        $name = data_get($product, 'name');
        $region = data_get($product, 'region');
        $game = $category === 'game' ? GamePackage::of($product) : null;
        $package = $game?->label ?? ServiceBrand::package($name, $brand);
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
        if ($game !== null) {
            $facts += $game->facts();
            $summary = $game->summary();
            if ($game->total !== null && $game->bonus === null && ! $game->unstated && GameRegion::applies($brand)) {
                $facts['Rincian bonus'] = 'Hanya total diamond yang tercantum.';
            }
            if ($game->first) {
                $condition = 'Khusus top up pertama. Periksa kelayakan akun di dalam game sebelum membeli. Bonus tambahan mengikuti ketentuan game.';
            } elseif (preg_match('/\b(?:weekly diamond pass|wdp)\b/i', $package)) {
                $facts['Jenis paket'] = 'Weekly Diamond Pass';
                $condition = 'Pass mingguan, bukan pengisian diamond sekaligus.';
            } elseif ($game->total === null && preg_match('/\b(?:member(?:ship)?|pass|bundle)\b/i', $package, $match)) {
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
        if (($min = data_get($product, 'min_qty')) !== null) {
            $range = number_format((int) $min, 0, ',', '.').' sampai '.number_format((int) data_get($product, 'max_qty'), 0, ',', '.');
            $extra = data_get($product, 'extra_data') ?? SocialInput::describe(data_get($product, 'extra_input'));
            $facts = [...$facts, 'Jenis layanan' => SocialService::TYPES[data_get($product, 'service')] ?? null, 'Satuan harga' => 'Per 1.000',
                'Jumlah pesanan' => $range, 'Contoh tujuan' => SocialService::target(data_get($product, 'service')),
                'Isian tambahan' => $extra === null ? null : $extra['label'].'. '.$extra['help']];
            $summary = 'Jumlah '.$range;
            $condition = 'Akun atau konten tujuan harus publik sampai pesanan selesai. Jangan memesan layanan yang sama untuk tujuan yang sama sebelum pesanan pertama selesai.';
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
}
