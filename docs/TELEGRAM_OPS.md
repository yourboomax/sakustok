# Notifikasi operasional Telegram

Pengiriman mati secara bawaan. Fitur ini hanya membaca data internal. Perintah tidak menyegarkan saldo pemasok, memproses transaksi, mengubah deposit atau mengaktifkan pembayaran.

## Verifikasi di lingkungan terisolasi

1. Gunakan basis data dan cache khusus nonproduksi, data sintetis dan driver mock. Terapkan migrasi dengan `/Applications/XAMPP/xamppfiles/bin/php artisan migrate`. Tabel baru `telegram_ops` menyimpan hasil per lingkungan. Migrasi balik menghapus riwayat deduplikasi.
2. Jalankan `/Applications/XAMPP/xamppfiles/bin/php artisan test --filter=TelegramOpsTest` dengan SQLite pengujian. Tes memakai handler Guzzle palsu dan memblokir permintaan Laravel yang tidak didaftarkan.
3. Isi ambang yang telah disetujui di konfigurasi privat. Semua nilai berikut harus bilangan bulat positif. Tidak ada nilai bawaan.

| Variabel | Arti |
| --- | --- |
| TELEGRAM_OPS_MINIMUM_RP | Peringatan bila saldo tercatat lebih rendah dari nilai rupiah ini |
| TELEGRAM_OPS_FRESH_MINUTES | Usia maksimum catatan saldo dalam menit |
| TELEGRAM_OPS_ORDER_MINUTES | Usia maksimum pesanan pending mode production di lingkungan aktif |
| TELEGRAM_OPS_DEPOSIT_MINUTES | Toleransi sejak tenggat unpaid atau pembaruan terakhir deposit yang perlu ditinjau |
| TELEGRAM_OPS_COOLDOWN_MINUTES | Jeda setelah pemulihan sebelum peringatan kategori yang sama boleh muncul lagi |

4. Jalankan `/Applications/XAMPP/xamppfiles/bin/php artisan h2h:telegram --dry-run` tanpa token. Pratinjau menunjukkan perubahan yang memenuhi syarat insiden tanpa menulis atau mengirim. Jeda transport tidak diterapkan di pratinjau.
5. Mode mock, testing dan pengujian otomatis memblokir pengiriman nyata meski konfigurasi lengkap. Jangan mengubah mode transaksi demi pengujian. Hanya untuk lingkungan live yang sudah disetujui, gunakan bot dengan izin kirim ke percakapan privat operator. Masukkan `TELEGRAM_OPS_TOKEN` dan ID numerik `TELEGRAM_OPS_CHAT` lewat secret manager atau .env privat. Aktifkan dengan `TELEGRAM_OPS_ENABLED=true`. Lindungi cache konfigurasi, matikan debug serta perekaman URL dan isi HTTP di APM. Jangan menampilkan konfigurasi atau menaruh rahasia di argumen shell. Perbarui cache konfigurasi sesuai prosedur server dan mulai ulang scheduler yang berjalan lama.
6. Scheduler Laravel yang sudah ada menjalankan perintah di latar setiap menit. Gunakan satu penjadwal dengan `artisan schedule:run` per menit atau `artisan schedule:work`. Pastikan tugas lain aman sebelum menjalankan scheduler di lingkungan uji. Periksa `artisan h2h:telegram --status` untuk waktu pemeriksaan, hasil pengiriman terakhir, waktu sukses, insiden yang sudah diumumkan (`open`), percobaan (`attempts`) dan akhir jeda (`next`, waktu Unix). Pada hosting dengan cron setiap lima atau enam menit, pemeriksaan mengikuti interval cron. Alarm pemindaian terpisah muncul bila bukti tidak valid atau lebih lama dari sepuluh menit. Pantau cron secara terpisah karena proses yang berhenti tidak bisa memberi peringatan.

## Interpretasi dan penghentian

Kesiapan Pembelian dan Deposit mengikuti monitoring #37 hanya di mode live. Aturan dan jendela waktu laporan tersebut tetap berlaku secara independen dari ambang khusus notifikasi. Data usang atau belum terverifikasi menghasilkan peringatan data tersendiri. Pemulihan data menandakan bukti tersedia lagi. Gangguan layanan hanya pulih ketika status Siap. Saldo harus valid, sesuai lingkungan dan cukup baru. Setiap kategori merangkum seluruh kasus, sehingga pemulihan menunggu kasus terakhir selesai.

Satu pemeriksaan menggabungkan perubahan dalam satu pesan. Sesuai [sendMessage](https://core.telegram.org/bots/api#sendmessage), sukses memerlukan respons OK dengan Message. Kegagalan jaringan, HTTP 408, 5xx dan 429 dapat dicoba hingga tiga kali total per perubahan melalui jadwal berikutnya. Seluruh pengiriman ditunda setidaknya semenit dan mengikuti [retry_after](https://core.telegram.org/bots/api#responseparameters) bila lebih lama. Penolakan permanen menghentikan percobaan untuk perubahan itu. Setelah batas tercapai, periksa penerimaan dan perbaiki konfigurasi. Jalankan `artisan h2h:telegram --retry-failed` untuk membuka kembali anggaran percobaan yang habis tanpa langsung mengirim. Tunggu hingga jeda 429 selesai sebelum menjalankannya. Pemeriksaan berikutnya mengevaluasi ulang kondisi terkini. Jika koneksi terputus sesudah server menerima pesan, pengulangan dapat menghasilkan duplikat.

Untuk mematikan, set `TELEGRAM_OPS_ENABLED=false`, segarkan konfigurasi dan mulai ulang scheduler yang berjalan lama. Periksa status Nonaktif. Pengiriman yang sudah berjalan dapat selesai. Cabut akses bot dan hapus rahasia privat bila integrasi dihentikan.
