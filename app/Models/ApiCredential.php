<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiCredential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['api_key_hash', 'api_key_prefix', 'secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'ip_whitelist' => 'array',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** Penanda formulir lama tanpa menyimpan kunci atau rahasia di browser. */
    public function formVersion(): string
    {
        return hash_hmac('sha256', json_encode([$this->id, $this->api_key_hash, $this->ip_whitelist,
            $this->webhook_url, $this->revoked_at], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
