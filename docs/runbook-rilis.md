# Runbook rilis dan pemulihan SakuStok

Gunakan panduan ini untuk satu SHA penuh di `main`. Catat penanggung jawab, waktu WIB, PR, SHA target, SHA terakhir yang terverifikasi, tautan kedua run CI, keluaran rilis, checksum paket, hasil pemeriksaan dan keputusan lanjut atau tunda. Jaga bukti sensitif di ruang operasional privat. Jangan menyalin token, URL webhook, jalur login admin, isi konfigurasi, data pelanggan atau dump ke tiket.

## 1. Prasyarat dan keputusan lanjut

- Tinjau perubahan skema, dependensi, aset, bentuk job lama dan kontrak API. Pastikan versi sebelumnya tetap dapat membaca skema baru, atau siapkan perbaikan maju. Sepakati waktu penghentian worker dan rencana pemulihan sebelum migrasi berisiko.
- Uji dengan data sintetis, basis data khusus tes, layanan luar tiruan, dan notifikasi nonaktif. Verifikasi suite SQLite PHP 8.2 dan 8.4, audit konkurensi MySQL 8.4 InnoDB, serta build Vite dari lockfile. Lihat [alur tes](../.github/workflows/tests.yml) dan [audit saldo](../.github/workflows/wallet.yml).
- Konfirmasi rilis ini untuk instalasi yang sudah berjalan. Pengelola berwenang memeriksa kapasitas penyimpanan, cadangan yang bisa dipulihkan, SHA terpasang, identitas host terverifikasi, kunci dengan forced command serta worker yang dihentikan secara tertib. Pertahankan mode transaksi dan kebijakan aktivasi. Jangan menyalakan pembayaran selama pemeriksaan.
- Cek [rekonsiliasi saldo](rekonsiliasi-saldo.md) pada snapshot konsisten dan simpan hasil awal. Kedua kueri harus kosong. Bila ada selisih jurnal, klaim pengiriman yang belum jelas atau backup tidak dapat diverifikasi, tunda dan eskalasikan.

## 2. Urutan rilis normal

1. Setelah merge, pastikan **Tes SakuStok** dan **Audit saldo** untuk event push di `main` berhasil pada SHA yang sama. Buktikan dengan pemeriksa CI di bawah. Repo ini publik, sedangkan rilisnya privat: [Deploy SakuStok](../.github/workflows/deploy.yml) tidak berjalan selama repo publik karena log Actions terbaca siapa pun, jadi pengelola server merilis lewat SSH dari komputernya. Jika Actions tidak mulai karena billing, simpan anotasi dan minta pemilik repo menanganinya. Jangan mendaftarkan runner sendiri, karena PR dari luar dapat menjalankan kode di mesin itu. Tes lokal tidak membuka gerbang rilis.
2. Di Linux, ambil commit itu ke checkout bersih dan bangun aset dari lockfile dengan Node 22. [Pembuat paket](../deploy/build-release.sh) mengekstrak git archive ke direktori sementara, menyalin public/build lalu mengemas ulang seluruh pohon menjadi satu TAR GNU. Jangan menyambung byte dua TAR karena pembaca standar berhenti di blok akhir pertama. Paket luar berisi `<SHA>.tar` dan `SHA256SUMS`. Cocokkan SHA, checksum arsip dalam dan paket luar. Uji lokal di bawah harus membuktikan ekstraksi biasa ke direktori kosong menghasilkan berkas aplikasi, tepat satu manifest dan isi aset CSS, JS serta semua hasil build yang cocok.
3. Setelah [validasi arsip](../deploy/validate-archive.sh) dan [pemeriksaan fingerprint](../deploy/verify-host-fingerprint.sh), kirim `base64 < release.tar` lewat SSH ke [penerima terbatas](../deploy/release-command.sh). Penerima memeriksa nama, jumlah entri, tipe, jalur, checksum dan berkas sensitif. Tunggu pesan `Paket rilis terverifikasi`. Hentikan bila paket ditolak. Jangan mengubah validasi atau mengganti arsip tersimpan secara manual.
4. [Pencadangan](../deploy/backup-database.php) berlangsung sebelum skrip instalasi. Pastikan ada `backup=berhasil`, ukuran dan checksum. Simpan bukti privat. [Pemasang](../deploy/remote-release.sh) memeriksa SHA saat ini, backup, worker dan kunci scheduler. Jika penguncian gagal setelah 60 detik, cari proses pemegangnya dan tunggu penyelesaian terkontrol.
5. Pemasang mengekstrak kode ke direktori aplikasi, memastikan public/build/manifest.json berkas biasa yang tidak kosong dan bukan symlink, memasang dependensi produksi, menjalankan migrasi maju, menyegarkan cache konfigurasi, rute dan tampilan, kemudian memeriksa DB, keamanan, rute, status layanan dan jumlah produk. Pastikan pesan `Pemeriksaan aplikasi: OK`, `terpasang dan diverifikasi` dan catatan `storage/app/deployed-sha.txt` cocok sebelum menyatakan instalasi baru selesai. Pemasangan di tempat bisa menyisakan perubahan parsial jika berhenti sebelum penanda SHA ditulis.

