<?php

namespace App\Support;

/** Nama kategori untuk tampilan. Nama dari pemasok tetap tersimpan apa adanya karena dipakai saat sinkronisasi. */
final class CategoryLabel
{
    /** Urutan ini juga menjadi urutan kategori di halaman publik. */
    public const TYPES = [
        'game' => 'Top up game', 'pulsa' => 'Pulsa', 'data' => 'Paket data', 'ppob' => 'Token PLN dan PPOB',
        'voucher' => 'Voucher', 'streaming' => 'TV dan streaming', 'social' => 'Sosial media', 'digital' => 'Produk digital',
    ];

    private const SLUGS = [
        'game' => 'Top up game', 'games' => 'Top up game', 'data' => 'Paket data', 'pln' => 'Token PLN', 'gas' => 'Token gas',
        'tv' => 'TV berlangganan', 'e-money' => 'Saldo e-money', 'paket-sms-telpon' => 'Paket SMS dan telepon',
        'masa-aktif' => 'Masa aktif kartu', 'aktivasi-perdana' => 'Aktivasi perdana', 'aktivasi-voucher' => 'Aktivasi voucher',
        'malaysia-topup' => 'Pulsa Malaysia', 'thailand-topup' => 'Pulsa Thailand', 'philippines-topup' => 'Pulsa Filipina',
        'singapore-topup' => 'Pulsa Singapura', 'bundling' => 'Paket bundling',
    ];

    public static function for(string $slug, string $name): string
    {
        return self::SLUGS[$slug] ?? $name;
    }
}
