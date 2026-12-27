<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Illuminate\Support\Str;

/**
 * Uji kontrak produk digital dengan paket dan target uji resmi Omnisaku. Tidak ada transaksi, mutasi
 * atau katalog SakuStok yang dibuat, jadi dapat dijalankan di server sebelum owner Omnisaku memilih
 * transaksi nyata.
 */
final class OmnisakuCheck
{
    private const PACKAGE = '1:UJIDIGITAL-1';

    private const SOLD_OUT = '2:UJIDIGITAL-2';

    public function __construct(private OmnisakuDriver $driver) {}

    /** @return array<string, bool> pemeriksaan => lolos */
    public function run(): array
    {
        if (config('partners.omnisaku.mode') !== 'sandbox' || ! OmnisakuDriver::configured()) {
            throw new H2hException('99', 'Pemeriksaan ini hanya untuk kunci uji. Pasang OMNISAKU_DIGITAL_MODE=sandbox dan OMNISAKU_DIGITAL_KEYS lebih dahulu.');
        }
        $offers = array_column($this->driver->pricelist(), null, 'buyer_sku_code');
        $base = 'SKS-UJI-'.Str::ulid();
        $paid = $this->request($base.'-1', 'uji@example.test');
        $first = $this->driver->transact($paid);

        return [
            'Katalog memuat modal asli dan ketersediaan' => ($offers[self::PACKAGE]['price'] ?? null) === 10000
                && $offers[self::PACKAGE]['seller_product_status'] && ($offers[self::SOLD_OUT]['seller_product_status'] ?? null) === false,
            'Pesanan berhasil seharga modal' => [$first['status'] ?? null, $first['price'] ?? null] === ['Sukses', 10000],
            'Kiriman ulang tidak membuat pesanan kedua' => $this->driver->transact($paid) === $first,
            'Status sama dengan jawaban pesanan' => $this->driver->status($paid, []) === $first,
            'Data akun dapat dibaca pemilik pesanan' => (bool) $this->driver->accounts($paid),
            'Referensi sama dengan isi berbeda tidak dianggap gagal' => isset($this->driver->transact($this->request($base.'-1', 'lain@example.test'))['error']),
            'Pesanan gagal dikenali' => ($this->driver->transact($this->request($base.'-2', 'gagal@example.test'))['status'] ?? null) === 'Gagal',
            'Pesanan yang masih diproses tetap menunggu' => ($this->driver->transact($this->request($base.'-3', 'proses@example.test'))['rc'] ?? null) === '03',
            'Stok habis ditolak sebelum pesanan dibuat' => ($this->driver->transact($this->request($base.'-4', 'uji@example.test', self::SOLD_OUT, 15000))['status'] ?? null) === 'Gagal',
            'Referensi yang belum tercatat dikenali' => $this->driver->status($this->request($base.'-5', 'uji@example.test'), []) === ['error' => 'not_found'],
        ];
    }

    private function request(string $reference, string $target, string $code = self::PACKAGE, int $maximum = 10000): array
    {
        return ['ref_id' => $reference, 'customer_no' => $target, 'buyer_sku_code' => $code, 'max_price' => $maximum,
            'destination' => $target, 'account' => SupplierRegistry::account(SupplierRegistry::OMNISAKU)];
    }
}