### Kontrol teknis P0-2

- [Pemeriksa CI](../deploy/check-ci-runs.py) memeriksa hasil push main untuk SHA checkout yang sama di seluruh halaman API. Untuk rilis lewat SSH, beri argumen SHA, `refs/heads/main` dan `workflow_dispatch`. Pemeriksaannya langsung gagal bila salah satu hasil belum hijau.
- Paket memakai urutan nama tetap, UID/GID 0, mtime commit atau SOURCE_DATE_EPOCH dan mode 0755 untuk artisan. Periksa hasil ekstraksi tanpa opsi tar -i. Validator di runner dan penerima menolak checksum salah, jalur tidak aman, tautan, izin berlebihan dan rahasia.
- Kebijakan header TAR: [validator](../deploy/validate-archive.sh) membaca setiap header 512 byte langsung, tidak hanya keluaran `tar -tvf`. Header wajib memakai magic GNU dari `--format=gnu`. Paket luar hanya boleh berisi berkas biasa dengan typeflag `0` atau NUL. Arsip rilis hanya boleh berisi `0`, NUL dan direktori `5`. Sparse GNU `S`, header PAX `x` dan `g`, nama atau tautan panjang GNU `L` dan `K`, tautan, device, FIFO, `7`, `D`, `V`, `M`, `N` dan tipe tak dikenal ditolak. Linkname, uname, gname, nomor device dan area ekstensi GNU, termasuk peta sparse dan realsize, wajib kosong. Field mode, uid, gid, size, mtime dan checksum wajib berbentuk kanonik persis seperti keluaran GNU tar, tanpa spasi atau NUL tambahan, sehingga validator dan GNU tar tidak dapat membaca ukuran entri secara berbeda. Byte nama setelah NUL pertama wajib kosong. Direktori wajib berakhiran garis miring dan berukuran nol. `SHA256SUMS` wajib tepat satu baris checksum untuk arsip rilis.
- Karena header PAX dan nama panjang ditolak, setiap path di arsip rilis paling panjang 100 byte. Path yang lebih panjang membuat paket ditolak di runner sebelum dikirim. Ganti nama berkasnya, jangan melonggarkan validator.
- Pemeriksaan akhir TAR menjamin tidak ada byte bukan nol setelah dua blok nol pertama menurut header ustar yang dipindai. Daftar nama dan ukuran hasil pemindaian harus sama dengan `tar -tf` dan `tar --numeric-owner -tvf`, sehingga GNU tar dan validator membaca entri yang sama. Jaminan ini tidak mencakup pembaca dengan aturan berbeda, misalnya `tar -i`. Pemasang tetap mengekstrak tanpa opsi tersebut.
- Bila validasi gagal, envelope yang sempat diekstrak dihapus. Pemindai PHP dipakai bila tersedia dan pemindai Python menjadi cadangan yang berjalan dalam mode terisolasi `-I`. Keduanya diuji dengan fixture yang sama di `bash deploy/test-release.sh`, Bagian 2. `VALIDATE_ARCHIVE_SCANNER` hanya untuk pengujian dan tidak perlu diatur di server.
- Pastikan pengelola telah memasang validator bersama penerima, pemasang dan skrip backup sebelum aktivasi. [Pemasang kunci](../deploy/authorize-deploy.sh) membatasi kunci Ed25519 ke forced command /usr/bin/bash untuk release-command.sh. Verifikasi akses terpisah sebelum rotasi. Skrip mengganti komentar dengan sakustok-deploy dan mengenali opsi serta jalur persis dari versi bash maupun /usr/bin/bash. Periksa kunci lain sesudah rotasi. Jika penulisan gagal, pertahankan sesi pemulihan dan periksa izin serta symlink sebelum mencoba lagi.
- Penerima menjalankan pemasang yang sudah ada di server, bukan yang ada di paket. Bila rilis mengubah skrip di `deploy/`, pasang dulu skrip itu dari paket yang sudah tervalidasi.
- Penerima memegang flock hingga backup dan instalasi selesai. Proses anak tidak mewarisi deskriptor kunci ini. Kunci scheduler tetap terpisah. Verifikasi backup pra-rilis di ~/sakustok-backups/ dan kelola retensi secara manual.

## 3. Rerun SHA yang sama

- Tentukan tahap gagal dari log. Bandingkan SHA target dengan yang terpasang dan ujung `main` terkini. Jika sudah ada rilis lebih baru, tunda rerun lama agar tidak menimpa versi itu.
- Setelah penyebab diperbaiki, kedua workflow untuk SHA itu hijau dan pengelola menyetujui pengulangan, kirim ulang paket yang sama lewat SSH. Periksa lagi SHA checkout dan checksum. Jangan mengantrekan beberapa pengulangan bersamaan.
- Paket identik memakai arsip tersimpan di `~/deploy-releases-sakustok/<SHA>.tar`. Backup masih dijalankan sebelum pemasang mengenali SHA aktif dan melaporkan `sudah terpasang`. Lakukan pemeriksaan pasca-rilis juga pada jalur ini. Rerun tidak memperbaiki file hilang jika pemasang melewati instalasi.
- Jika muncul `SHA yang sama sudah memiliki arsip berbeda`, simpan kedua hash. Bandingkan commit, lockfile, versi Node, manifest dan berkas hasil build. Untuk SHA lama dengan format paket berbeda, ajukan PR baru dan rilis SHA baru. Jangan hapus arsip lama atau paksa checksum. Paket lama yang menyimpan aset sesudah blok akhir dapat lulus checksum namun tidak menyertakan aset saat diekstrak.

