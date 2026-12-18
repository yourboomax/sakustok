<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiCredential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['api_key_hash', 'api_key_prefix', 'secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'ip_whitelist' => 'array', 'last_used_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
