# SakuStok H2H

Panel reseller dan API H2H produk digital. Laravel 12, PHP 8.2, Blade, Tailwind, Alpine. **Versi pengembangan, bukan rilis transaksi nyata.**

## Menjalankan lokal

Gunakan PHP XAMPP di macOS. Siapkan Node/npm, Composer, dan basis data lokal kosong. Jangan menimpa `.env` yang sudah ada.

```sh
PHP=/Applications/XAMPP/xamppfiles/bin/php
[ -f .env ] || cp .env.example .env
"$PHP" "$(readlink -f /opt/homebrew/bin/composer)" install
npm ci
npm run build
```

Khusus instalasi baru, buat `APP_KEY` dengan `"$PHP" artisan key:generate`. Untuk SQLite buat `database/database.sqlite` jika belum ada. Untuk XAMPP MariaDB, buat DB `sakustok` lalu atur `DB_CONNECTION=mysql`, nama DB dan kredensial lokal di `.env`. Gunakan `APP_URL=http://localhost/sakustok/public` untuk Apache, atau `http://127.0.0.1:8000` untuk server Artisan. Arahkan document root ke `public` jika menggunakan virtual host. Jangan sajikan direktori proyek atau file rahasia.

```sh
"$PHP" artisan migrate --seed
"$PHP" artisan test
```

Nyalakan Apache XAMPP atau jalankan `/Applications/XAMPP/xamppfiles/bin/php artisan serve --host=127.0.0.1`. Jalankan worker dan scheduler pada terminal terpisah:

```sh
/Applications/XAMPP/xamppfiles/bin/php artisan queue:work --queue=transactions,callbacks,webhooks,poller,sync,curation
/Applications/XAMPP/xamppfiles/bin/php artisan schedule:work
```

Daftar di `/register`. Jika `MAIL_MAILER=log`, buka tautan verifikasi dari log **lokal**. Jangan membagikan log. Tidak ada kata sandi bawaan. Masuk ke `/dashboard` untuk isi saldo simulasi dan pesan produk demo. `/integrasi` menerbitkan kunci per mode, `/docs` berisi contoh PHP dan format webhook. Kunci member bukan kredensial pemasok.

## Batas pengujian

- Gunakan `DIGIFLAZZ_DRIVER=mock`, `DIGIFLAZZ_TESTING=true`, `TRIPAY_LIVE=false` untuk demo. Sandbox member memakai SKU `TEST-SUCCESS`, `TEST-FAILED`, `TEST-PENDING`, `TEST-TIMEOUT` dan tidak mendebit saldo. Jangan gunakan database simulasi untuk transaksi nyata.
- Driver `digiflazz` menggunakan kontrak prabayar, `max_price` dan referensi tetap untuk pengecekan status. `artisan h2h:sync` memperbarui **pemetaan yang sudah ada**, bukan mengimpor sembarang SKU. Seeder hanya membuat katalog demo dan sandbox. Petakan kode pembeli, prioritas, format tujuan/zone dan margin dengan benar sebelum melakukan uji pengembangan. Cek nama pemain masih simulasi.
- Callback: `/api/callbacks/digiflazz` dan `/api/callbacks/tripay`. Lihat [catatan deposit](docs/deposit.md). Endpoint publik memerlukan HTTPS. Webhook member memerlukan DNS IPv4 publik dan cURL. Verifikasi sandbox resmi, keamanan, rekonsiliasi, penanganan review manual, pemasangan worker persisten dan uji konkurensi di lingkungan tujuan sebelum membuka produksi.
- Skor otomatis seller, pascabayar, 2FA dan sebagian fungsi lanjutan PRD belum diimplementasikan. Jangan memasang kredensial produksi di demo.

## Admin dan halaman perusahaan

`/admin` membutuhkan akun dengan `role=admin`, status aktif dan email terverifikasi. Tidak ada akun admin bawaan atau promosi melalui formulir web. Pada instalasi baru, migrasikan dan buat admin khusus langsung di terminal interaktif lokal memakai `/Applications/XAMPP/xamppfiles/bin/php artisan sakustok:admin:create`. Pastikan email memang Anda kuasai dan simpan kata sandi unik di pengelola rahasia; jangan kirim ke chat, log, tiket, atau repository. Pada instalasi yang sudah berjalan, jalankan migrasi terbaru sebelum memuat halaman publik.

- **Member**: status akun dan koreksi rupiah bertanda, memakai konfirmasi kata sandi, alasan dan ID koreksi unik. **Transaksi**: review, data asli setiap percobaan, pemeriksaan ulang referensi tertunda yang masih aman, pemulihan refund yang hilang hanya untuk transaksi gagal. **Deposit**: penutupan review tidak menambah saldo.
- **Produk dan harga**: buat kategori, buat SKU nonaktif, tambahkan pemetaan seller dan tetapkan harga yang memenuhi margin sebelum mengaktifkan SKU. Gunakan kunci bila ingin mempertahankan harga dan status saat sinkronisasi. Blokir seller untuk mengecualikannya dari routing.
- **Rekonsiliasi**: scheduler menghitung modal transaksi sukses hari sebelumnya pukul 00.20 WIB dan memeriksa kecocokan saldo dengan mutasi per akun. Admin mengisi total debit bersih dari laporan pemasok untuk membandingkan. Belum ada impor otomatis mutasi eksternal.
- **Company**: atur kontak bisnis, tindak lanjuti pesan, kelola pendaftar newsletter dan moderasi testimoni. Pengiriman kampanye email belum terhubung. Menu publik: `/tentang`, `/produk`, `/faq`, `/kontak`, `/testimoni`, `/ketentuan`, dan `/privasi`. Tinjau ketentuan dan kebijakan privasi sebelum rilis.

## Referensi

Alur bisnis reseller mengacu pada halaman publik VIPayment [profil](https://vip-reseller.co.id/page/api/profile), [prabayar](https://vip-reseller.co.id/page/api/prepaid), dan [game](https://vip-reseller.co.id/page/api/game-feature). API SakuStok adalah kontrak mandiri, bukan pengganti langsung endpoint VIPayment. Sumber teknis: [Digiflazz Buyer](https://developer.digiflazz.com/api/buyer/topup/), [TriPay](https://tripay.co.id/developer), dan [lisensi ikon layanan](docs/brand/lisensi-ikon-layanan.md).
