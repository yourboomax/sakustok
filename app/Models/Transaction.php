<?php

namespace App\Models;

use App\Services\ApprovalGrant;
use App\Services\IntegrityKey;
use App\Services\Suppliers\SerialNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Transaction extends Model
{
    protected $guarded = ['id'];

    /** Belanja bersih. Pesanan yang terkirim sebagian mengembalikan sebagian harganya. */
    public const NET_PRICE = 'transactions.price - transactions.refunded_amount';

    protected $hidden = ['service_snapshot', 'extra_data', 'buyer_hash', 'send_token', 'cost', 'max_cost', 'refunded_cost', 'needs_review', 'supplier_product_id', 'sn_release_hash', 'sn_approval_id', 'evidence_count', 'conflict_at'];

    protected $casts = ['price' => 'integer', 'cost' => 'integer', 'max_cost' => 'integer', 'needs_review' => 'boolean', 'finalized_at' => 'datetime',
        'service_snapshot' => 'array', 'extra_data' => 'encrypted', 'quantity' => 'integer', 'delivered_quantity' => 'integer', 'refunded_amount' => 'integer', 'refunded_cost' => 'integer'];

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

    /** Merek untuk logo di daftar panjang. Subkueri menjaga jumlah kueri halaman tetap sama. */
    public function scopeWithServiceBrand(Builder $query): void
    {
        $query->addSelect(['service_brand' => Product::withTrashed()->select('brand')->whereColumn('products.id', 'transactions.product_id')]);
    }

    /**
     * SN untuk member, API, CSV dan webhook. Data lama juga diperiksa ulang dengan kebijakan SN
     * terbaru, sehingga SN yang tersimpan sebelum validator diperketat tidak lolos ke publik.
     * Pengecualian hanya untuk SN asli pemasok yang dilepas lewat persetujuan dua admin.
     */
    public function memberSn(): ?string
    {
        $sn = $this->sn;
        if ($this->status !== 'success' || ! is_string($sn) || $sn === '') {
            return null;
        }
        if ($this->sn_approval_id !== null || $this->sn_release_hash !== null || $this->cost > $this->max_cost) {
            return ApprovalGrant::serialReleased($this, $sn) ? $sn : null;
        }

        return $this->inspectSerial($sn)[0];
    }

    /**
     * Pemeriksaan SN dengan konteks produk pesanan. Jenis produk hanya memengaruhi aksara non-Latin,
     * jadi kategori tidak dibaca untuk SN ASCII.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function inspectSerial(mixed $sn): array
    {
        $type = null;
        if (is_string($sn) && preg_match('/[^\x00-\x7F]|^ADMIN-/i', $sn)) {
            // Daftar pesanan memuat relasinya lebih dahulu, jadi tidak ada kueri per baris.
            $type = $this->relationLoaded('product') && $this->product?->relationLoaded('category')
                ? $this->product->category?->type
                : DB::table('categories')->join('products', 'products.category_id', '=', 'categories.id')
                    ->where('products.id', $this->product_id)->value('categories.type');
        }

        return SerialNumber::inspect($sn, $type);
    }

    /** Tanda pelepasan SN, terikat ke pesanan ini. Tidak dapat dibuat tanpa APP_KEY. */
    public function serialMac(string $sn): string
    {
        return IntegrityKey::mac('sn.proposal', $this->id.'|'.$sn);
    }

    public function returnedPrice(): int
    {
        return $this->status === 'failed' ? $this->price : (int) $this->refunded_amount;
    }

    public function quantityData(): array
    {
        return $this->quantity === null ? [] : [
            'quantity' => $this->quantity, 'delivered_quantity' => $this->delivered_quantity,
            'refunded_amount' => $this->returnedPrice(),
        ];
    }

    public function memberData(): array
    {
        return [
            ...$this->only(['trx_id', 'ref_id', 'sku', 'destination', 'zone', 'price', 'status']),
            ...$this->quantityData(),
            'sn' => $this->memberSn(),
            'message' => $this->message,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
