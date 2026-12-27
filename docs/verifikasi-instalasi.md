# Verifikasi instalasi, pemulihan dan jeda layanan

Pengelola mencatat waktu WIB, SHA penuh dari alur rilis yang disetujui, hasil setiap pemeriksaan, dan penanggung jawab keputusan. Simpan bukti secara privat tanpa email, nomor tujuan, identitas pelanggan, isi job, token, atau data mentah penyedia. Pisahkan tiga keputusan, yaitu integritas instalasi, keselamatan dana, dan kesiapan menerima permintaan baru.

Jika SakuStok memakai akun Digiflazz Omnisaku, ikuti juga [pemeriksaan akun bersama](h2h-omnisaku.md).

## Pemeriksaan lokal baca-saja

Ikuti [runbook rilis](runbook-rilis.md). Sebelum perubahan, ambil inventaris dan jurnal pada versi lama jika perintahnya tersedia. Sesudah penanda instalasi ditulis, gunakan SHA yang diharapkan dari sumber independen. Ganti nilai `SHA_PENUH` dengan 40 digit heksadesimal huruf kecil. Jalankan dari direktori aplikasi dengan PHP dan konfigurasi yang sama seperti proses aplikasi. Hindari lingkungan yang mengirim telemetri ke layanan eksternal saat proses dimulai.

```sh
php artisan h2h:inspect-release SHA_PENUH
php artisan migrate:status
php artisan schedule:list
php artisan h2h:check-ledger
```

`h2h:inspect-release` tidak menginisialisasi penanda mode, menjalankan migrasi, membuka URL, mengirim job, atau menghubungi pemasok. Kode keluar 0 menandai pemeriksaan struktur lulus dan inventaris dapat dibaca. Kode 1 berarti ada pemeriksaan gagal atau inventaris tidak tersedia. Selidiki setiap nilai `false` di `checks` dan `counts` yang bernilai `null`. Data yang tidak dapat dibaca tidak boleh dianggap nol.

- Cocokkan `marker` di `storage/app/deployed-sha.txt`, versi PHP dan Laravel, serta status cache konfigurasi dan rute. Penanda saja tidak menguji isi kode. Cocokkan checksum paket melalui jalur rilis resmi, status proses web dan worker, dan kepemilikan direktori sebelum mengambil keputusan.
- `assets` memeriksa manifest Vite, entri CSS dan JS beserta berkas yang dirujuk, dan ketiadaan penanda server pengembangan. `routes` memeriksa pencocokan rute publik, kedua callback POST dan middleware autentikasi lima rute H2H tanpa memanggil penangan. Uji HTTP dan tampilan desktop serta ponsel secara terpisah pada `/up`, `/login`, `/register`, `/docs`, `/faq`, `/kontak` dan `/status`. Periksa CSS dan JS benar-benar termuat.
- `migrations` membandingkan seluruh nama berkas migrasi dengan riwayat penerapan, termasuk duplikat atau nama asing. Pastikan `2026_12_21_120100_add_product_details`, `2026_12_21_120200_add_product_archive` dan `2026_12_23_000001_track_supplier_suspensions` tercatat. `schema` memeriksa kolom dan indeks unik penting serta InnoDB pada tabel inti MySQL atau MariaDB. Tetap tinjau perubahan skema lengkap. Jangan memperbaiki perbedaan dengan menyunting riwayat.
- `mode` memerlukan penanda DB yang sudah ada dan sama dengan aplikasi. Jangan memasang mode lain di atas DB lama. Hitungan produk mengabaikan arsip. Pesanan produksi, produk dan tagihan dihitung dalam lingkungan yang dikonfigurasi. Jumlah kunci produksi belum dicabut berlaku lintas akun, termasuk akun yang sedang dibekukan. Metode aktif hanya menghitung pilihan kanal.
- Bandingkan inventaris sebelum dan sesudah pada saat aktivitas terkendali. Setiap hitungan merupakan pembacaan terpisah. Periksa seluruh kasus tinjauan, klaim kirim, pending lebih dari 15 menit, tagihan lewat tenggat dan webhook tertinggal. Hitungan job hanya membaca tabel lokal `jobs` dan `failed_jobs` di koneksi utama. Periksa antrean, penyimpanan kegagalan dan log proses yang sebenarnya secara terpisah.

## Latihan pemulihan sebelum rilis

