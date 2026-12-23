# Verifikasi pembelian dan deposit

Buka Pusat monitoring sebagai admin. Kedua kartu menilai operasi produksi dari catatan lokal. Membuka halaman tidak memanggil pemasok, menjalankan pemindaian, mencatat rekonsiliasi, mengirim ulang pesanan atau mengubah saldo. Daftar kasus memakai ID internal di lingkungan saat ini.

- **Terhambat** berarti ada kendala yang diketahui. Telusuri tindakan pada baris terkait.
- **Belum terverifikasi** berarti bukti belum lengkap, usang atau waktu tidak sesuai. Antrean kosong bukan bukti worker aktif.
- **Siap** berarti seluruh indikator lolos berdasarkan bukti terakhir. Ini bukan jaminan layanan eksternal saat ini atau izin otomatis untuk mengaktifkan layanan.

FAQ di beranda, halaman `/faq`, data terstruktur FAQ dan `/status` memakai ringkasan publik yang sama. **Belum tersedia** berarti gerbang layanan tertutup atau aplikasi di luar mode produksi. Cache 30 detik hanya memuat dua status dan waktu pemeriksaan. Perubahan gerbang, kesesuaian mode basis data atau ketersediaan SKU layak jual terakhir memisahkan hasil cache. Bukti operasional lain bisa tertinggal hingga 30 detik dibanding kartu admin. Setelah jeda, periksa kedua halaman dan pastikan formulir atau reservasi baru memang tertutup.

## Sebelum pembukaan

Mulai dari [verifikasi instalasi dan pemulihan](verifikasi-instalasi.md). Simpan bukti rilis dan hasil pemeriksaan jurnal secara terpisah dari keputusan pembukaan layanan.

1. Di lingkungan uji terisolasi, jalankan `php artisan test` dan `npm run build`. Periksa FAQ, halaman beli, isi saldo, dan monitoring pada layar kecil dan besar. Gunakan data sintetis dan pemasok tiruan. Jangan membuat transaksi nyata untuk menghijaukan indikator.
2. Konfirmasi mode aplikasi dan basis data yang sesuai. Jangan mengganti penanda mode pada basis data lama. Pembelian memerlukan konfigurasi produksi dan callback Digiflazz. Penerbitan tagihan baru terpisah dari kredensial pembelian. Periksa mode live, konfigurasi produksi TriPay tanpa spasi, saklar dan metode aktif. Verifikasi kedua callback di server privat. Jangan menaruh nilai kunci di tiket atau tangkapan layar.
3. Pastikan worker dan scheduler memakai cache bersama dengan awalan khusus lingkungan. Muat ulang worker setelah rilis. Periksa cron, waktu server, tugas pemeriksaan status dan kedaluwarsa serta pemindaian mutasi (maksimal 10 menit). Verifikasi pekerjaan selesai di antrean transactions dan poller dalam 30 menit, pekerjaan database tertahan lebih dari 10 menit serta kegagalan 24 jam terakhir. Deposit diproses langsung melalui callback dan tidak bergantung pada worker pesanan.
4. Untuk pembelian, periksa catatan saldo pemasok positif (maksimal 60 menit, bukan jaminan kecukupan per pesanan), sinkronisasi Digiflazz terakhir (maksimal 65 menit), SKU aktif, penjual aktif tanpa blokir dan biaya yang memenuhi margin. Periksa penyelesaian sukses produksi dalam 24 jam. Tindak lanjuti pesanan tertunda lebih dari 15 menit dengan referensi asli.
5. Untuk deposit, cocokkan pembayaran terverifikasi 24 jam terakhir. Tagihan belum dibayar yang masih berlaku cukup dipantau. Cocokkan tagihan lewat tenggat, callback terlambat atau nominal berselisih dengan bukti gateway. Jangan kredit ulang.
6. Buka Rekonsiliasi. Sejak pukul 00.30 WIB laporan yang diperiksa adalah hari sebelumnya, sebelum itu satu hari lebih awal. Cocokkan biaya transaksi sukses dengan laporan pemasok dan periksa transaksi tertunda. Bandingkan saldo dengan jumlah mutasi bertanda, telusuri satu kredit per deposit lunas, satu debit per pembelian dan satu refund untuk kegagalan yang sudah didebit. Periksa kasus Anti-fraud sebelum menutup peringatan.
7. Jika belum ada riwayat produksi atau worker sedang sepi, indikator dapat tetap belum terverifikasi. Catat keterbatasan dan minta keputusan pemilik sebelum pembukaan. Status bersifat informatif. Pembatasan server tetap berlaku dan simulasi tidak membuktikan kesiapan produksi.

Penanda worker memakai kunci baru `operations.handler.transactions` dan `operations.handler.poller` setelah pemroses pesanan selesai tanpa galat di koneksi antrean utama. Job yang dilewati karena kunci tumpang tindih, job lain, dan eksekusi sinkron tidak mengisi bukti itu. Penanda hanya membuktikan pemroses dijalankan, bukan keberhasilan transaksi atau pengiriman eksternal. Periksa antrean gagal dan pekerjaan tertahan secara terpisah. Penyimpanan kegagalan nonlokal atau nonaktif serta antrean database di luar tabel yang dipantau memerlukan pemeriksaan terpisah.

Sesudah pembaruan kode, mulai ulang worker secara tertib melalui pengelola. Bukti harus terkumpul kembali setelah pergantian kunci cache atau pembersihan cache. Jangan merekayasa bukti atau menjalankan transaksi nyata demi indikator. Periksa status migrasi, termasuk penanda jeda produk, sebelum mengandalkan sinkronisasi.
