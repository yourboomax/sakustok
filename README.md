<p align="center">
  <img src="docs/assets/logo.png" width="310" alt="SakuStok H2H">
</p>

# SakuStok H2H

SakuStok membantu reseller menjual produk digital prabayar dari satu saldo, lewat panel web atau API antarsistem (H2H).

![Laravel 12](https://img.shields.io/badge/Laravel-12-b42318) ![Blade](https://img.shields.io/badge/Blade-8e3224) ![Alpine 3](https://img.shields.io/badge/Alpine-3-414c75) ![Tailwind CSS 3](https://img.shields.io/badge/Tailwind_CSS-3-0f766e)

**[PRD dan status fitur](docs/PRD.md) · [Arsitektur, alur pengguna, dan ERD](docs/DIAGRAM.md) · [Dokumentasi](#dokumentasi)**

## Ringkasan PRD

Reseller perlu tahu apakah pesanan sudah diproses sebelum mencoba lagi. Panel dan API menggunakan referensi pesanan untuk melacak hasil dan mencocokkannya dengan mutasi saldo.

- **Siapkan katalog:** cari produk, simpan favorit atau ekspor daftar harga untuk toko sendiri.
- **Isi saldo:** periksa nominal dan biaya, konfirmasikan deposit, lalu pantau pembayarannya.
- **Kirim pesanan:** ikuti status di riwayat atau terima webhook. Jika hasil belum pasti, cek referensi yang sama.
- **Uji integrasi:** coba skenario berhasil, gagal dan tertunda di lingkungan pengembangan tanpa transaksi nyata.

## Arsitektur

```mermaid
flowchart LR
    Panel[Panel reseller] --> App[Laravel]
    Client[Klien H2H] --> App
    App --> DB[(Pesanan dan saldo)]
    App --> Jobs[Antrean]
    Jobs --> Hook[Webhook reseller]
```

**Tertunda bukan berarti gagal.** Pengembalian saldo mengikuti kegagalan yang sudah dipastikan. [Ikuti alur selengkapnya](docs/DIAGRAM.md#alur-pengguna).

## Dokumentasi

- [PRD utama](docs/PRD.md) · [Diagram teknis](docs/DIAGRAM.md) · [PRD pengelolaan akses API](docs/M2_1_API_KEY_MANAGEMENT_PRD.md)
- [Peta menu reseller](docs/menu-reseller.md) · [Favorit](docs/favorit-reseller.md) · [Deposit](docs/deposit.md)
- [Webhook reseller](docs/webhook-reseller.md) · [Pemulihan pengiriman](docs/pemulihan-pengiriman.md) · [Rekonsiliasi saldo](docs/rekonsiliasi-saldo.md)
- [Kurasi katalog](docs/kurasi-katalog.md) · [Kesiapan layanan](docs/kesiapan-layanan.md) · [Identitas visual](docs/brand/README.md)
- [Kontribusi](CONTRIBUTING.md) · [Verifikasi instalasi](docs/verifikasi-instalasi.md) · [Panduan rilis dan pemulihan](docs/runbook-rilis.md)

## Pratinjau

[Tampilan ponsel](docs/pratinjau/beranda-ponsel.webp) · [Galeri desktop dan ponsel](docs/pratinjau/index.html)

<img src="docs/pratinjau/beranda-desktop.webp" width="650" alt="Beranda SakuStok dengan pilihan layanan untuk reseller">

## Menjalankan secara lokal

Gunakan PHP 8.2 atau lebih baru, Composer, Node.js 22, npm serta MySQL atau MariaDB dengan basis data kosong. Jalankan dari akar clone baru. Jangan menimpa konfigurasi instalasi lama.

```bash
cp .env.example .env
composer install
php artisan key:generate
```

Sesuaikan `APP_URL` dan `DB_*` untuk lingkungan lokal. Gunakan mode pengembangan dan data uji. Seeder menyiapkan produk simulasi; keberhasilan simulasi bukan izin mengaktifkan transaksi nyata.

```bash
php artisan migrate --seed
npm ci
npm run build
php artisan serve
```

Jalankan masing-masing perintah berikut di terminal berbeda untuk memproses pesanan, notifikasi dan tugas terjadwal:

```bash
php artisan queue:work --queue=transactions,callbacks,webhooks,poller,sync,curation
php artisan schedule:work
```

Daftar dan verifikasi akun uji. Bila email diarahkan ke log lokal, gunakan tautan di log tanpa membagikannya. Dari menu integrasi, unduh CSV daftar harga atau gunakan skrip CLI untuk membuat katalog JSON privat. Halaman **Status layanan** membedakan kesiapan pembelian dan deposit.

> **Instalasi lokal hanya untuk pengembangan.** Layanan produksi berjalan di [sakustok.id](https://sakustok.id), dengan ketersediaan terbaru di [Status layanan](https://sakustok.id/status). Jangan memakai kredensial atau basis data produksi di komputer lokal. Transaksi API pengembangan memakai produk simulasi. Untuk pengujian, periksa pula [aktivasi dan kuota deposit](docs/aktivasi-dan-kuota-deposit.md).

### Catatan pengelolaan

- Penawaran baru dari jalur Digiflazz perlu dikurasi sebelum dijual. Periksa kategori, nominal dan format tujuan, lalu aktifkan produk yang sudah siap. Paket baru Omnisaku mengikuti [aturan katalog di PRD](docs/PRD.md#produk-harga-engine).
- Daftar produk, Atur margin, Kategori, Seller, Arsip produk dan Katalog pemasok adalah halaman admin terpisah. Pilih **Otomatis dari margin** agar harga SKU mengikuti modal dan persentase di **Atur margin**. SKU yang belum punya persentase memakai tambahan rupiah lamanya, sedangkan SKU terkunci mempertahankan harga dan status manual.
- Akun admin dan kebijakan 2FA dijelaskan di [akses admin](docs/akses-admin.md).
- Saat menangani selisih, cocokkan riwayat mutasi dan transaksi melalui panduan rekonsiliasi. Pengiriman webhook dapat diperiksa dan diulang terpisah dari pemesanan.
- Periksa dampak kebijakan retensi tanpa menghapus catatan dengan `php artisan h2h:prune-logs --dry-run`. Lihat juga [notifikasi operasional](docs/TELEGRAM_OPS.md).

## Struktur folder

| Lokasi                              | Peran                                              |
| ----------------------------------- | -------------------------------------------------- |
| `routes/`                           | Panel, API, autentikasi dan jadwal                 |
| `app/Services/`                     | Katalog, harga, transaksi, mutasi dan rekonsiliasi |
| `app/Jobs/`                         | Pemrosesan transaksi serta pengiriman webhook      |
| `resources/views/`, `resources/js/` | Templat Blade dan interaksi panel                  |
| `database/`, `tests/`               | Migrasi, seeder dan tes                            |

## Pengujian

[PHPUnit](phpunit.xml) memakai SQLite di memori untuk pengujian biasa. Setelah build, jalankan:

```bash
php artisan test
php artisan test --filter='H2hTest|MemberOrderTrackingTest|IntegrationToolsTest'
```

Untuk konfirmasi pembelian di peramban, lihat [MemberBrowserTest](tests/Feature/MemberBrowserTest.php). SQLite tidak membuktikan perilaku penguncian InnoDB. Ikuti [panduan uji konkurensi](docs/wallet-innoDB.md) hanya pada basis data uji khusus yang boleh dihapus.