1. Pengelola memeriksa integritas cadangan, waktu snapshot konsisten, versi aplikasi dan DB, checksum, serta ketersediaan kunci pemulihan melalui pengelola rahasia. Catat target serta hasil durasi pemulihan dan rentang perubahan yang berisiko hilang.
2. Gunakan lingkungan latihan terisolasi tanpa koneksi keluar, konsumen antrean, scheduler, atau penerimaan webhook. Latih prosedur memakai data sintetis. Pemulihan cadangan sensitif hanya oleh pemilik berwenang dalam lingkungan terlindungi. Jangan menimpa data aktif, menjalankan job dari salinan atau membawa kredensial produksi ke lingkungan pengembangan.
3. Pulihkan ke DB baru. Cocokkan integritas tabel, versi, indeks, jumlah akun, produk, referensi dan saldo dengan catatan snapshot. Jalankan [pemeriksaan jurnal dan kedua kueri pembanding](rekonsiliasi-saldo.md) sebelum dan sesudah simulasi migrasi maju. Pastikan nol selisih dan cocokkan laporan pemasok secara independen.
4. Inventarisasi semua perubahan sejak snapshot, termasuk callback terlambat, pengembalian dana, klaim pengiriman, dan webhook yang belum diakui. Tinjau per referensi sebelum pemulihan aktif. Pemulihan kode tidak membatalkan pembayaran. Hentikan pembukaan saat jurnal berbeda, bukti tidak lengkap, atau terdapat keputusan final yang bertentangan.

## Proses, dana dan akses

- Pastikan satu scheduler per menit dan waktu sinkron. Cocokkan daftar jadwal, worker dan cache bersama menurut [kesiapan layanan](kesiapan-layanan.md). Verifikasi pemroses transaksi dan poller setelah worker dimuat ulang, pemeriksaan kedaluwarsa, laporan harian 00.30 WIB, antrean webhook keluar, kegagalan 24 jam dan job tertahan lebih dari 10 menit. Callback masuk diproses langsung. Antrean kosong saja tidak membuktikan worker sehat.
- Dengan penyedia palsu, uji tanda tangan salah, duplikasi dan konkurensi kedua callback. Cocokkan satu kredit pokok bagi tagihan sah, satu debit per referensi, satu refund pada kegagalan pasti, dan tinjauan atas nominal berbeda atau pembayaran terlambat. Ikuti [rekonsiliasi TriPay](rekonsiliasi-tripay.md) dan [pemulihan pengiriman](pemulihan-pengiriman.md). Jangan mengirim ulang atau refund saat hasil masih ambigu.
- Inventarisasi kunci produksi, akun, IP yang diizinkan dan tujuan [webhook reseller](webhook-reseller.md) secara privat. SKU yang dibuka di panel juga bisa diakses oleh kunci produksi yang sah. Uji sandbox terpisah dan simulasi mode produksi dengan data sintetis, termasuk batas waktu tanda tangan 300 detik, batas per menit 300 per IP dan 120 per kunci, penolakan akun beku, pencabutan, dan cek status dengan referensi asli. Pembukaan terbatas memerlukan kendali atas semua jalur akses.

## Menahan permintaan baru

Kunci H2H yang dicabut atau diganti sebelum reservasi baru dikunci tidak bisa lagi memesan. Pemeriksaan ulang IP produksi dan kunci dilakukan setelah penguncian akun. Permintaan yang sudah memperoleh reservasi dapat selesai kemudian. Pencabutan kunci tidak membatalkan pesanan tertunda atau pengiriman hasilnya. Gunakan kunci pengganti yang sah untuk mengecek referensi asli sebelum mencoba lagi.

1. Catat inventaris referensi berjalan. Jeda produk terkait melalui kontrol status admin dan pastikan tetap nonaktif setelah siklus sinkronisasi. Tinjau [kurasi katalog](kurasi-katalog.md) sebelum membuka SKU lagi. Periksa juga jalur API.
2. Matikan saklar penerimaan deposit atau kanal yang terdampak melalui kontrol admin. Pertahankan mode DB, kredensial untuk penyelesaian, callback, pemantauan, dan rekonsiliasi tagihan lama. Pembuatan yang sudah memperoleh reservasi dapat selesai sesudah jeda. Cocokkan kembali semua referensi, termasuk tagihan dalam tinjauan sesuai [aturan kuota](aktivasi-dan-kuota-deposit.md).
3. Verifikasi penolakan permintaan baru secara sintetis, status publik sesudah pembaruan cache, serta kelanjutan pemrosesan lama. Pisahkan jeda penerimaan dari penghentian worker terencana saat pemeliharaan. Jangan mematikan pemrosesan lama demi menghilangkan peringatan. Pembukaan kembali memerlukan verifikasi operator dan keputusan pemilik.
