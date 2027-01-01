<?php

namespace App\Support;

use App\Services\ServiceReadiness;

/**
 * Satu-satunya sumber daftar pertanyaan umum, dipakai halaman FAQ dan
 * JSON-LD FAQPage agar schema hanya menandai pertanyaan yang benar-benar tampil.
 */
class Faq
{
    /**
     * Lima pertanyaan pertama juga tampil di beranda, jadi status pembelian dan deposit harus ada di dalamnya.
     *
     * @return array<string, string> Pertanyaan => jawaban.
     */
    public static function items(array $states): array
    {
        $orders = $states['Pembelian'] ?? 'Belum tersedia';
        $deposits = $states['Deposit'] ?? 'Belum tersedia';

        return [
            'Bisa beli untuk diri sendiri tanpa punya toko?' => 'Bisa. Daftar gratis, verifikasi email, lalu gunakan saldo untuk membeli pulsa, paket data, token listrik, voucher, atau top up game. Anda tidak perlu menjadi reseller atau menghubungkan aplikasi.',
            'Bisa memakai akun yang sama untuk jualan?' => 'Bisa. Gunakan kalkulator harga jual, isi nama toko di profil, dan cetak struk dari pesanan yang berhasil. Jika Anda mengelola toko online atau server pulsa, sambungkan aplikasi melalui API H2H.',
            'Apa beda harga Basic dan Spesial?' => 'Akun baru mulai di level Basic. Satu pesanan API Production yang sukses membuka harga Spesial untuk pesanan API berikutnya. Pesanan dengan kunci Development tidak dihitung. Harga kedua level dapat dibandingkan di Daftar Harga setelah masuk.',
            'Apakah pembelian sudah dapat dilakukan?' => ServiceReadiness::describe('Pembelian', $orders)
                .($orders === 'Belum tersedia' ? ' Dokumentasi dan kunci Development sudah dapat dipakai untuk menyiapkan integrasi.' : ' Ketersediaan setiap SKU ada di Daftar Harga.'),
            'Bagaimana cara isi saldo deposit?' => ServiceReadiness::describe('Deposit', $deposits)
                .($deposits === 'Siap' ? ' Buka menu Deposit, pilih metode pembayaran, lalu isi nominal. Periksa total bayar dan saldo yang akan masuk sebelum membuat tagihan. Saldo masuk setelah pembayaran terverifikasi.' : ' Jangan mengirim pembayaran tanpa tagihan dari akun SakuStok Anda.'),
            'Bagaimana cara menghubungkan toko atau server pulsa?' => 'Masuk, buka Pengaturan API, lalu buat kunci Development untuk membangun integrasi. Setelah alur pesanan selesai, buat kunci Production dan daftarkan IP server Anda. Format request, response, dan callback ada di dokumentasi API.',
            'Di mana saya mendapat API key?' => 'Verifikasi email, klik foto profil, lalu buka Pengaturan API. Pilih Development atau Production. API key dan secret hanya tampil sekali, jadi simpan keduanya di server Anda.',
            'Bagaimana cara menyamakan produk dan harga di toko saya?' => 'Ambil daftar harga lewat GET /products atau unduh CSV dari akun Anda. Skrip sinkron katalog untuk PHP tersedia di dokumentasi API. Gunakan SKU sebagai kunci produk dan tampilkan hanya SKU berstatus aktif.',
            'Apa yang terjadi jika level Spesial memesan lewat web?' => 'Pesanan lewat web memakai harga Basic. Level Spesial dicabut saat saldo terpotong, termasuk bila pesanan kemudian gagal. Hanya admin yang dapat memulihkannya. Membuka dashboard, mengisi saldo, dan melihat riwayat tidak mengubah level.',
            'Apa yang harus dilakukan saat status masih pending?' => 'Pending berarti pesanan diterima dan masih diproses. Periksa riwayat atau panggil cek status dengan ref_id yang sama. Jangan membuat pesanan baru sebelum status akhirnya keluar.',
            'Mengapa saldo masuk bisa berbeda dari jumlah yang saya bayar?' => 'Biaya admin, biaya kanal pembayaran, dan kode unik bila ada menambah total bayar. Kode unik membedakan tagihan dan tidak menambah saldo. Potongan layanan mengurangi nominal yang masuk ke saldo. Setiap komponen tampil sebelum Anda menyetujui pembayaran.',
            'Apakah saldo deposit bisa ditarik?' => 'Saldo deposit digunakan untuk membeli produk dan tidak dapat ditarik tunai atau dicairkan ke rekening. Jika pesanan dipastikan gagal, harga pesanan otomatis kembali ke saldo SakuStok. Hubungi kami bila pembayaran tidak sesuai.',
        ];
    }
}
