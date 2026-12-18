<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BalanceMutation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'balance_after' => 'integer'];
}
