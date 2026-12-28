# SakuStok H2H

Panel reseller dan API H2H produk digital. Laravel 12, PHP 8.2, Blade, Tailwind, Alpine. **Versi pengembangan, bukan rilis transaksi nyata.**

Buka [galeri desktop dan ponsel](docs/pratinjau/index.html), [peta 37 tujuan member](docs/menu-reseller.md) dan [panduan SakuStok bersama Omnisaku](docs/h2h-omnisaku.md). Identitas dan nominal di galeri adalah simulasi.

Panduan operator tersedia di [runbook rilis dan pemulihan](docs/runbook-rilis.md) dan [verifikasi instalasi, latihan pemulihan, serta jeda layanan](docs/verifikasi-instalasi.md).

## Menjalankan lokal

Gunakan PHP XAMPP di macOS. Siapkan Node/npm, Composer, dan basis data lokal kosong. Jangan menimpa `.env` yang sudah ada.

```sh
PHP=/Applications/XAMPP/xamppfiles/bin/php
[ -f .env ] || cp .env.example .env
"$PHP" "$(readlink -f /opt/homebrew/bin/composer)" install
npm ci
npm run build
```

Khusus instalasi baru, buat `APP_KEY` dengan `"$PHP" artisan key:generate`. `.env.example` memakai MariaDB lokal XAMPP (`sakustok_operasional`, root tanpa kata sandi). Buat database kosong ini dahulu atau sesuaikan dengan lingkungan Anda. Pisahkan database pengujian dari produksi; jangan mengubah kunci `trading_mode` untuk menggunakan ulang ledger pengujian. Konfigurasi awal memakai API Digiflazz di mode pengujian tanpa kredensial, transaksi dan deposit nonaktif, serta katalog kosong sampai sinkronisasi resmi dijalankan. Gunakan `APP_URL=http://localhost/sakustok/public` untuk Apache, atau `http://127.0.0.1:8000` untuk server Artisan. Arahkan document root ke `public` jika menggunakan virtual host. Jangan sajikan direktori proyek atau file rahasia.

```sh
"$PHP" artisan migrate
"$PHP" artisan test
```

Untuk menguji konfirmasi pembelian, jalankan `"$PHP" artisan test --filter=MemberBrowserTest --fail-on-skipped` setelah `npm ci` dan `npm run build`. Pastikan Node.js (CI memakai versi 22) serta Chrome lokal (`google-chrome` atau `chrome.exe` di Windows) tersedia di `PATH`. Tes memakai `playwright-core` dari dependensi pengembangan untuk mengendalikan Chrome tanpa mengunduh browser. Jika Chrome atau hasil build tidak ditemukan, suite biasa melewati tes browser. Opsi `--fail-on-skipped` membuat kondisi ini terlihat sebagai kegagalan.

Nyalakan Apache XAMPP atau jalankan `/Applications/XAMPP/xamppfiles/bin/php artisan serve --host=127.0.0.1`. Jalankan worker dan scheduler pada terminal terpisah:

```sh
/Applications/XAMPP/xamppfiles/bin/php artisan queue:work --queue=transactions,callbacks,webhooks,poller,sync,curation
/Applications/XAMPP/xamppfiles/bin/php artisan schedule:work
```

Daftar di `/register`. Jika `MAIL_MAILER=log`, buka tautan verifikasi dari log **lokal**. Jangan membagikan log. Tidak ada kata sandi bawaan. Masuk ke `/dashboard` untuk melihat saldo dan katalog operasional. Pembelian panel serta deposit dinonaktifkan sampai kredensial pemasok, katalog, callback, dan gateway resmi diverifikasi. `/integrasi` mengelola kunci API, `/docs` berisi contoh API dan format webhook. Kunci member bukan kredensial pemasok.

## Batas pengujian

Untuk mengukur dashboard dan daftar transaksi admin, jalankan perintah ini secara serial setelah build di lingkungan tes terisolasi tanpa cache konfigurasi.

