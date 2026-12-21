<?php

namespace App\Support;

/**
 * Saklar aktivasi deposit, terpisah dari syarat pembelian/produk.
 *
 * Kesiapan teknis TriPay menentukan apakah saklar boleh dinyalakan; saklar itu sendiri
 * keputusan admin yang dicatat di tabel settings. Bawaan (belum ada baris) adalah mati,
 * jadi deposit hanya terbuka setelah admin menyalakannya secara eksplisit.
 */
class DepositActivation
{
    public const SETTING = 'deposits_activation';

    public const ON = 'on';

    public const OFF = 'off';
}
