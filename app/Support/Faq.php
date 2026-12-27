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
            'Apa itu SakuStok?' => 'SakuStok adalah server H2H pulsa, paket data, PPOB, voucher, dan top up game. Reseller dapat bertransaksi lewat web atau menyambungkan server dan aplikasinya ke API. Keduanya memakai satu saldo deposit.',
            'Apa beda harga Basic dan Spesial?' => 'Akun baru mulai di level Basic. Satu pesanan API produksi yang sukses membuka harga Spesial untuk pesanan API berikutnya. Transaksi sandbox tidak dihitung. Harga tiap produk bisa dibandingkan di Daftar Harga setelah masuk.',
            'Apa yang terjadi jika saya memesan manual?' => 'Pesanan panel memakai harga Basic. Jika level Anda Spesial, pesanan manual mencabutnya saat saldo terpotong, termasuk bila pesanan kemudian gagal. Hanya admin yang dapat memulihkannya. Membuka panel, mengisi saldo, dan melihat riwayat tidak mengubah level.',
            'Di mana saya mendapat API key?' => 'Masuk dan verifikasi email. Klik avatar, pilih Edit Profile, lalu Pengaturan API. Pilih Development untuk uji coba atau Production untuk toko aktif. Simpan API key dan secret di server saat pertama kali ditampilkan.',
            'Bagaimana cara menghubungkan toko?' => 'Buka dokumentasi API H2H, buat kredensial untuk lingkungan yang sesuai, lalu simpan secret hanya di server toko Anda.',
            'Bagaimana cara menyinkronkan produk?' => 'Gunakan skrip sinkron katalog atau CSV dari halaman integrasi. Produk hanya tersedia setelah katalog pemasok dan pemetaan produk diaktifkan.',
            'Apakah transaksi tersedia sekarang?' => ServiceReadiness::describe('Pembelian', $orders)
                .($orders === 'Belum tersedia' ? ' Anda tetap dapat membaca panduan integrasi API.' : ' Periksa ketersediaan produk di panel.'),
            'Bagaimana cara mengisi saldo?' => ServiceReadiness::describe('Deposit', $deposits)
                .($deposits === 'Siap' ? ' Pilih Isi saldo di panel, metode pembayaran, dan nominal. Periksa total bayar serta saldo yang akan masuk sebelum membuat tagihan. Saldo masuk setelah pembayaran terverifikasi.' : ' Jangan mengirim pembayaran di luar panel.'),
            'Mengapa saldo masuk bisa berbeda dari jumlah yang saya bayar?' => 'Biaya admin, biaya kanal pelanggan, dan kode unik bila ada menambah total bayar. Kode unik membedakan tagihan dan tidak menambah saldo. Potongan layanan mengurangi nominal yang masuk ke saldo. Anda dapat melihat setiap komponen sebelum menyetujui pembayaran.',
            'Apakah saldo deposit bisa ditarik?' => 'Saldo deposit digunakan untuk membeli produk dan tidak dapat ditarik tunai atau dicairkan ke rekening. Jika pesanan dipastikan gagal, harga pesanan otomatis kembali ke saldo SakuStok. Hubungi admin bila pembayaran tidak sesuai.',
            'Bagaimana jika status transaksi tertunda?' => 'Periksa riwayat dengan referensi yang sama dan jangan mengulangi pesanan sebelum statusnya dipastikan.',
        ];
    }
}
