# Favorit dan beli lagi

Di menu **Beli**, cari nama atau SKU lalu tekan Enter. Di **Daftar harga**, pilih kategori, layanan, dan Tampilkan. Gunakan **Simpan favorit** untuk menandai produk. **Favorit saya** tersedia di kedua halaman dan hanya menampilkan pilihan akun yang masuk. Produk nonaktif tetap bisa dihapus dari favorit.

Di **Riwayat**, pilih **Beli lagi** pada transaksi berhasil. Tautan hanya membawa ID transaksi. Periksa tujuan, zona, harga sekarang, dan saldo. Centang persetujuan lalu pilih Bayar. Gunakan **Periksa lagi** atau Escape untuk kembali mengedit. Hanya **Ya, bayar sekarang** yang mengirim pesanan baru. Bila harga berubah, tinjau ulang. Cek riwayat sebelum mencoba lagi jika koneksi terputus. Jangan ulangi transaksi pending.

## Rilis

Jalankan migrasi tambahan 2026_12_20_174500_create_product_favorites_table sebelum mengaktifkan kode baru. Tidak ada pengisian data awal. Rollback migrasi menghapus tabel product_favorites beserta pilihan member. Kembalikan kode lebih dahulu bila perlu rollback.

## Uji

Gunakan lingkungan testing, SQLite terisolasi, driver mock, dan php artisan test --filter=ResellerTest. Uji memeriksa kepemilikan akun, filter dan paginasi, penolakan transaksi pending, validasi checkout, saldo, mutasi, antrean, dan pengiriman berulang dengan referensi sama.