```sh
DB_CONNECTION=sqlite DB_DATABASE=:memory: "$PHP" artisan test --filter='PerformanceRegressionTest|AdminAnnouncementsAndFinanceTest'
```

Tes merender halaman kosong terlebih dahulu, lalu mengukur permintaan Laravel hingga HTML selesai dirender pada 1.000 dan 100.000 transaksi sintetis untuk 23 member. Waktu pengisian data dicatat terpisah. Jumlah kueri harus sama pada kedua volume, maksimal 10 untuk `/admin` dan 3 untuk `/admin/transaksi`. Bandingkan durasi pada perangkat dan basis data yang sama karena PRD v4 tidak menetapkan batas waktu mutlak untuk kedua halaman ini. Tes juga memeriksa omzet, modal, dan laba pada batas hari dan bulan WIB.

- Jalankan `"$PHP" artisan db:seed` satu kali untuk menyiapkan SKU Development: `DEV-SUCCESS`, `DEV-FAILED`, `DEV-PENDING`, dan `DEV-TIMEOUT`. SKU ini terpisah dari produk operasional dan tidak mendebit saldo deposit.
- Transaksi panel hanya dapat diaktifkan setelah username, API key, dan callback resmi pemasok tersedia. Deposit memerlukan kredensial gateway, URL HTTPS publik, dan penerimaan callback yang tervalidasi. Ketika konfigurasi belum lengkap, server menolak operasi dengan aman.
- Driver `digiflazz` menggunakan API resmi prabayar, `max_price`, dan referensi tetap untuk pengecekan status. Verifikasi sandbox resmi, keamanan, rekonsiliasi, penanganan review manual, worker persisten dan konkurensi sebelum mengaktifkan layanan nyata.

Sudah ada dan diuji:

