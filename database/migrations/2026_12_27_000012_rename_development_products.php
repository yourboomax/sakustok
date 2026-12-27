<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SKU Development memakai awalan DEV. Baris lama diganti kodenya, bukan dibuat ulang, supaya riwayat pesanan
 * tetap terhubung ke produk yang sama. Pemasangan tanpa SKU ini tidak berubah.
 */
return new class extends Migration
{
    private const NAMES = [
        'SUCCESS' => ['Uji berhasil', 'Transaksi berhasil'], 'FAILED' => ['Uji gagal', 'Transaksi gagal'],
        'PENDING' => ['Uji tertunda', 'Transaksi pending'], 'TIMEOUT' => ['Uji koneksi terputus', 'Koneksi terputus'],
    ];

    public function up(): void
    {
        $this->rename('TEST-', 'DEV-', 1, 'Development');
    }

    public function down(): void
    {
        $this->rename('DEV-', 'TEST-', 0, 'Sandbox');
    }

    private function rename(string $from, string $to, int $name, string $brand): void
    {
        DB::transaction(function () use ($from, $to, $name, $brand) {
            DB::table('categories')->where('slug', 'sandbox')->update(['name' => $brand]);
            foreach (self::NAMES as $code => $names) {
                $id = DB::table('products')->where('environment', 'sandbox')->where('sku', $from.$code)->value('id');
                if ($id === null) {
                    continue;
                }
                DB::table('products')->where('id', $id)->update(['sku' => $to.$code, 'name' => $names[$name], 'brand' => $brand]);
                DB::table('supplier_products')->where('product_id', $id)->where('supplier', 'sandbox')
                    ->where('buyer_sku_code', $from.$code)->update(['buyer_sku_code' => $to.$code]);
            }
        });
    }
};
