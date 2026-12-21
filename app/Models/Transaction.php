<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['buyer_hash', 'send_token', 'cost', 'max_cost', 'needs_review', 'supplier_product_id'];

    protected $casts = ['price' => 'integer', 'cost' => 'integer', 'max_cost' => 'integer', 'needs_review' => 'boolean', 'finalized_at' => 'datetime'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(TransactionAttempt::class);
    }

    public function memberData(): array
    {
        return [
            ...$this->only(['trx_id', 'ref_id', 'sku', 'destination', 'zone', 'price', 'status', 'sn', 'message']),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
