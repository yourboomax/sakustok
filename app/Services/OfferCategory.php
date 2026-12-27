<?php

namespace App\Services;

use Illuminate\Support\Str;

final class OfferCategory
{
    /** Label pemasok harus cocok utuh. Slug dan merek bukan bukti jenis produk. */
    public static function type(object $offer): ?string
    {
        foreach ([$offer->category, $offer->brand, $offer->product_name] as $text) {
            if (preg_match('/e[\s\p{Pd}._]*sim/iu', $text)) {
                return null;
            }
        }

        return match (Str::lower(Str::squish($offer->category))) {
            'game', 'games', 'top up game' => 'game',
            'pulsa', 'pulsa reguler', 'sms', 'telp', 'masa aktif' => 'pulsa',
            'data', 'internet', 'paket data', 'paket internet' => 'data',
            'ppob' => 'ppob',
            'streaming', 'tv', 'video', 'musik', 'music' => 'streaming',
            'voucher' => 'voucher',
            'sosial media', 'social media', 'media sosial' => 'social',
            'produk digital' => 'digital',
            default => null,
        };
    }
}
