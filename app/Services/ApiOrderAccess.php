<?php

namespace App\Services;

use App\Models\ApiCredential;

/** Identitas permintaan yang sudah diverifikasi middleware, tanpa kunci asli atau rahasia. */
final readonly class ApiOrderAccess
{
    public function __construct(private string $digest, private string $ip) {}

    /** Panggil setelah mengunci akun dan sebelum mengunci produk. */
    public function lock(int $userId, string $mode): void
    {
        $key = ApiCredential::where('user_id', $userId)->where('mode', $mode)->sharedLock()
            ->first(['mode', 'api_key_hash', 'revoked_at', 'ip_whitelist']);
        if (! $key || $key->mode !== $mode || $key->isRevoked() || ! hash_equals($key->api_key_hash, $this->digest)) {
            throw new H2hException('13', 'Akses API ditolak.', 401);
        }
        if ($mode === 'production' && ! in_array($this->ip, $key->ip_whitelist ?? [], true)) {
            throw new H2hException('12', 'IP belum terdaftar.', 403);
        }
    }
}
