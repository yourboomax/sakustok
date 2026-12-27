<?php

namespace App\Models;

use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupplierProduct extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['cost' => 'integer', 'is_active' => 'boolean', 'is_blocked' => 'boolean', 'terms' => 'array'];

    public function score(): HasOne
    {
        return $this->hasOne(SellerScore::class);
    }

    public function scopeAvailable(Builder $query): void
    {
        $query->where('is_active', true)->where('is_blocked', false)->where('cost', '>', 0)
            ->whereNotIn('supplier', SupplierRegistry::closed())
            ->orderByRaw(SupplierRegistry::RANK_SQL)->orderBy('priority')->orderBy('cost')->orderBy('id');
    }
}
