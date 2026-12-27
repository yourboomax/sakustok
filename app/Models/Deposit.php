<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Deposit extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['invoice_mac', 'quote_id', 'payment_data', 'reserved_total', 'merchant_fee', 'checkout_url',
        'manual_proof', 'manual_proof_hash', 'manual_receipt_hash', 'manual_approval_id'];

    /** Bukti manual yang menunggu admin masuk antrean operasional tanpa memicu alert konflik. */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->where('needs_review', true)
            ->orWhere(fn ($pending) => $pending->where('status', 'unpaid')->whereNotNull('manual_submitted_at')));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected $casts = ['amount' => 'integer', 'fee' => 'integer', 'admin_fee' => 'integer', 'merchant_fee' => 'integer',
        'unique_code' => 'integer', 'reserved_total' => 'integer',
        'deduction_bps' => 'integer', 'deduction' => 'integer', 'terms_accepted_at' => 'datetime', 'manual_submitted_at' => 'datetime', 'expired_at' => 'datetime', 'paid_at' => 'datetime', 'needs_review' => 'boolean'];
}
