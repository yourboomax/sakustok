<?php

namespace App\Services\Suppliers;

use Closure;

/** Pemasok HTTP yang memeriksa izin kirim tepat sebelum permintaan keluar. */
interface GuardedDriver extends SupplierDriver
{
    /** Null berarti izin ditolak dan tidak ada permintaan yang dikirim. */
    public function sendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array;
}
