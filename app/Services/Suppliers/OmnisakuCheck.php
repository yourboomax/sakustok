<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Illuminate\Support\Str;

/**
 * Pemeriksaan kontrak H2H dengan paket dan target Development resmi Omnisaku. Tidak ada transaksi, mutasi atau
 * katalog SakuStok yang dibuat, jadi dapat dijalankan di server yang sudah memakai kunci nyata.
 */
final class OmnisakuCheck
{
    /** Kode => [jenis, wilayah, modal, tujuan, zona]. Versi isian mengikuti rumus Omnisaku untuk paket Development. */
    private const PACKAGES = [
        1 => ['GAME', 'game', 'id', '123456789', '1234'], 4 => ['PPOB', 'ppob', 'id', '081234567890', null], 7 => ['SOSMED', 'sosmed', null, 'akunpublik', null],
        8 => ['DIGITAL', 'digital', null, 'reseller@example.com', null],
    ];

    public function __construct(private OmnisakuDriver $driver) {}

    /** @return array<string, bool> pemeriksaan => lolos */
    public function run(): array
    {
        $mode = config('partners.omnisaku.mode');
        // Hanya proses ini yang memakai kunci Development. Konfigurasi server tidak berubah.
        config(['partners.omnisaku.mode' => 'sandbox']);
        try {
            if (! OmnisakuDriver::configured()) {
                throw new H2hException('99', 'Kunci Development Omnisaku belum tersedia. Pasang OMNISAKU_KEYS lebih dahulu.');
            }

            return $this->check();
        } finally {
            config(['partners.omnisaku.mode' => $mode]);
        }
    }

    private function check(): array
    {
        try {
            $offers = array_column(iterator_to_array($this->driver->pricelist(), false), null, 'buyer_sku_code');
        } catch (H2hException) {
            return ['Katalog memuat semua jenis produk' => false];
        }
        $base = 'SKS-DEV-'.Str::ulid();
        $results = ['Katalog memuat semua jenis produk' => ! isset($offers['error'])];
        foreach (self::PACKAGES as $id => [$name, $type, $region, $target, $zone]) {
            $code = $id.':UJI'.$name.'-'.$id;
            $offer = $offers[$code] ?? null;
            if ($offer === null) {
                $results['Paket '.$type.' tersedia di katalog'] = false;

                continue;
            }
            $request = fn (string $suffix, string $destination) => ['ref_id' => $base.'-'.$id.$suffix, 'customer_no' => $destination.$zone, 'buyer_sku_code' => $code,
                'max_price' => $offer['price'], 'destination' => $destination, 'zone' => $zone, 'terms' => $offer['terms'],
                ...($type === 'sosmed' ? ['quantity' => 1000] : []),
                'account' => SupplierRegistry::account(SupplierRegistry::OMNISAKU)];
            $paid = $request('A', $target);
            $first = $this->driver->transact($paid);
            $results['Pesanan '.$type.' berhasil seharga modal'] = [$first['status'] ?? null, $first['price'] ?? null] === ['Sukses', $offer['price']]
                && $offer['terms']['region'] === $region;
            $results['Kiriman ulang '.$type.' tidak membuat pesanan kedua'] = $this->driver->transact($paid) === $first;
            $results['Status '.$type.' sama dengan jawaban pesanan'] = $this->driver->status($paid, []) === $first;
            if ($type === 'sosmed') {
                $partial = $this->driver->transact($request('B', 'akun0004'));
                $results['Jumlah terkirim dan modal kembali sebagian sesuai'] = [$partial['status'] ?? null, $partial['delivered_quantity'] ?? null, $partial['refunded_amount'] ?? null]
                    === ['Sukses', 500, intdiv($offer['price'], 2)];
            }
            if ($type === 'digital') {
                $results['Data akun dapat dibaca pemilik pesanan'] = (bool) $this->driver->accounts($paid);
            }
            if ($type === 'ppob') {
                $results['Nomor seri ikut terbaca'] = filled($first['sn'] ?? null);
                $results['Pesanan gagal hanya final setelah modal kembali'] = ($this->driver->transact($request('B', '081234560001'))['status'] ?? null) === 'Gagal';
                $results['Pesanan yang masih diproses tetap menunggu'] = ($this->driver->transact($request('C', '081234560002'))['rc'] ?? null) === '03';
                $results['Referensi sama dengan isi berbeda tidak dianggap gagal'] = isset($this->driver->transact($request('A', '081234567891'))['error']);
                $results['Referensi yang belum tercatat dikenali'] = $this->driver->status($request('D', $target), []) === ['error' => 'not_found'];
            }
            if ($type === 'game') {
                $results['Nama pemain dapat dicek'] = filled($this->driver->nickname($code, $offer['terms'], $target, $zone));
                $results['Akun yang tidak ada dikenali'] = $this->driver->nickname($code, $offer['terms'], '987654321', $zone) === null;
            }
        }

        return $results;
    }
}
