<?php

namespace App\Services\Suppliers;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

/**
 * Izin kirim diputuskan di bawah kunci sesi pesanan. Callback seller terdahulu pada pesanan yang
 * sama menunggu kunci itu, sehingga bukti yang baru tiba selalu terlihat sebelum kiriman berikutnya.
 */
trait GuardsSend
{
    /** @param  Closure(Closure(PendingRequest): void): array  $send */
    private function guarded(int $orderId, DigiflazzSendLock $lock, Closure $allowed, Closure $send): ?array
    {
        $cancelled = new RuntimeException('Pengiriman dibatalkan.');
        try {
            return $send(function (PendingRequest $client) use ($lock, $orderId, $allowed, $cancelled) {
                $client->beforeSending(function () use ($lock, $orderId, $allowed, $cancelled) {
                    if (! $lock->permit($orderId, $allowed)) {
                        throw $cancelled;
                    }
                })->withOptions(['progress' => static function ($total, $received, $size, $uploaded) use ($lock) {
                    // Callback boleh menyimpan bukti segera setelah transport mulai mengunggah.
                    if ($uploaded > 0) {
                        $lock->release();
                    }
                }]);
            });
        } catch (RuntimeException $exception) {
            if ($exception !== $cancelled) {
                throw $exception;
            }

            return null;
        } finally {
            // Termasuk pembatalan, gagal koneksi dan handler tanpa progress.
            $lock->release();
        }
    }
}
