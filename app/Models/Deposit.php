<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Deposit extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['invoice_mac'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected $casts = ['amount' => 'integer', 'fee' => 'integer', 'expired_at' => 'datetime', 'paid_at' => 'datetime', 'needs_review' => 'boolean'];
}
