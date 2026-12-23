<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['needs_zone' => 'boolean', 'locked' => 'boolean', 'resume_on_sync' => 'boolean'];
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function price(): HasOne
    {
        return $this->hasOne(ProductPrice::class)->where('tier', 'public');
    }

    public function sellers(): HasMany
    {
        return $this->hasMany(SupplierProduct::class);
    }
}
