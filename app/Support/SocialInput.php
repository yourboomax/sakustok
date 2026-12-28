<?php

namespace App\Support;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\Transaction;
use App\Services\Suppliers\SupplierRegistry;

/** Jumlah dan isian tambahan layanan per 1.000. Aturannya sama untuk panel, API dan pemeriksaan di bawah kunci produk. */
final class SocialInput
{
    /** Batas isian tambahan yang diterima pemasok. */
    public const MAX_LENGTH = 5000;

    /** Batas jumlah satu pesanan di pemasok. */
    public const MAX_QUANTITY = 4_294_967_295;

    /** unit berarti satu baris untuk setiap satu jumlah, jadi jumlah pesanan harus sama dengan jumlah barisnya. */
    public const FIELDS = [
        'comments' => ['label' => 'Isi komentar', 'help' => 'Satu komentar per baris. Jumlah baris menjadi jumlah pesanan.', 'multiline' => true, 'unit' => true],
        'usernames' => ['label' => 'Daftar username', 'help' => 'Satu username per baris. Jumlah baris menjadi jumlah pesanan.', 'multiline' => true, 'unit' => true],
        'groups' => ['label' => 'Daftar pilihan', 'help' => 'Satu pilihan per baris sesuai keterangan layanan, misalnya tautan playlist atau kata kunci.', 'multiline' => true, 'unit' => false],
        'keywords' => ['label' => 'Kata kunci', 'help' => 'Satu kata kunci per baris.', 'multiline' => true, 'unit' => false],
        'hashtags' => ['label' => 'Hashtag', 'help' => 'Satu hashtag per baris.', 'multiline' => true, 'unit' => false],
        'username' => ['label' => 'Username', 'help' => 'Username yang diminta layanan, misalnya pemilik komentar atau akun yang pengikutnya disebut.', 'multiline' => false, 'unit' => false],
        'answer_number' => ['label' => 'Nomor pilihan jawaban', 'help' => 'Urutan jawaban pada polling, misalnya 2.', 'multiline' => false, 'unit' => false],
        'media' => ['label' => 'Tautan postingan sumber', 'help' => 'Tautan lengkap yang diawali https://.', 'multiline' => false, 'unit' => false],
    ];

    /** Isian tambahan untuk API dan formulir. Null berarti layanan ini hanya meminta tujuan dan jumlah. */
    public static function describe(?string $key): ?array
    {
        $field = self::FIELDS[$key ?? ''] ?? null;

        return $field === null ? null : ['type' => $key, 'label' => $field['label'], 'help' => $field['help'],
            'multiline' => $field['multiline'], 'one_line_per_unit' => $field['unit']];
    }

    /** Spasi di ujung dan baris kosong tidak mengubah isi pesanan, jadi tidak boleh membuat permintaan ulang dianggap berbeda. */
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $lines = array_filter(array_map(fn (string $line) => trim($line), preg_split('/\R/u', $value) ?: []), fn (string $line) => $line !== '');

        return $lines === [] ? null : implode("\n", $lines);
    }

    /** Identitas layanan dan batas per 1.000 tidak boleh berubah di antara debit dan kiriman pertama. */
    public static function snapshot(SupplierProduct $seller, int $ceiling): array
    {
        return ['seller' => $seller->id, 'code' => $seller->buyer_sku_code, 'version' => $seller->terms['input_version'],
            'field' => $seller->terms['input']['extra_input'], 'service' => $seller->terms['input']['service'], 'ceiling' => $ceiling];
    }

    public static function eligible(Transaction $order, SupplierProduct $seller): bool
    {
        if ($order->quantity === null) {
            return ($seller->terms['type'] ?? null) !== 'sosmed' && $order->service_snapshot === null;
        }
        $snapshot = $order->service_snapshot;
        $ceiling = $snapshot['ceiling'] ?? null;
        if ($seller->supplier !== SupplierRegistry::OMNISAKU || ! is_int($ceiling) || $seller->cost > $ceiling
            || ! $order->product || $order->product->trashed() || ! self::compatible($order->product, $seller->terms)
            || self::problem($order->product, $order->quantity, $order->extra_data) !== null) {
            return false;
        }
        foreach (self::snapshot($seller, $ceiling) as $key => $value) {
            if (! array_key_exists($key, $snapshot) || $snapshot[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /** SKU yang terkunci tidak boleh dijual memakai batas atau isian lama setelah katalog berubah. */
    public static function compatible(Product $product, ?array $terms): bool
    {
        if (($terms['type'] ?? null) !== 'sosmed') {
            return ! $product->perThousand();
        }
        $input = $terms['input'] ?? null;
        if (! $product->perThousand() || ! is_array($input) || ! is_string($terms['input_version'] ?? null)) {
            return false;
        }
        foreach (['min_qty', 'max_qty', 'service', 'extra_input', 'input_profile', 'zone_profile', 'zone_label', 'needs_zone'] as $key) {
            if (! array_key_exists($key, $input) || $input[$key] !== $product->$key) {
                return false;
            }
        }

        return $product->input_profile === 'social' && ! $product->needs_zone && $product->region === null;
    }

    /** Alasan yang dapat diperbaiki pembeli, atau null bila isiannya sesuai. */
    public static function problem(Product $product, ?int $quantity, ?string $extra): ?string
    {
        if (! $product->perThousand()) {
            return match (true) {
                $quantity !== null => 'Produk ini dijual per paket. Buat satu pesanan untuk setiap paket.',
                $extra !== null => 'Produk ini tidak memakai isian tambahan.',
                default => null,
            };
        }
        if ($quantity === null || $quantity < $product->min_qty || $quantity > $product->max_qty) {
            return 'Isi jumlah dari '.number_format($product->min_qty, 0, ',', '.').' sampai '.number_format($product->max_qty, 0, ',', '.').'.';
        }
        $field = self::FIELDS[$product->extra_input ?? ''] ?? null;
        if ($field === null) {
            return match (true) {
                $product->extra_input !== null => 'Isian layanan ini belum didukung.',
                $extra !== null => 'Layanan ini tidak memakai isian tambahan.',
                default => null,
            };
        }
        $lines = $extra === null ? 0 : substr_count($extra, "\n") + 1;

        return match (true) {
            $extra === null => 'Lengkapi '.mb_strtolower($field['label']).'.',
            mb_strlen($extra) > self::MAX_LENGTH => $field['label'].' maksimal '.number_format(self::MAX_LENGTH, 0, ',', '.').' karakter.',
            preg_match('/[^\P{C}\n]/u', $extra) !== 0 => $field['label'].' memuat karakter yang tidak didukung.',
            ! $field['multiline'] && $lines > 1 => $field['label'].' hanya satu baris.',
            $field['unit'] && $lines !== $quantity => 'Jumlah harus sama dengan jumlah baris '.mb_strtolower($field['label']).', yaitu '.number_format($lines, 0, ',', '.').'.',
            $product->extra_input === 'answer_number' && preg_match('/\A[1-9][0-9]{0,2}\z/', $extra) !== 1 => 'Isi nomor pilihan jawaban dengan angka 1 sampai 999.',
            $product->extra_input === 'media' && preg_match('~\Ahttps?://\S+\z~i', $extra) !== 1 => 'Isi tautan postingan lengkap yang diawali https://.',
            default => null,
        };
    }
}
