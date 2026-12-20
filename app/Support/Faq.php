<?php

namespace App\Support;

/**
 * Satu-satunya sumber daftar pertanyaan umum, dipakai halaman FAQ dan
 * JSON-LD FAQPage agar schema hanya menandai pertanyaan yang benar-benar tampil.
 */
class Faq
{
    /** @return array<string, string> Pertanyaan => jawaban. */
    public static function items(int $minimum, bool $ordersEnabled, bool $depositsEnabled): array
    {
        $status = app(\App\Services\ServiceReadiness::class);

        return [
            'Apa itu SakuStok?' => 'SakuStok adalah platform katalog produk digital dan API H2H untuk reseller.',
            'Bagaimana cara menghubungkan toko?' => 'Buka dokumentasi API H2H, buat kredensial untuk lingkungan yang sesuai, lalu simpan secret hanya di server toko Anda.',
            'Bagaimana cara menyinkronkan produk?' => 'Gunakan skrip sinkron katalog atau CSV dari halaman integrasi. Produk hanya tersedia setelah katalog pemasok dan pemetaan produk diaktifkan.',
            'Apakah transaksi tersedia sekarang?' => $ordersEnabled ? $status->message('Pembelian').' Periksa ketersediaan produk di panel.' : 'Pembelian belum tersedia. Anda tetap dapat membaca panduan integrasi API.',
            'Bagaimana cara mengisi saldo?' => $depositsEnabled ? $status->message('Deposit').' Jika tersedia, pilih Isi saldo di panel, lalu pilih metode pembayaran dan nominal mulai dari Rp'.number_format($minimum, 0, ',', '.').'. Saldo masuk setelah pembayaran terverifikasi.' : 'Deposit belum tersedia. Jangan mengirim pembayaran di luar panel.',
            'Bagaimana jika status transaksi tertunda?' => 'Periksa riwayat dengan referensi yang sama dan jangan mengulangi pesanan sebelum statusnya dipastikan.',
        ];
    }
}
