<?php

namespace App\Support;

use App\Services\ServiceReadiness;

/**
 * Satu-satunya sumber daftar pertanyaan umum, dipakai halaman FAQ dan
 * JSON-LD FAQPage agar schema hanya menandai pertanyaan yang benar-benar tampil.
 */
class Faq
{
    /** @return array<string, string> Pertanyaan => jawaban. */
    public static function items(array $states): array
    {
        $orders = $states['Pembelian'] ?? 'Belum tersedia';
        $deposits = $states['Deposit'] ?? 'Belum tersedia';

        return [
            'Apa itu SakuStok?' => 'SakuStok adalah platform katalog produk digital dan API H2H untuk reseller.',
            'Bagaimana cara menghubungkan toko?' => 'Buka dokumentasi API H2H, buat kredensial untuk lingkungan yang sesuai, lalu simpan secret hanya di server toko Anda.',
            'Bagaimana cara menyinkronkan produk?' => 'Gunakan skrip sinkron katalog atau CSV dari halaman integrasi. Produk hanya tersedia setelah katalog pemasok dan pemetaan produk diaktifkan.',
            'Apakah transaksi tersedia sekarang?' => ServiceReadiness::describe('Pembelian', $orders)
                .($orders === 'Belum tersedia' ? ' Anda tetap dapat membaca panduan integrasi API.' : ' Periksa ketersediaan produk di panel.'),
            'Bagaimana cara mengisi saldo?' => ServiceReadiness::describe('Deposit', $deposits)
                .($deposits === 'Siap' ? ' Pilih Isi saldo di panel, lalu pilih metode pembayaran dan nominal. Saldo masuk setelah pembayaran terverifikasi.' : ' Jangan mengirim pembayaran di luar panel.'),
            'Bagaimana jika status transaksi tertunda?' => 'Periksa riwayat dengan referensi yang sama dan jangan mengulangi pesanan sebelum statusnya dipastikan.',
        ];
    }
}
