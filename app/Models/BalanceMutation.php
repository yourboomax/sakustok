<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BalanceMutation extends Model
{
    public const LABELS = [
        'deposit' => 'Deposit', 'purchase' => 'Pembelian', 'refund' => 'Pengembalian', 'partial_refund' => 'Pengembalian sebagian', 'adjustment' => 'Koreksi admin',
        'transfer_out' => 'Transfer keluar', 'transfer_in' => 'Transfer masuk', 'voucher_hold' => 'Pembuatan voucher',
        'voucher_in' => 'Penukaran voucher', 'voucher_return' => 'Pengembalian voucher',
    ];

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'balance_after' => 'integer'];
}
