# AGENTS.md: SakuStok

Baca `docs/PRD.md` sebelum mengerjakan apa pun. Bagian 5 (aturan bisnis kritis) wajib dipatuhi dan wajib punya test.

## Lingkungan lokal (XAMPP di macOS)

- Lokasi proyek: `/Applications/XAMPP/xamppfiles/htdocs/sakustok`
- URL lewat Apache XAMPP: `http://localhost/sakustok/public`
- PHP untuk proyek ini WAJIB memakai PHP XAMPP, bukan PHP Homebrew:
    - `/Applications/XAMPP/xamppfiles/bin/php artisan ...`
    - Composer: `/Applications/XAMPP/xamppfiles/bin/php $(readlink -f /opt/homebrew/bin/composer) ...`
- PHP XAMPP versi 8.2.4. Ekstensi `intl` TIDAK tersedia, Redis tidak ada, `pcntl` ada.
- Database: MariaDB 10.4 XAMPP. Client di `/Applications/XAMPP/xamppfiles/bin/mysql`, user `root` tanpa password (default XAMPP). Nyalakan MySQL lewat XAMPP manager sebelum migrate.
- Node 26 dan npm tersedia. Aset dibangun dengan `npm run build` (Vite).

## Stack yang sudah terpasang

- Laravel 12 (bukan 13, karena PHP 8.2).
- Laravel Breeze (Blade + Tailwind + Alpine) untuk auth.
- `.env` masih memakai SQLite. Ganti ke MySQL saat MariaDB XAMPP sudah jalan:
    ```
    DB_CONNECTION=mysql
    DB_HOST=127.0.0.1
    DB_PORT=3306
    DB_DATABASE=sakustok
    DB_USERNAME=root
    DB_PASSWORD=
    ```
    Buat database dulu: `/Applications/XAMPP/xamppfiles/bin/mysql -u root -e "CREATE DATABASE sakustok CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`

## Penyesuaian dari PRD untuk lokal

| Di PRD (produksi)    | Di lokal sekarang                                                                                                         | Alasan                                                                |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| Filament untuk admin | Panel admin dibuat dengan Blade + Tailwind                                                                                | Filament butuh ekstensi intl yang tidak ada di PHP XAMPP              |
| Redis + Horizon      | `QUEUE_CONNECTION=database`, worker `php artisan queue:work --queue=transactions,callbacks,webhooks,poller,sync,curation` | Redis tidak ada, Horizon butuh Redis                                  |
| Octane               | Apache XAMPP biasa                                                                                                        | Octane tidak relevan untuk lokal                                      |
| Reverb               | Polling ringan di halaman riwayat                                                                                         | Hindari proses tambahan di lokal                                      |
| PostgreSQL           | MariaDB 10.4                                                                                                              | Bawaan XAMPP. Tulis query yang kompatibel dengan MySQL dan PostgreSQL |

Desain kode tetap harus siap pindah ke produksi (Laravel 13, PostgreSQL, Redis, Horizon, Octane) tanpa mengubah logika bisnis. Jangan memakai fitur khusus MariaDB.

## Aturan kerja

- Uang selalu integer rupiah (bigint). Jangan pakai float.
- Logika bisnis di `app/Services`, bukan di controller.
- Pemasok diakses lewat interface (misalnya `SupplierDriver`) dengan driver `mock`, `digiflazz` dan `omnisaku`. Default lokal `H2H_DRIVER=mock`.
- Jangan commit kredensial. Semua rahasia di `.env`.
- Jalankan test dengan `/Applications/XAMPP/xamppfiles/bin/php artisan test` setelah setiap perubahan besar.
- UI dan pesan untuk member memakai bahasa Indonesia.
