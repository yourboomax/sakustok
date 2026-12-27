<?php

namespace App\Services\Suppliers;

/**
 * Pemasok yang tidak mengirim callback ke SakuStok. Upaya yang mungkin sudah terkirim dibaca
 * statusnya dan tidak pernah masuk lagi ke jalur kirim biasa.
 */
interface TracksOrders
{
    /** @param  array  $accepted  respons terakhir yang tersimpan untuk upaya ini */
    public function status(array $request, array $accepted): array;
}
