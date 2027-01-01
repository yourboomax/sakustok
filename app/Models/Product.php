<?php

namespace App\Models;

use App\Support\GameRegion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Impor katalog dan formulir admin sama-sama lewat sini, jadi paket regional tidak pernah tersimpan tanpa wilayah.
        // Wilayah dari katalog pemasok tidak ditimpa tebakan dari nama, juga saat admin merapikan namanya.
        static::saving(function (Product $product) {
            if ($product->isDirty(['name', 'brand']) && ! $product->isDirty('region')
                && ! ($product->exists && $product->sellers()->whereNotNull('terms')->exists())) {
                $product->region = GameRegion::detect($product->brand, (string) $product->name, (string) $product->sku);
            }
        });
    }

    protected function casts(): array
    {
        return ['needs_zone' => 'boolean', 'locked' => 'boolean', 'resume_on_sync' => 'boolean', 'min_qty' => 'integer', 'max_qty' => 'integer', 'nominal' => 'array'];
    }

    /** Harga, modal dan marginnya berlaku untuk 1.000 satuan, dan pembeli menentukan jumlahnya. */
    public function perThousand(): bool
    {
        return $this->min_qty !== null;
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
