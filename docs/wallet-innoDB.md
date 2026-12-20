# Audit mutasi saldo

Jalankan ulang workflow **Audit saldo** di GitHub Actions. Setiap job membuat MySQL 8.4 baru di runner Linux dengan akun khusus schema uji. Jangan arahkan tes ini ke database bersama karena RaceTestCase menjalankan migrasi ulang dan rollback. Alur lengkap ada di `.github/workflows/wallet.yml`.

- WalletRaceTest menahan transaksi pertama sampai proses PHP kedua membaca snapshot lama melalui koneksi berbeda. Dua kredit Rp13.000 dan Rp7.000 menghasilkan Rp20.000. Dua debit Rp12.000 menyisakan Rp8.000 dengan satu penolakan kode 20. Refund mengembalikan Rp20.000. Pengulangan debit atau refund dengan referensi sama harus rollback.
- SupplierRaceTest menyimulasikan SQLSTATE 40001 setelah insert refund. Percobaan ulang harus menyisakan satu debit, satu refund, satu POST palsu dan satu baris webhook. Saldo berurutan Rp20.000, Rp500, Rp20.000.
- Suite SQLite menguji trigger kehilangan saldo, overflow, format respons Digiflazz dan HTTP 429. Hanya kasus konkurensi InnoDB yang membutuhkan MySQL.

Uji ini tidak mengukur throughput atau memaksa deadlock fisik. Tidak ada pengiriman ke penyedia atau webhook nyata. Tidak perlu variabel produksi baru atau migrasi maju. Jalur rollback indeks riwayat memulihkan indeks pendukung foreign key jika InnoDB sudah melepasnya.
