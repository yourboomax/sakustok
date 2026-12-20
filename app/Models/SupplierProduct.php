<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SupplierProduct extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['cost' => 'integer', 'is_active' => 'boolean', 'is_blocked' => 'boolean'];

    public function score(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SellerScore::class);
    }

    public function scopeAvailable(Builder $query): void
    {
        $query->where('is_active', true)->where('is_blocked', false)->where('cost', '>', 0)
            ->orderBy('priority')->orderBy('cost')->orderBy('id');
    }
}
