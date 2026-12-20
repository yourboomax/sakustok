<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SellerScore extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['attempts' => 'integer', 'successes' => 'integer', 'failures' => 'integer',
        'avg_final_seconds' => 'integer', 'score' => 'integer', 'scored_at' => 'datetime'];
}