- 2FA TOTP dengan kode pemulihan, halaman keamanan akun, dan kunci WhatsApp profil (`tests/Feature/TwoFactorAndAccountTest.php`).
- Skor otomatis seller dari riwayat upaya transaksi nyata, ditampilkan sebagai informasi admin tanpa mengubah urutan routing (`tests/Feature/SellerScoringTest.php`).
- Polling status pesanan, detail transaksi, dan beli lagi dari riwayat reseller (`tests/Feature/MemberOrderTrackingTest.php`, `tests/Feature/ResellerTest.php`).
- Revoke API key beserta audit dan pembatasan laju (`tests/Feature/ApiCredentialRevocationTest.php`, `tests/Feature/ApiKeyRevocationFlowTest.php`, `tests/Feature/ApiKeyAuditAndRateLimitTest.php`).
- Favorit produk dan pencarian katalog untuk reseller (`tests/Feature/ResellerTest.php`).
- Playground H2H terisolasi dan monitor webhook per akun, termasuk kirim ulang webhook (`tests/Feature/IntegrationToolsTest.php`).
- Sinkronisasi katalog web client lewat CSV atau JSON privat (`tests/Feature/ClientCatalogTest.php`).
- Harga Basic dan Spesial, pemulihan oleh admin dan pemisahan transaksi per toko di akun pemasok bersama (`H2hMemberLevelTest`, `SharedDigiflazzAccountTest`).
- Sumber produk: Omnisaku untuk semua produk tanpa margin antaraplikasi, atau Digiflazz dengan VIP Payment sebagai pelengkap. `H2H_DRIVER` di `config/h2h.php` memilih jalur utama. `config/partners.php` mengatur Omnisaku dan VIP Payment yang mati secara bawaan (`OmnisakuCatalogTest`, `OmnisakuDigitalTest`, `VipSupplierTest`). Lihat [cara menyalakan dan mengujinya](docs/h2h-omnisaku.md#semua-produk-dari-omnisaku).
- API reseller untuk detail produk, kategori, riwayat pesanan, mutasi saldo dan data produk digital (`ResellerApiTest`, `ApiDocumentationTest`).
- Monitoring produk per merek dan SKU: pemasok yang melayani, margin, dan alasan bila tidak dapat dijual (`ProductMonitorTest`).
- Hak Premium untuk transfer dan voucher internal ke downline langsung, PIN, tiket bantuan dan alat reseller (`MemberTransfersTest`, `MemberSupportTest`, `ResellerToolsTest`).
- [Deposit QRIS dan VA](docs/deposit.md) dalam pop-up dengan rincian biaya sebelum persetujuan dan pembaruan otomatis setelah callback. [Binance Pay manual](docs/binance-pay.md) memakai kurs terkunci dan pemeriksaan dua admin. Akses bawaan Binance Pay dan pengiriman saldo nonaktif (`DepositBreakdownTest`, `BinanceDepositTest`, `MemberBrowserTest`).
- Rekonsiliasi otomatis deposit TriPay, kuota invoice deposit aktif, dan pemisahan aktivasi deposit (`tests/Feature/TripayReconcileTest.php`, `tests/Feature/DepositQuotaAndActivationTest.php`).
- Notifikasi operasional Telegram opsional untuk insiden dan pemulihan, dengan pengiriman mati secara bawaan (`tests/Feature/TelegramOpsTest.php`, lihat `docs/TELEGRAM_OPS.md`).
- Aksi massal markup/status produk admin dengan filter kategori, simulasi harga bertingkat khusus admin, dan pemantauan monitoring (`tests/Feature/AdminBulkProductTest.php`, `tests/Feature/PriceSimulationTest.php`, `tests/Feature/MonitoringTest.php`).

Belum ada (keputusan bisnis atau akses vendor masih dibutuhkan):

- Pascabayar (inquiry/pay tagihan); driver saat ini hanya `cmd: prepaid`.
- Penarikan saldo ke rekening member.
- Deposit manual transfer bank dengan kode unik dan verifikasi admin.
- Aplikasi mobile.

`.env.example` disinkronkan dengan `config/` oleh `tests/Unit/EnvExampleSyncTest.php`; variabel baru harus ditambahkan ke keduanya.

## Sinkronisasi katalog prabayar

Untuk membaca [daftar harga resmi Buyer](https://developer.digiflazz.com/api/buyer/daftar-harga/), atur `DIGIFLAZZ_CATALOG_DRIVER=digiflazz` lalu isi `DIGIFLAZZ_USERNAME` dan `DIGIFLAZZ_API_KEY` di `.env`. Bila Digiflazz menolak key Development untuk daftar harga (rc 41), simpan Production Key sebagai `DIGIFLAZZ_CATALOG_KEY` lewat `php artisan sakustok:digiflazz --catalog-key`. Key ini hanya dipakai untuk daftar harga dan cek saldo, sedangkan transaksi tetap memakai `DIGIFLAZZ_API_KEY`. Katalog menggunakan API resmi dan terpisah dari transaksi. Endpoint `price-list` mengikuti izin kunci Buyer dan batas lima menit. Konfigurasi transaksi lokal default memilih driver resmi dalam mode pengujian tanpa kredensial, sehingga tidak memesan produk atau mengisi saldo simulasi. Mock pemasok hanya dipakai suite tes otomatis.

```sh
/Applications/XAMPP/xamppfiles/bin/php artisan config:clear
/Applications/XAMPP/xamppfiles/bin/php artisan migrate
/Applications/XAMPP/xamppfiles/bin/php artisan h2h:sync
```

- Gunakan **Admin / Katalog pemasok** (`/admin/katalog`) untuk menarik harga, mencari kode dan memetakan penawaran. Hanya produk yang Anda atur di akun Buyer yang dikembalikan. Tidak ada order, deposit atau perubahan saldo oleh sinkronisasi.
- Admin, CLI dan jadwal berbagi batas satu penarikan Digiflazz per lima menit. Dengan `schedule:work` aktif, sinkronisasi otomatis dijadwalkan setiap 30 menit untuk sumber Digiflazz. Jika IP tidak dikenali (45), periksa IP keluar mesin PHP dan whitelist Development. Periksa kunci jika kode 41, username untuk 42, dan tunggu bila 83. Kesalahan jaringan, daftar kosong, format rusak atau kode duplikat membatalkan pembaruan.
- Penawaran baru hanya terlihat oleh admin. Saat membuat SKU baru, isi metadata publik sendiri, verifikasi format tujuan, nominal dan margin. SKU awal nonaktif dan terkunci. Setelah pemeriksaan, pilih aktif dan **Otomatis dari margin** untuk harga otomatis. Seller tambahan wajib cocok dengan produk, sumber dan format tujuan yang sama. Jangan gunakan kode pemasok sebagai SKU publik.
- Modal diperbarui dari penawaran aktif; harga otomatis = modal seller tersedia berprioritas tertinggi + persentase di **Atur margin**. SKU yang belum punya persentase memakai tambahan rupiah lamanya. Kode hilang, stok kosong, status nonaktif, blokir dan batas modal menyaring seller. SKU terkunci tetap mempertahankan harga dan status manual, tetapi tidak bisa dibeli tanpa seller yang memenuhi margin. Sandbox member tetap terpisah.

## Admin dan halaman perusahaan

Di **Admin → Member → Tambah member**, isi nama, email, nomor WhatsApp Indonesia, dan status. Member menerima tautan untuk menetapkan kata sandi sendiri dan tautan verifikasi email. Buka tautan atur sandi terlebih dahulu, masuk, lalu buka tautan verifikasi. Jika perlu, member dapat memakai **Lupa Kata Sandi** dan meminta ulang verifikasi setelah masuk. Saldo awal Rp0. Koreksi saldo tetap dilakukan terpisah dengan alasan.

Pilih **Edit member** pada detail akun untuk mengubah nama, WhatsApp, atau status. Konfirmasikan kata sandi admin dan sertakan alasan jika status berubah. Pembuatan dan perubahan tercatat di log audit. Email dan peran tidak bisa diubah dari panel.

Member beku tetap bisa masuk dengan sesi lama maupun baru. Banner baca-saja mengarahkan member ke halaman Kontak untuk meminta peninjauan. Riwayat, mutasi, laporan dan monitor webhook tetap tersedia. Member bisa mengubah sandi, mengelola verifikasi dua langkah dan mencabut kunci sendiri dengan konfirmasi sandi. Perubahan identitas, penghapusan akun, playground dan unduhan integrasi ditutup selama pembekuan.

Pembekuan menghentikan pesanan baru, pembuatan dan pembukaan ulang tagihan, akses H2H, penerbitan kunci, perubahan favorit, pengiriman testimoni dan permintaan kirim ulang webhook. Reset sandi tidak mengaktifkan kembali akun. Pesanan yang sudah didebit tetap diproses, termasuk pengembalian dana satu kali jika gagal dan pengiriman webhook otomatis. Pembayaran yang masuk saat akun beku perlu ditinjau. Mengaktifkan kembali akun tidak membukukan pembayaran tersebut secara otomatis.

Admin yang dibekukan tidak bisa masuk atau melanjutkan verifikasi dua langkah. Sesi admin yang sudah terbentuk juga ditolak saat membuka panel.

`/admin` membutuhkan akun dengan `role=admin`, status aktif dan email terverifikasi. Tidak ada akun admin bawaan. Pemberian akses admin hanya lewat CLI. Setelah migrasi, jalankan `/Applications/XAMPP/xamppfiles/bin/php artisan sakustok:admin:create` dari terminal interaktif lokal. Perintah ini membuat akun admin khusus dengan email baru dan tidak mempromosikan akun member yang sudah ada. Pastikan email memang Anda kuasai dan simpan kata sandi unik di pengelola rahasia. Jangan kirim ke chat, log, tiket, atau repository. Pada instalasi yang sudah berjalan, jalankan migrasi terbaru sebelum memuat halaman publik.

- **Member**: status akun dan koreksi rupiah bertanda, memakai konfirmasi kata sandi, alasan dan ID koreksi unik. **Transaksi**: review, data asli setiap percobaan, pemeriksaan ulang referensi tertunda yang masih aman, pemulihan refund yang hilang hanya untuk transaksi gagal. **Deposit**: penutupan review tidak menambah saldo.
- **Produk**: Daftar produk, Atur margin, Kategori, Seller, Arsip produk dan Katalog pemasok adalah halaman terpisah. Buat kategori, buat SKU nonaktif, tambahkan pemetaan seller dan tetapkan harga yang memenuhi margin sebelum mengaktifkan SKU. Gunakan kunci bila ingin mempertahankan harga dan status saat sinkronisasi. Blokir seller untuk mengecualikannya dari routing.
  Status Nonaktif dan Gangguan yang disimpan admin tetap menutup pesanan baru, termasuk lewat API. Sinkronisasi hanya mengaktifkan kembali SKU otomatis yang sebelumnya dihentikan oleh sinkronisasi itu sendiri. SKU lama yang sudah nonaktif menunggu pemeriksaan dan aktivasi manual setelah migrasi. Untuk menjeda, simpan Nonaktif juga pada SKU yang sedang menunggu stok. Biarkan worker, callback, seller dan scheduler memproses pesanan lama. Periksa lagi daftar jual setelah sinkronisasi dan tunda impor baru selama jeda.
- **Rekonsiliasi**: scheduler menghitung modal transaksi sukses hari sebelumnya pukul 00:30 WIB dan memeriksa kecocokan saldo dengan mutasi per akun. Admin mengisi total debit bersih dari laporan pemasok untuk membandingkan. Belum ada impor otomatis mutasi eksternal. Ikuti [pemeriksaan jurnal sebelum rilis](docs/rekonsiliasi-saldo.md) untuk data lama.
- **Company**: atur kontak bisnis, tindak lanjuti pesan, kelola pendaftar newsletter dan moderasi testimoni. Pengiriman kampanye email belum terhubung. Menu publik: `/tentang`, `/produk`, `/faq`, `/kontak`, `/testimoni`, `/ketentuan`, dan `/privasi`. Tinjau ketentuan dan kebijakan privasi sebelum rilis.

## Status layanan publik

Buka `/status` tanpa login atau gunakan tautan **Status layanan** di kaki halaman beranda. Pembelian dan Deposit dinilai terpisah oleh `ServiceReadiness`. **Siap** berarti pemeriksaan terpenuhi, **Terhambat** menandakan kendala, dan **Belum terverifikasi** berarti bukti belum memadai. Di luar mode live atau saat layanan dinonaktifkan, statusnya **Belum tersedia**.

Cache 30 detik hanya menyimpan kedua label dan waktu pembaruan dalam WIB. Halaman membaca bukti lokal tanpa memulai pemindaian atau menghubungi pemasok dan gateway. Untuk pesanan atau pembayaran yang sudah dikirim, periksa riwayat akun sebelum mencoba lagi.

## Monitoring dan pemeriksaan anti-fraud

Buka `/admin/monitoring` untuk status antrean database, galat API, webhook, kasus aktif dan waktu pemindaian. Pemindaian manual: `/Applications/XAMPP/xamppfiles/bin/php artisan h2h:monitor`. Untuk pemindaian setiap menit, jalankan scheduler seperti di atas. Jika belum ada pemindaian valid selama sepuluh menit, panel menampilkan peringatan. Antrean kosong tidak membuktikan worker aktif.

- `/admin/monitoring/log` menampilkan metadata dari 11 sumber. Filter menurut tanggal WIB, ID, IP atau HTTP sesuai sumber. Log keamanan baru dikumpulkan setelah migrasi dan listener aktif. Tidak membaca file log server mentah atau menampilkan payload job, token dan stack trace.
- `/admin/monitoring/anti-fraud` menjelaskan 11 aturan (termasuk bot formulir) beserta ambang dan jendela waktu. Periksa bukti dan catat keputusan. Pemindaian tidak memblokir akun, mengirim transaksi, atau mentransfer dana. Sinyal dari IP bersama atau pelanggan yang memesan berkali-kali dapat merupakan aktivitas sah. Kasus yang ditutup dapat dibuka kembali jika ada bukti baru.
- Aturan selisih saldo menjumlahkan ledger per akun dan pemeriksaan refund mencocokkan pembelian gagal dengan mutasi refund. Pantau durasi pemindaian pada ukuran data produksi. Tetapkan kebijakan retensi dan akses log sebelum rilis.
- Jika diaktifkan, [notifikasi Telegram](docs/TELEGRAM_OPS.md) merangkum peringatan dan pemulihan per kategori. Notifikasi terpisah untuk setiap kasus anti-fraud belum tersedia.

## Retensi log operasional

Scheduler menjalankan `h2h:prune-logs` setiap hari pukul 02.30 WIB dengan `withoutOverlapping`. Admin dapat mengubah masa simpan di **Pengaturan → Retensi log** dengan alasan dan kata sandi. Nilai sebelum dan sesudah perubahan masuk ke log audit.

Secara bawaan, log API dan webhook terkirim disimpan 90 hari, peristiwa keamanan dan sinkronisasi katalog 180 hari, serta pekerjaan gagal 30 hari. Usia dihitung dari `created_at`, kecuali webhook dari `delivered_at` dan pekerjaan gagal dari `failed_at`. Hanya baris yang melewati batas yang dihapus, maksimal 1.000 per batch. Log audit, mutasi saldo, webhook belum terkirim atau masih diproses, serta sinkronisasi yang masih dirujuk penawaran katalog tetap disimpan.

Selama transaksi masih memiliki percobaan webhook tertunda, bukti pengiriman sukses untuk transaksi tersebut tetap disimpan agar webhook tidak dikirim dua kali. Periksa jumlah calon penghapusan tanpa mengubah data dengan perintah berikut.

```bash
/Applications/XAMPP/xamppfiles/bin/php artisan h2h:prune-logs --dry-run
/Applications/XAMPP/xamppfiles/bin/php artisan h2h:prune-logs --dry-run --api-logs=120 --security-events=180 --catalog-syncs=180 --webhook-deliveries=90 --failed-jobs=30
```

Setiap opsi hari berlaku sekali, minimal 7 hari. Tabel tanpa opsi tetap mengikuti pengaturan tersimpan. Tanpa `--dry-run`, penghapusan permanen berlaku untuk **semua** tabel yang memenuhi syarat.

## Sinkronisasi web client

Di `/integrasi` tersedia CSV harga member dan skrip CLI PHP 8.2 untuk membuat katalog JSON privat di server toko. Panduan di `/docs#sinkron-katalog` menjelaskan variabel lingkungan, mode, markup rupiah, dan cron. Skrip hanya memanggil `GET /api/v1/products` dengan HMAC milik member. `ETag` mendukung pembaruan kondisional. Jangan sajikan file katalog lengkap langsung dari direktori web.

## Referensi

Alur bisnis reseller mengacu pada halaman publik VIPayment [profil](https://vip-reseller.co.id/page/api/profile), [prabayar](https://vip-reseller.co.id/page/api/prepaid), dan [game](https://vip-reseller.co.id/page/api/game-feature). API SakuStok adalah kontrak mandiri, bukan pengganti langsung endpoint VIPayment. Sumber teknis: [Digiflazz Buyer](https://developer.digiflazz.com/api/buyer/topup/), [TriPay](https://tripay.co.id/developer), dan [lisensi ikon layanan](docs/brand/lisensi-ikon-layanan.md).
