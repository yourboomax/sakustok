<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransactionAttempt extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['request' => 'array', 'raw_response' => 'array'];

    protected $hidden = ['request', 'raw_response'];
}
