<?php

namespace App\Services;

use App\Models\User;

final class ActiveAccount
{
    /**
     * Panggil dalam transaksi basis data. Status dari awal permintaan dapat tertinggal
     * bila admin membekukan akun. Kunci bersama tetap mengizinkan pembelian paralel.
     */
    public static function lock(int $userId, bool $exclusive = false): User
    {
        $query = User::whereKey($userId);
        $user = ($exclusive ? $query->lockForUpdate() : $query->sharedLock())
            ->first(['id', 'role', 'status', 'email_verified_at', 'h2h_level']);
        if (! $user || $user->isFrozen() || ! $user->hasVerifiedEmail()) {
            throw new H2hException('13', 'Akun tidak dapat melakukan tindakan ini.', 403);
        }

        return $user;
    }
}