## 4. Pemeriksaan pasca-rilis

1. Periksa respons `/up`, halaman login, `/docs`, CSS dan JS yang dirujuk, serta navigasi admin melalui akses resmi. Pastikan tidak ada galat baru, aset 404, detail debug atau kebocoran konfigurasi. Jangan membuat pesanan atau deposit nyata sebagai uji.
2. Pengelola memulihkan worker sesuai prosedur hosting dan memeriksa scheduler, antrean gagal, backlog, waktu callback dan webhook. Ikuti [kesiapan layanan](kesiapan-layanan.md) untuk indikator Pembelian dan Deposit. Catat mode, usia bukti, status pemindaian dan anomali. Setelah cache dibersihkan bukti worker perlu terkumpul lagi.
3. Buka Monitoring dan Anti-fraud. Tinjau kasus baru, transaksi pending lebih dari 15 menit, deposit lewat tenggat dan pengiriman tanpa hasil. Timeout tetap pending. Cocokkan referensi asli menurut [pemulihan pengiriman](pemulihan-pengiriman.md), [webhook reseller](webhook-reseller.md) dan [rekonsiliasi TriPay](rekonsiliasi-tripay.md).
4. Ulangi kedua kueri rekonsiliasi pada snapshot terbaru. Cocokkan satu kredit per pembayaran sah, satu debit per transaksi produksi dan satu refund per kegagalan yang didebit. Periksa rekonsiliasi hari sebelumnya setelah 00.30 WIB. Bila ada selisih, hentikan penulisan terdampak melalui pengelola, simpan bukti dan eskalasikan ke penanggung jawab keuangan. Jangan menutupi selisih dengan koreksi saldo.
5. Catat hasil, bukti yang belum tersedia, pemilik tindak lanjut dan waktu pemeriksaan berikutnya. Status siap tidak memberi izin mengaktifkan layanan.

## 5. Rollback kode dan pemulihan

- Bila terjadi kegagalan migrasi, aset hilang, galat aplikasi, perubahan saldo tidak sesuai atau duplikasi, hentikan rilis lanjutan. Tentukan langkah terakhir yang berhasil dan bandingkan skema, kode, aset serta worker aktif dengan penanda SHA. Lindungi bukti callback dan klaim sebelum menghentikan atau memulai ulang pemrosesan.
- Untuk regresi kode, siapkan PR revert dari `main` terbaru dengan perubahan minimum yang kompatibel dengan skema saat ini. Periksa berkas yang terhapus dari Git karena ekstraksi di tempat tidak otomatis menghapus berkas lama. Jika skema atau job tidak kompatibel, pilih perbaikan maju dengan peninjauan ulang. Uji di salinan terisolasi dan ikuti gerbang rilis normal pada SHA baru.
- Rollback kode tidak membatalkan migrasi atau pembayaran. Pemulihan DB merupakan tindakan terpisah dengan persetujuan pemilik dan pengelola data. Uji backup terverifikasi pada salinan terisolasi, identifikasi transaksi dan callback sejak snapshot, serta cocokkan ulang jurnal sebelum pembukaan. Jangan mengembalikan dump di atas data aktif atau mengulang job keuangan tanpa rekonsiliasi.
- Ulangi seluruh pemeriksaan pasca-rilis. Tutup insiden hanya setelah SHA serta aset terverifikasi, saldo cocok, dan seluruh kasus yang belum pasti punya penanggung jawab.

## 6. Diagnostik

Jalankan di root repo. Dua baris pertama untuk lingkungan lokal terisolasi setelah build, memakai Bash dan GNU tar di Linux. Gunakan Python 3.9 atau lebih baru. Pilih direktori keluaran kosong yang dapat ditulis di luar repo. Jangan kirim hasil ke hosting.

```sh
bash deploy/test-release.sh
bash deploy/build-release.sh --out ../paket-uji
```

Perintah berikut membaca status lokal. Simpan hasil di ruang privat. Opsi `--review` hanya melihat daftar tinjauan deposit. Hindari mengganti dengan simulasi rekonsiliasi yang masih dapat menghubungi gateway. Opsi `--status` tidak mengirim Telegram, dan `--dry-run` di pemangkasan log hanya menghitung kandidat.

```sh
php artisan h2h:telegram --status
php artisan tripay:reconcile --review --limit=10
php artisan h2h:prune-logs --dry-run
```

Pemindaian anti-fraud menulis hasil pemantauan. Gunakan bukti terjadwal di panel untuk pemeriksaan baca-saja. Jangan membuka alamat admin rahasia, menjalankan impor, mengulang pengiriman atau menghapus log sebagai langkah diagnostik.
