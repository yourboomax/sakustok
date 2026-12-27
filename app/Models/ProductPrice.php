<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPrice extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['price' => 'integer', 'min_margin' => 'integer', 'markup_bps' => 'integer', 'special_bps' => 'integer', 'special_price' => 'integer'];
}
