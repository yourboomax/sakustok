# SakuStok Full Technical Audit

> **Status Audit:** READ-ONLY — tidak ada source code, konfigurasi, branch, migrasi, atau database yang diubah.
> **Tanggal Audit:** 20 Desember 2026
> **Repositori:** `https://github.com/omnisaku/sakustok.git` (`D:\sakustok\sakustok`)
> **Branch & Commit yang Diaudit:** `main` @ `bdcf139` (`Verifikasi sesi kunci Digiflazz dan lindungi pengiriman cadangan (#16)`)
> **Catatan Akses & Pengujian:** Tidak ada file `.env`, kredensial produksi, atau transaksi nyata ke Digiflazz/TriPay yang diakses maupun dijalankan. Pengujian otomatis (`php artisan test`) tidak dijalankan pada audit ini; analisis pengujian berbasis inspeksi statis file test dan `.github/workflows/tests.yml`.

---

## 1. Executive Summary

SakuStok H2H adalah platform reseller produk digital dan API H2H berbasis **Laravel 12** (`v12.77.0`), **PHP ^8.2**, **Blade + Tailwind CSS 3 + Alpine.js**, dengan arsitektur yang **jauh lebih matang pada sisi keamanan transaksi dan integritas saldo** dibandingkan aplikasi reseller Laravel pemula pada umumnya.

**Temuan paling penting bagi Developer 2:**

1. **Seluruh branch remote sudah ter-merge ke `main`.** Sebanyak **8 branch remote** (`origin/feature/h2h`, `origin/feature/katalog-otomatis`, `origin/feature/keamanan-auth`, `origin/feature/panel-ala-vip`, `origin/fix/kunci-katalog-digiflazz`, `origin/perf/katalog-ringan`, `origin/fix/jadwal-cron-hosting`, `origin/fix/timeout-daftar-harga`) memiliki `ahead=0` terhadap `main`. Tidak ada commit fitur yang "tertinggal" di branch terpisah.
2. **Engine inti keuangan, konkurensi pemasok, dan webhook sudah sangat kuat.** `WalletService`, `TransactionService`, `TransactionProcessor`, `DigiflazzSendLock`, dan `WebhookService` menerapkan pemotongan saldo atomik, ledger `balance_mutations` sebagai sumber kebenaran, idempotency `(user_id, ref_id)`, state machine ketat, serialisasi kunci sesi DB (`GET_LOCK` / `pg_advisory_lock` / `flock`) antara pengirim Digiflazz dan callback, serta klaim webhook reseller sebelum POST.
3. **Kesenjangan terbesar terhadap target panel sekelas VIPayment** berada pada:
   - **Operasional bisnis & analitik:** Dashboard admin belum memiliki omzet, profit/margin, statistik bulanan, grafik transaksi, atau ekspor laporan.
   - **Manajemen produk & transaksi massal:** Belum ada *bulk edit* margin/markup (termasuk markup persentase), tier harga reseller (`product_prices.tier` masih hardcoded `public`), filter tanggal di transaksi admin, ekspor CSV admin, maupun hapus/arsip produk.
   - **Integrasi produk & pembayaran:** Pascabayar (`cmd: pasca`) belum ada, `POST /api/v1/check-id` produksi belum ada (selalu HTTP 503), deposit hanya TriPay (3 kanal: `QRIS`, `BRIVA`, `BNIVA`) tanpa e-wallet/bank lain/transfer manual/preview biaya.
   - **Pengalaman reseller & developer:** Tidak ada live polling di `/riwayat` (padahal flash message menjanjikannya), tidak ada halaman detail pesanan reseller, tidak ada pencabutan (revoke) API key, tidak ada kirim ulang webhook manual dari panel, dan halaman `/docs` belum memuat contoh respons lengkap, multi-bahasa, maupun tabel kode error terstruktur.
   - **Bug nyata & drift dokumentasi:** Validasi `destination`/`zone` di `OrderRequest` hanya menerima angka (menolak Riot ID/Valorant, server Genshin `os_asia`, dll.), `ImportAllCatalogOffers` hanya menyetel `needs_zone = true` untuk `Mobile Legends`, `ProfileController::destroy()` berisiko error 500 FK constraint bagi akun yang pernah bertransaksi, `member-status.blade.php` menampilkan label Inggris mentah `active`/`inactive`, dan **belum ada konfigurasi `TrustProxies`** untuk deployment di belakang reverse proxy/Cloudflare.

**Keterbatasan Benchmark VIPayment:**
Akses langsung ke `https://vip-reseller.co.id/` dan `https://vip-reseller.co.id/page/demo-admin` melalui browser otomatis gagal karena *Chrome remote debugging* (`DevToolsActivePort`) tidak aktif di lingkungan audit ini, dan pencarian web tidak menghasilkan tampilan DOM atau rincian halaman `demo-admin`. Sesuai aturan audit, **tidak ada tampilan VIPayment yang dikarang**. Evaluasi UI/UX dan kelengkapan fitur di Bagian 14 didasarkan pada source code aktual SakuStok, referensi yang sudah tercantum di `docs/PRD.md` serta `README.md`, dan kriteria benchmark yang diminta pada prompt.

---

## 2. Current Project Architecture

SakuStok memakai arsitektur monolith Laravel 12 dengan pemisahan layer yang rapi dan konsisten:

```mermaid
flowchart TD
    User["Pengguna Web (Reseller / Admin)"] --> Web["routes/web.php, auth.php, admin.php"]
    H2H["Klien Toko Eksternal (API H2H)"] --> Api["routes/api.php (/api/v1/*)"]
    Ext["Digiflazz & TriPay Webhook"] --> Cb["routes/api.php (/api/callbacks/*)"]

    Web --> MW1["ForceHttps -> SecurityHeaders -> Auth/Verified/Can:admin/BotGuard"]
    Api --> MW2["AuthenticateH2h (HMAC-SHA256, Timestamp, IP Whitelist, Rate Limit, api_logs)"]
    Cb --> MW3["DigiflazzCallbackRequest (HMAC-SHA1) / TripayCallbackRequest (HMAC-SHA256)"]

    MW1 --> Ctrl["Controllers + FormRequests"]
    Ctrl --> Act["app/Actions (Read/Presentation: AdminPanel, MemberPanel, OperationsMonitor, SupplierCatalog)"]
    Ctrl --> Svc["app/Services (Business Logic)"]
    MW2 --> Svc
    MW3 --> Svc

    Svc --> Wallet["WalletService (Atomik + Ledger)"]
    Svc --> Trx["TransactionService & TransactionProcessor"]
    Svc --> Dep["DepositService & TripayDriver"]
    Svc --> Sync["CatalogSyncService & Import*Offer"]
    Svc --> WH["WebhookService"]
    Svc --> Sec["FraudMonitor & SecurityEvents & AdminAudit"]

    Trx --> Q1["Queue: transactions, poller"]
    WH --> Q2["Queue: webhooks"]
    Sched["routes/console.php (Scheduler)"] --> Sync
    Sched --> Trx
    Sched --> Dep
    Sched --> Sec
    Sched --> Recon["AdminReconciliationService"]

    Q1 --> Lock["DigiflazzSendLock (GET_LOCK / pg_advisory_lock / flock)"]
    Lock --> Supp["SupplierDriver: DigiflazzDriver / MockDriver"]
    Wallet --> DB[("MySQL / MariaDB / PostgreSQL / SQLite (test)")]
    Trx --> DB
    Dep --> DB
    Sync --> DB
    Sec --> DB
```

### Audit Struktur Direktori

| Direktori | Isi Aktual & Peran |
|---|---|
| `app/Actions/` | 4 query/presenter action: `AdminPanel`, `MemberPanel`, `OperationsMonitor`, `SupplierCatalog`. |
| `app/Console/Commands/` | 3 perintah Artisan: `sakustok:digiflazz`, `sakustok:admin:create`, `webhooks:recover`. Perintah lain (`h2h:sync`, `h2h:import-all`, `h2h:settle-stopped`, `h2h:monitor`) didefinisikan di `routes/console.php`. |
| `app/Http/Controllers/` | 9 controller utama + 2 API controller (`Api/H2hController`, `Api/CredentialController`) + 9 controller auth Breeze. |
| `app/Http/Middleware/` | 4 middleware: `AuthenticateH2h`, `ForceHttps`, `GuardAgainstBots`, `SecurityHeaders`. Belum ada `TrustProxies` eksplisit. |
| `app/Http/Requests/` | 27 FormRequest (14 Admin, 3 Auth, 2 Member, 8 root) — cakupan validasi sangat baik. |
| `app/Jobs/` | 2 job antrean: `ProcessTransaction` dan `DispatchMemberWebhook`. |
| `app/Models/` | 11 model Eloquent (`User`, `ApiCredential`, `Balance`, `BalanceMutation`, `Category`, `Deposit`, `Product`, `ProductPrice`, `SupplierProduct`, `Transaction`, `TransactionAttempt`). Tidak ada model untuk `audit_logs`, `fraud_alerts`, `catalog_syncs`, `catalog_offers`, `webhook_deliveries`, `reconciliations`, `settings` (diakses via `DB::table`). |
| `app/Providers/` | `AppServiceProvider` (Gate `admin`, pagination view, HTTPS prod, listener `SecurityEvents`, rate limiter IP, aturan `Password::defaults()`, binding `SupplierDriver`). |
| `app/Services/` | 26 file service termasuk `Suppliers/` (`SupplierDriver`, `DigiflazzDriver`, `DigiflazzSendLock`, `MockDriver`) dan `Deposits/` (`DepositService`, `TripayDriver`). |
| `bootstrap/` | `app.php` (routing, middleware, exception renderer API/web, `trimStrings(except: ['default_margin'])`) dan `providers.php`. |
| `config/` | Konfigurasi standar Laravel + 2 konfigurasi domain: `config/h2h.php` dan `config/security.php`. |
| `database/` | 14 file migrasi (3 bawaan Laravel + 11 domain SakuStok), 1 factory (`UserFactory`), 1 seeder (`DatabaseSeeder`). |
| `docs/` | 7 dokumen: `PRD.md`, `deposit.md`, `pemeriksaan-margin.md`, `pemulihan-pengiriman.md`, `webhook-reseller.md`, `brand/README.md`, `brand/lisensi-ikon-layanan.md`. |
| `lang/id/` | Translasi bahasa Indonesia (`auth.php`, `pagination.php`, `passwords.php`, `validation.php`). |
| `public/` | Entrypoint web + aset statis (`images/sakustok/`, dsb.). |
| `resources/` | Blade views (17 admin, 8 member, 2 API, 7 auth, 3 profile, 2 publik, 3 layouts, 37 components), `css/app.css`, `js/app.js`, dan skrip klien `resources/client/sakustok-sync.php`. |
| `routes/` | `web.php`, `admin.php`, `api.php`, `auth.php`, `console.php`. |
| `storage/` | Penyimpanan framework/app/logs standar Laravel. |
| `tests/` | 22 file Feature test, 3 file Unit test, 5 file helper/worker uji konkurensi (`RaceDatabase.php`, `RaceTestCase.php`, `supplier-process.php`, `webhook-worker.php`, `TestCase.php`). |

**Catatan ketidaksesuaian dengan `docs/PRD.md` (disengaja oleh `AGENTS.md`):**
- Admin panel memakai Blade + Tailwind (bukan Filament, karena ekstensi `intl` tidak ada di PHP XAMPP).
- Antrean memakai `database` (bukan Redis + Horizon).
- Realtime memakai halaman refresh manual (belum ada Reverb maupun polling JS aktual di `/riwayat`).
- Database lokal `.env.example` memakai MySQL/MariaDB (`sakustok_operasional`), sementara CI memakai SQLite.

---

## 3. Technology Stack

Seluruh versi diverifikasi langsung dari `composer.json`, `composer.lock`, `package.json`, `config/*`, `.env.example`, dan `.github/workflows/tests.yml`.

| Lapisan | Teknologi & Versi Terverifikasi | Bukti File |
|---|---|---|
| Bahasa Server | PHP `^8.2` (CI menguji matrix PHP `8.2` dan `8.4`, Composer `2.11.4`) | `composer.json`, `.github/workflows/tests.yml` |
| Framework Backend | Laravel Framework `v12.77.0` (`^12.0`), Laravel Tinker `v2.11.1` | `composer.json`, `composer.lock` |
| HTTP Client | Guzzle `7.19.1` (lewat Laravel `Http` facade) | `composer.lock` |
| Autentikasi Web | Laravel Breeze `v2.4.3` (Blade + session + `MustVerifyEmail`) | `composer.json`, `app/Models/User.php`, `routes/auth.php` |
| Frontend Templating & JS | Blade + Alpine.js `^3.4.2` + Axios `^1.11.0` | `package.json`, `resources/js/app.js` |
| Styling & Build | Tailwind CSS `^3.1.0` + `@tailwindcss/forms` `^0.5.2` + PostCSS + Vite `^7.0.7` (`laravel-vite-plugin` `^2.0.0`). *Catatan:* `@tailwindcss/vite` `^4.0.0` tercantum di `devDependencies` tetapi **tidak dipakai** di `vite.config.js` maupun `app.css`. | `package.json`, `vite.config.js`, `resources/css/app.css` |
| Database | Default `config/database.php`: `sqlite`; default `.env.example`: `mysql` (`sakustok_operasional`); kompatibel `mariadb` & `pgsql` (`DigiflazzSendLock` mendukung ketiga driver + SQLite). | `config/database.php`, `.env.example`, `DigiflazzSendLock.php` |
| Session & Cache | `SESSION_DRIVER=database` (`SESSION_COOKIE=sakustok_session`, `http_only=true`, `same_site=lax`, `encrypt=false`), `CACHE_STORE=database`. | `.env.example`, `config/session.php` |
| Queue System | `QUEUE_CONNECTION=database` (`retry_after=90`). Nama queue yang digunakan: `transactions`, `poller`, `webhooks`. *(Queue `callbacks`, `sync`, `curation` disebut di `README.md`/`PRD.md` tetapi tidak dipakai job mana pun di kode saat ini.)* | `config/queue.php`, `TransactionService.php`, `TransactionProcessor.php`, `WebhookService.php` |
| Scheduler / Cron | Laravel Schedule di `routes/console.php`: `h2h:monitor` (1 mnt), `h2h:poll` (1 mnt), `h2h:expire` (1 mnt), `h2h:sync` (30 mnt), `h2h:reconcile` (harian `00:30` WIB). | `routes/console.php` |
| Payment Gateway | TriPay (closed payment, `api` / `api-sandbox`) — 3 kanal aktif di config: `QRIS`, `BRIVA`, `BNIVA`. | `config/h2h.php`, `app/Services/Deposits/TripayDriver.php` |
| Provider Digital | Digiflazz Buyer API prabayar (`/cek-saldo`, `/price-list` prepaid, `/transaction`) + `MockDriver` untuk unit test. | `app/Services/Suppliers/DigiflazzDriver.php`, `MockDriver.php` |
| Proteksi Bot | `BotGuard` internal (honeypot `website_url`, token waktu terenkripsi `_form_started`) + integrasi opsional Cloudflare Turnstile. | `config/security.php`, `app/Services/BotGuard.php` |
| Localization & Timezone | `APP_LOCALE=id`, fallback `en`; timezone config aplikasi tetap `UTC` (konversi `Asia/Jakarta` dilakukan manual di view/query). | `config/app.php` |
| Mail | Default `.env.example`: `MAIL_MAILER=log` (belum ada konfigurasi mailer produksi di repo). | `.env.example` |
| Testing & Lint | PHPUnit `11.5.58` (`^11.5.50`), Mockery `1.6.15`, Laravel Pint `v1.30.7`, Collision `^8.6`. | `composer.json`, `composer.lock`, `phpunit.xml` |

---

## 4. Git Branch Analysis

Pemeriksaan dijalankan menggunakan `git status`, `git remote -v`, `git branch -avv`, `git show-ref`, `git tag -l`, `git stash list`, `git branch -a --merged main`, `git branch -a --no-merged main`, `git merge-base`, `git rev-list --count`, dan `git diff --shortstat`.

- **Working tree:** bersih (`nothing to commit, working tree clean`) pada branch lokal `main` (`bdcf139`), sinkron dengan `origin/main`.
- **Tags:** tidak ada. **Stashes:** tidak ada.
- **Branch lokal:** hanya `main`.
- **Branch remote:** ditemukan **8 branch** (3 lebih banyak dari 5 branch yang tertulis pada pemeriksaan awal di prompt: `origin/feature/h2h`, `origin/feature/katalog-otomatis`, dan `origin/perf/katalog-ringan`).
- **Branch belum di-merge (`--no-merged main`):** **KOSONG (0 branch).** Semua 8 branch remote merupakan ancestor langsung dari `main` (`ahead=0`, diff terhadap `merge-base` = kosong).

| Branch | Commit Terakhir | Status Merge | Perubahan Utama | Rekomendasi |
|---|---|---|---|---|
| `main` (`origin/main`) | `bdcf139` (2026-12-20 03:19 WIB) | Base branch (aktif) | Seluruh fitur PR #1–#16 termasuk hardening konkurensi Digiflazz & webhook | Gunakan sebagai dasar branch baru Developer 2 |
| `origin/feature/h2h` | `8a5d149` (2026-12-19 04:16 WIB) | **Merged** ke `main` (PR #1, `ahead=0`, `behind=25`) | Sinkronisasi katalog Digiflazz (`CatalogSyncService`), `ImportCatalogOffer`, pusat monitoring (`/admin/monitoring`), `FraudMonitor`, `SecurityEvents`, skrip `sakustok-sync.php`, workflow CI GitHub Actions | Tidak relevan dikembangkan lagi; aman dihapus dari remote setelah konfirmasi tim |
| `origin/feature/katalog-otomatis` | `bb4085d` (2026-12-19 08:24 WIB) | **Merged** ke `main` (PR #2, `ahead=0`, `behind=22`) | `ImportAllCatalogOffers`, perintah `sakustok:digiflazz`, middleware `ForceHttps` untuk mencegah error 419 | Sudah selesai & masuk `main`; aman dihapus |
| `origin/feature/keamanan-auth` | `e792d6a` (2026-12-19 08:51 WIB) | **Merged** ke `main` (PR #3, `ahead=0`, `behind=19`) | `BotGuard`, `GuardAgainstBots`, `SecurityHeaders` + CSP, `RegisterRequest` (WA + S&K + block disposable email), `ForgotPasswordRequest`, rate limiter IP, locale default `id` | Sudah selesai & masuk `main`; aman dihapus |
| `origin/feature/panel-ala-vip` | `651f964` (2026-12-19 14:40 WIB) | **Merged** ke `main` (PR #4, `ahead=0`, `behind=17`) | Mengganti `dashboard.blade.php` menjadi panel member multi-halaman ala VIPayment: sidebar bertingkat (`member-menu`), `/beli`, `/deposit`, `/deposit/riwayat`, `/riwayat`, `/mutasi`, `/daftar-harga`, `/laporan`, dan `MemberPanel` | Sudah masuk `main`; jadikan referensi gaya UI, **tidak perlu** dikerjakan ulang dari branch ini |
| `origin/fix/kunci-katalog-digiflazz` | `041e649` (2026-12-19 16:28 WIB) | **Merged** ke `main` (PR #5, `ahead=0`, `behind=15`) | `DIGIFLAZZ_CATALOG_KEY` terpisah (baca-saja untuk `price-list`/`cek-saldo`), penerusan kode `rc` dari respons HTTP 400 Digiflazz | Sudah selesai & masuk `main`; aman dihapus |
| `origin/perf/katalog-ringan` | `68c55de` (2026-12-19 16:53 WIB) | **Merged** ke `main` (PR #6, `ahead=0`, `behind=13`) | Optimasi katalog 12 ribu produk: query datar `CatalogService`, migrasi `products_catalog_index`, lazy-load nominal per brand di `/beli`, pagination `/daftar-harga` | Sudah selesai & masuk `main`; aman dihapus |
| `origin/fix/jadwal-cron-hosting` | `273e3a3` (2026-12-19 17:01 WIB) | **Merged** ke `main` (PR #7, `ahead=0`, `behind=11`) | Jadwal rekonsiliasi diubah ke `00:30` WIB & sync ke tiap 30 menit agar selalu terpanggil oleh cron hosting `*/5` dan `*/6` + `ScheduleTest` | Sudah selesai & masuk `main`; aman dihapus |
| `origin/fix/timeout-daftar-harga` | `e7f0337` (2026-12-19 17:05 WIB) | **Merged** ke `main` (PR #8, `ahead=0`, `behind=9`) | Timeout 60 detik khusus endpoint `price-list` di `DigiflazzDriver` (transaksi tetap 12 detik) | Sudah selesai & masuk `main`; aman dihapus |

**Catatan konflik & tumpang tindih antar-branch:**
- Karena seluruh 8 branch sudah ter-merge secara berurutan ke `main` (PR #1–#8, merge commit), **tidak ada risiko konflik antar-branch yang tertunda**.
- Branch-branch tersebut masih tersisa di remote kemungkinan karena dibuat sebelum PR #9 (`58b666e`) yang mengaktifkan aturan *squash merge & auto-delete branch* (`CONTRIBUTING.md`).
- **Tumpang tindih historis yang perlu diketahui:** `feature/panel-ala-vip` (PR #4) dan `perf/katalog-ringan` (PR #6) sama-sama mengubah `MemberPanel.php` dan `member/buy.blade.php`, sementara `fix/kunci-katalog-digiflazz` (PR #5), `fix/timeout-daftar-harga` (PR #8), PR #14 (`619ce6a`), dan PR #16 (`bdcf139`) sama-sama mengubah `DigiflazzDriver.php`. Seluruh perubahan tersebut sudah terintegrasi rapi di `main`.

---

## 5. Commit History Analysis

Total terdapat **28 commit** di `main` (rentang 18–20 Desember 2026), dari `9d87732` hingga `bdcf139`.

| Periode / PR | Commit | Author | Ringkasan Pekerjaan |
|---|---|---|---|
| Fondasi (18 Des) | `9d87732` | SakuStok Development | Portal reseller awal, saldo atomik (`WalletService`), transaksi, API H2H v1, driver `mock` & `digiflazz` |
| Panel Admin & Company (18 Des) | `5604fc1` | SakuStok Development | Panel admin H2H, `seller_order_logs` & restore prioritas, halaman Company publik, navigasi reseller |
| PR #1 (19 Des) | `8a5d149` / `4de17cf` | Dwi Jatmiko | Sinkronisasi katalog, `MonitoringController`, `FraudMonitor` (10 aturan awal), `SecurityEvents`, `sakustok-sync.php`, CI |
| PR #2 (19 Des) | `be472a2`, `bb4085d` / `20e3daa` | Dwi Jatmiko | `ImportAllCatalogOffers`, perintah `sakustok:digiflazz`, `ForceHttps` |
| PR #3 (19 Des) | `b85de0b`, `e792d6a` / `1efef4c` | Dwi Jatmiko | `BotGuard`, `SecurityHeaders`/CSP, validasi registrasi Indonesia, anti-enumerasi lupa sandi, locale `id` |
| PR #4 (19 Des) | `651f964` / `c98ae93` | Dwi Jatmiko | Panel member multi-halaman ala VIPayment (mengganti `dashboard.blade.php`) |
| PR #5 (19 Des) | `041e649` / `02a7a42` | Dwi Jatmiko | `DIGIFLAZZ_CATALOG_KEY` terpisah dan parsing kode `rc` dari HTTP 400 |
| PR #6 (19 Des) | `68c55de` / `a013488` | Dwi Jatmiko | Query katalog datar untuk 12 ribu SKU, indeks `products_catalog_index`, lazy brand→nominal |
| PR #7 (19 Des) | `273e3a3` / `3402ae8` | Dwi Jatmiko | Penyesuaian jadwal cron hosting 5/6 menit + `ScheduleTest` |
| PR #8 (19 Des) | `e7f0337` / `fe31d7a` | Dwi Jatmiko | Timeout 60 detik unduhan daftar harga Digiflazz |
| PR #9 (19 Des) | `58b666e` | Dwi Jatmiko | `CODEOWNERS`, template PR, `CONTRIBUTING.md` |
| PR #11 (19 Des) | `c881aca` | Muhammad Irfan Rahman | Pemulihan saldo pesanan tertahan > 15 menit & validasi digit margin impor (`parseMargin`, `parseDefaultMargin`) |
| PR #10 (19 Des) | `6e3a592` | Muhammad Irfan Rahman | Matrix CI PHP 8.2 & 8.4, Composer 2.11.4, `composer audit --locked` |
| PR #12 (19 Des) | `6f4311f` | Muhammad Irfan Rahman | `send_token`, `buyer_hash`, `initial_rejection`, cegah pengiriman pasca-final, `h2h:settle-stopped`, `SupplierRaceTest` (759 baris baru) |
| PR #13 (19 Des) | `acd4c1f` | Muhammad Irfan Rahman | Klaim webhook reseller (`event_id`, `claim_token`, `post_started_at`, `outcome`), `webhooks:recover`, `WebhookRaceTest` |
| PR #14 (19 Des) | `619ce6a` | Muhammad Irfan Rahman | Serialisasi cek Digiflazz dan callback lewat `DigiflazzSendLock` sampai byte pertama terunggah |
| PR #15 (20 Des) | `7d6482f` | Muhammad Irfan Rahman | Isolasi DB & queue untuk tes konkurensi (`RaceDatabase`, `RaceTestCase`, `RaceIsolationTest`) |
| PR #16 (20 Des) | `bdcf139` | Muhammad Irfan Rahman | Verifikasi kepemilikan sesi kunci (`owns()`, `connection_id()`, `pg_locks`) dan perlindungan pengiriman cadangan + `DigiflazzBoundaryTest` & `DigiflazzSendLockTest` |

**Pola kolaborasi:** Repositori sudah memiliki 2 kontributor aktif (Dwi Jatmiko fokus fitur/panel/hosting, Muhammad Irfan Rahman fokus keandalan transaksi/race condition/CI). Developer 2 sangat disarankan **tidak menyentuh ulang** mekanisme `DigiflazzSendLock`, `TransactionProcessor`, dan `WebhookService` tanpa memahami `docs/pemulihan-pengiriman.md` dan `docs/webhook-reseller.md`.

---

## 6. Implemented Features

Fitur di bawah ini **terverifikasi menyeluruh** dari route → controller → request → action/service → model/DB → view (serta memiliki file Feature/Unit test di `tests/`).

| Fitur | Bukti Utama (File / Class / Route) | Test Terkait |
|---|---|---|
| Registrasi, login, logout, lupa/reset sandi, verifikasi email | `routes/auth.php`, `RegisteredUserController`, `RegisterRequest` (WA unik, S&K, blok disposable email), `AuthenticatedSessionController`, `PasswordResetLinkController` (anti-enumerasi), `BotGuard`, `SecurityHeaders` | `Auth/*Test.php`, `SecurityHardeningTest.php` |
| Saldo atomik & ledger mutasi | `WalletService::change()`, `balances`, `balance_mutations` (`unique_ledger_entry`), `TradingMode::guard()` | `H2hTest.php`, `AdminPanelTest.php` |
| Engine transaksi, idempotency, state machine, failover, refund otomatis | `TransactionService::create()`, `TransactionProcessor`, `ProcessTransaction`, `DigiflazzSendLock`, `transactions`, `transaction_attempts` | `H2hTest.php`, `SupplierRaceTest.php`, `DigiflazzBoundaryTest.php`, `DigiflazzSendLockTest.php` |
| Pemulihan pesanan tertahan & CLI operator | `TransactionProcessor::recoverLocked()`, `settleStoppedSend()`, `h2h:settle-stopped` | `H2hTest.php`, `SupplierRaceTest.php` |
| Webhook keluar reseller terverifikasi & anti-duplikasi | `WebhookService`, `DispatchMemberWebhook`, `webhooks:recover`, `webhook_deliveries` | `H2hTest.php`, `WebhookRaceTest.php`, `RaceIsolationTest.php` |
| API H2H v1 inti (HMAC-SHA256, timestamp, IP whitelist, rate limit, ETag) | `routes/api.php`, `AuthenticateH2h`, `H2hController` (`balance`, `products`, `transactions`, `transactions/{ref_id}`) | `H2hTest.php`, `ClientCatalogTest.php` |
| Skrip sinkron katalog klien + ekspor CSV produk | `ClientCatalogController`, `resources/client/sakustok-sync.php` (ETag + atomic write + `flock`), `/integrasi/produk.csv` (anti formula injection) | `ClientCatalogTest.php` |
| Sinkronisasi katalog prabayar Digiflazz + pemetaan seller manual & massal | `CatalogSyncService`, `SupplierCatalogController`, `ImportCatalogOffer`, `ImportAllCatalogOffers`, `catalog_syncs`, `catalog_offers`, `sakustok:digiflazz` | `CatalogSyncTest.php` |
| Panel member (multi-halaman) | `MemberController`, `MemberPanel`, `resources/views/member/*` (`/dashboard`, `/beli`, `/riwayat`, `/riwayat/unduh`, `/deposit`, `/deposit/riwayat`, `/mutasi`, `/daftar-harga`, `/laporan`) | `MemberFlowTest.php` |
| Panel admin operasional | `AdminController`, `AdminPanel`, `AdminCatalog`, `AdminOperations`, `AdminTransactionService`, `AdminReconciliationService`, `AdminAudit`, `routes/admin.php` | `AdminPanelTest.php` |
| Monitoring, 11 log metadata & anti-fraud (11 aturan) | `MonitoringController`, `OperationsMonitor`, `FraudMonitor`, `SecurityEvents`, `security_events`, `fraud_alerts` | `MonitoringTest.php` |
| Halaman Company publik & moderasi | `HomeController`, `CompanyService`, `company.blade.php`, `/admin/company` (`contact_messages`, `newsletter_subscribers`, `testimonials`) | `PublicLaunchTest.php`, `BrandingTest.php` |
| Jadwal cron tahan hosting 5/6 menit | `routes/console.php` | `ScheduleTest.php` |
| Pembentukan admin lewat CLI | `CreateAdminCommand` (`sakustok:admin:create`) | — *(manual/CLI)* |

---

## 7. Partially Implemented Features

| Fitur | Kondisi Sekarang | File / Route Terkait | Yang Belum Selesai | Dampak | Rekomendasi |
|---|---|---|---|---|---|
| **Cek ID / Nickname Game** | Endpoint `POST /api/v1/check-id` hanya simulasi di `sandbox`; di produksi selalu HTTP 503 (`code: 22`). Tidak ada tombol/UI Cek ID di `/beli`. | `CatalogService::checkId()`, `H2hController::checkId()`, `resources/views/member/buy.blade.php` | Integrasi cek nickname produksi (provider/validator eksternal + caching sesuai FR-23) + tombol Cek ID di halaman beli. | Reseller rawan salah ketik ID game. | Implementasikan adapter cek nickname ber-cache (P1). |
| **Deposit & Payment Gateway** | Alur `DepositService` + `TripayDriver` + callback HMAC-SHA256 sudah solid, tetapi hanya mendukung 3 metode (`QRIS`, `BRIVA`, `BNIVA`), tidak bisa diuji live tanpa `ordersEnabled()`, tidak ada preview biaya, dan tidak ada cek status ulang ke TriPay. | `config/h2h.php:18`, `TradingMode::depositsEnabled()`, `DepositService.php`, `TripayDriver.php`, `member/deposit.blade.php` | Tambah kanal e-wallet/VA lain/retail, opsi transfer bank manual (bila bisnis butuh), tampilkan estimasi biaya sebelum bayar, tombol cek status tagihan TriPay, dan pisahkan flag aktivasi deposit bila diperlukan. | Opsi pembayaran terlalu terbatas untuk reseller Indonesia. | Perluas metode TriPay + UI estimasi biaya (P1). |
| **Manajemen API Key Reseller** | Bisa *generate/regenerate* kunci sandbox & production, set IP whitelist & webhook URL. | `CredentialController`, `CredentialService`, `api/credentials.blade.php` | Tidak ada tombol **revoke/hapus/nonaktifkan** API key, tidak ada tombol **salin (copy)**, tidak ada filter/pagination log API & webhook, tidak ada **kirim ulang (resend) webhook manual**. | Reseller tidak bisa langsung mencabut kunci yang bocor tanpa mengganti ulang dan mengetik sandi, serta sulit debug webhook. | Tambah revoke key, copy button, resend webhook, dan halaman log penuh (P1/P2). |
| **Riwayat Transaksi Reseller (`/riwayat`)** | Tabel + filter status/tanggal/cari + ekspor CSV sudah jalan. | `MemberController::order()`, `member/history.blade.php` | Pesan flash mengatakan *"Status diperbarui otomatis di halaman ini"*, padahal **tidak ada polling/auto-refresh JS** dan **tidak ada halaman/modal detail transaksi** (tidak menampilkan `trx_id`, `message`, waktu final, atau mutasi terkait). | Ekspektasi reseller keliru saat menunggu transaksi `pending`. | Tambah polling ringan (10–15 detik saat ada `pending`) + detail transaksi (P1/P2). |
| **Profil Pengguna (`/profile`)** | Edit `name`/`email`, ubah sandi, hapus akun. | `ProfileController`, `ProfileUpdateRequest`, `resources/views/profile/*` | Nomor **WhatsApp** (yang wajib saat daftar) tidak ditampilkan dan tidak bisa diubah di `/profile`. Edit email tidak menerapkan blokir disposable domain / `email:rfc,dns`. | Reseller tidak bisa mengelola kontak WA; inkonsistensi validasi email. | Tampilkan & validasi edit WA + selaraskan validasi email (P2). |
| **Produk & Harga Admin** | CRUD kategori, CRUD produk satu per satu, mapping seller, prioritas & restore prioritas, kunci SKU, blokir seller, impor satu/semua. | `AdminController`, `AdminCatalog`, `admin/products.blade.php`, `admin/product.blade.php` | Tidak ada **hapus/arsip produk**, **bulk edit margin/status**, **markup persentase (%)**, **multi-tier harga** (`product_prices.tier` hardcoded `'public'`), **filter kategori** di `/admin/produk`, maupun **deskripsi/icon/format tujuan** per produk. | Mengelola 12.000 SKU satu per satu tidak realistis secara operasional. | Tambah filter kategori + bulk markup (nominal/%)/status + arsip SKU (P1/P2). |
| **Manajemen Member Admin** | Daftar, pencarian nama/email, filter status aktif/beku, freeze/unfreeze, koreksi saldo + audit. | `AdminPanel::members()`, `AdminPanel::member()`, `admin/members.blade.php`, `admin/member.blade.php` | Tidak ada **tambah member**, **edit data member**, kolom/pencarian **WhatsApp**, filter status verifikasi email, atau tampilan **API credentials** member (metadata prefix/IP/last used). | Admin tidak bisa membantu onboarding/koreksi data member atau mengecek konfigurasi IP member saat komplain API. | Tambah edit member + kolom WA + tab API key metadata (P2). |
| **Manajemen Transaksi Admin** | Filter q/status/mode/today/review/stale, lihat attempt mentah, flag/resolve, cek ulang, refund manual (khusus failed + belum direfund). | `AdminPanel::orders()`, `AdminTransactionService`, `admin/transactions.blade.php`, `admin/transaction.blade.php` | Tidak ada **filter rentang tanggal** (`from`/`until`), dropdown mode **tidak menampilkan `sandbox`**, tidak ada **ekspor CSV**, tidak ada **profit/margin** per transaksi, dan **detail webhook** di halaman transaksi tidak menampilkan `event_id`, `outcome`, `delivered_at`, `next_retry_at`. | Audit harian & troubleshooting webhook jadi lambat. | Lengkapi filter tanggal, opsi mode sandbox, profit, info webhook lengkap, CSV (P2). |
| **Rekonsiliasi & Laporan Admin** | Hitung modal sukses harian (`expected`) vs input manual `reported` pemasok + cek selisih saldo member. | `AdminReconciliationService`, `admin/reconciliation.blade.php` | Belum ada **impor mutasi pemasok**, belum menghitung **omzet (SUM price) dan laba kotor (SUM price - cost)**, belum ada filter tanggal/ekspor CSV laporan keuangan. | Pemilik tidak dapat melihat profitabilitas bisnis dari panel. | Tambah kolom omzet/profit/jumlah sukses & halaman laporan admin (P1/P2). |
| **Dokumentasi API (`/docs`)** | Penjelasan auth HMAC, daftar 5 endpoint, 1 contoh PHP, panduan `sakustok-sync.php`. | `resources/views/api/docs.blade.php` | Tidak ada contoh respons JSON tiap endpoint & webhook, tidak ada contoh cURL/Node/Python, kode error hanya satu paragraf tanpa tabel HTTP status, tidak ada jadwal retry webhook, tidak ada `TEST-TIMEOUT` di kartu sandbox `/integrasi`. | Developer eksternal butuh waktu lama/tanya CS untuk integrasi. | Perombakan `/docs` lengkap + OpenAPI/Postman (P2). |
| **Pengaturan Sistem Admin** | Hanya `min_deposit`, `default_margin`, dan kontak publik (`address`, `hotline`, `support_email`). | `AdminOperations::settings()`, `company()`, `admin/settings.blade.php`, `admin/inbox.blade.php` | Tidak ada nama/identitas website, upload logo/favicon, SEO meta, pengumuman dinamis member, pengaturan fee/kanal deposit, pengaturan markup global, atau toggle maintenance mode. | Kustomisasi operasional & branding masih terkunci di kode/env. | Tambah modul pengaturan sistem bertahap (P2/P3). |
| **Katalog Publik SEO** | Meta description + canonical dasar di `/` dan halaman Company. | `welcome.blade.php`, `company.blade.php` | Tidak ada `sitemap.xml`, `robots.txt` dinamis, Open Graph tags, `schema.org` JSON-LD, halaman `/produk/{kategori}` / `/produk/{brand}`, maupun `/api-h2h` / `/reseller` (sesuai PRD §11). | Potensi SEO organik belum tergarap. | Tambahkan OG, sitemap, schema.org & halaman SEO kategori (P3). |

---

## 8. Missing Features

Fitur berikut **belum diimplementasikan sama sekali** di source code saat ini:

1. **Multi-provider / manajemen provider di Admin** — Tidak ada tabel `providers`, tidak ada halaman daftar/konfigurasi provider, hanya hardcode `digiflazz` dan `mock` (`config/h2h.php`).
2. **Produk Pascabayar (PPOB Tagihan: PLN, BPJS, PDAM, Internet, dll.)** — `DigiflazzDriver::pricelist()` hanya mengirim `cmd: prepaid`; tidak ada endpoint inquiry/pay tagihan.
3. **Skor otomatis seller (`seller_scores`) & auto-reorder** — Disebut di `docs/PRD.md` FR-61 dan queue `curation`, belum ada tabel, service, atau job-nya.
4. **Tier / Level Member & Harga Bertingkat** — `product_prices.tier` ada di skema, tetapi semua kode mengunci `'public'`; tidak ada tabel/menu level reseller (Basic/Pro/H2H). *(Catatan: PRD v1.0 memang menundanya di luar MVP.)*
5. **2FA (TOTP) opsional & Manajemen Sesi Aktif / Notifikasi Perangkat Baru** — Disebut di `docs/PRD.md` FR-02/FR-03, belum ada kolom `two_factor_secret`, middleware, maupun halaman keamanan akun.
6. **Deposit Manual (Transfer Bank + Kode Unik / Bukti Transfer)** — Hanya TriPay closed payment.
7. **Grafik & Analitik Dashboard** — Tidak ada library chart (Chart.js/ApexCharts) maupun SVG chart di admin maupun reseller panel.
8. **Pengumuman / Banner Dinamis (Admin → Reseller)** — Blok "Informasi terbaru" di `member/home.blade.php:54` masih teks statis hardcoded.
9. **Notifikasi Eksternal (Email/WhatsApp/Telegram)** — Tidak ada alert otomatis saat saldo Digiflazz menipis, fraud alert `critical`, transaksi tertahan, deposit berhasil, atau login perangkat baru.
10. **Kampanye Email Newsletter** — Tabel `newsletter_subscribers` & moderasi unsubscribe ada, tetapi pengiriman email belum terhubung.
11. **Sistem Tiket Bantuan / Live Support di Panel** — Hanya formulir kontak publik `/kontak` → `/admin/company` (tanpa thread balasan per reseller).
12. **Auto-retry / Requeue Transaksi oleh Admin** — Admin hanya bisa `check` (cek ulang referensi yang sama), bukan kirim ulang terkendali atau batal/paksa refund dengan alur eskalasi. *(Untuk keamanan, jangan membuka "force gagal" tanpa bukti pemasok; perlu prosedur khusus.)*
13. **OpenAPI / Swagger Spec & Postman Collection**.
14. **Pencarian/filter lanjutan di `admin/deposits` & ekspor CSV admin** (transaksi, deposit, member, mutasi, rekonsiliasi).
15. **Program/endpoint Refund/Pembatalan & Retensi Log Otomatis** (`api_logs`, `security_events`, `catalog_syncs` belum punya command pruning terjadwal).

---

## 9. Admin Panel Analysis

Seluruh route berada di bawah `/admin` (`routes/admin.php`) dengan middleware `auth`, `verified`, `can:admin`, `cache.headers:no_store;private`.

| Kategori Benchmark | Status di SakuStok | Detail Bukti & Kesenjangan |
|---|---|---|
| **Dashboard — Total reseller** | **Tersedia** | `AdminPanel::dashboard()` → `User::where('role', 'member')->count()` (`admin/index.blade.php`). Belum dipisah aktif vs beku / terverifikasi. |
| **Dashboard — Total transaksi** | **Parsial** | Hanya transaksi **hari ini** per status (`pending`, `success`, `failed`) + antrean `stale > 15 mnt`. Belum ada total bulan ini / keseluruhan. |
| **Dashboard — Penjualan, Pendapatan, Keuntungan** | **Tidak tersedia** | Tidak ada angka omzet (`SUM(price)`), modal (`SUM(cost)`), maupun laba (`SUM(price - cost)`). |
| **Dashboard — Statistik harian/bulanan & grafik** | **Tidak tersedia** | Tidak ada chart tren harian/bulanan ataupun perbandingan periode. |
| **Dashboard — Aktivitas terbaru** | **Parsial** | Hanya menampilkan `Antrean tinjauan` (max 10 transaksi review/stale) & jumlah kasus fraud terbuka. Tidak menampilkan deposit terbaru atau pendaftaran member terbaru. |
| **Manajemen Reseller — Daftar & Detail** | **Tersedia** | `/admin/member`, `/admin/member/{member}` (`AdminPanel::members/member`). |
| **Manajemen Reseller — Tambah & Edit** | **Tidak tersedia** | Tidak ada form tambah atau edit nama/email/WA/verifikasi reseller. |
| **Manajemen Reseller — Aktivasi/Deaktivasi/Blokir** | **Tersedia** | Aksi `freeze` / `unfreeze` (wajib alasan + password admin + audit log). *Catatan:* akun `frozen` masih bisa login ke web panel meski diblokir dari transaksi/deposit/API. |
| **Manajemen Reseller — Riwayat transaksi, deposit, saldo** | **Tersedia** | Menampilkan 15 mutasi (berhalaman), 10 deposit terakhir, 10 transaksi terakhir, serta koreksi saldo atomik ber-idempotency (`request_id`). Tidak ada tautan "lihat semua transaksi/deposit member ini". |
| **Manajemen Produk — Kategori** | **Tersedia (tanpa hapus)** | Create & edit kategori di `/admin/produk` (`AdminCatalog::category()`). Tidak ada hapus/urutkan/ikon kategori. |
| **Manajemen Produk — Daftar, Tambah, Edit** | **Tersedia** | `/admin/produk`, `/admin/produk/baru`, `/admin/produk/{product}`. |
| **Manajemen Produk — Hapus / Nonaktifkan** | **Parsial** | Hanya ubah status `active`/`inactive`/`disturbed`. Tidak ada hapus/soft-delete produk. |
| **Manajemen Produk — Harga modal, jual, markup** | **Parsial** | Modal ada di `supplier_products.cost`, harga jual & `min_margin` (rupiah) ada di `product_prices`. Belum ada markup persentase (%) dan belum ada bulk update. |
| **Manajemen Produk — Sinkronisasi, cari, filter** | **Tersedia (kurang filter kategori)** | `/admin/katalog` punya cari + filter status + filter kategori. `/admin/produk` hanya punya cari + filter status (tanpa filter kategori/brand/locked). |
| **Manajemen Provider — Daftar & konfigurasi** | **Tidak tersedia** | Hanya 1 baris ringkasan di `/admin/pengaturan`: `Driver: ... · Antrean: ...`. |
| **Manajemen Provider — API credentials & koneksi** | **Parsial (CLI only)** | Dikonfigurasi via `.env` / `php artisan sakustok:digiflazz`. Cek koneksi hanya via tombol `Perbarui saldo` di dashboard & `Tarik harga Digiflazz` di `/admin/katalog`. |
| **Manajemen Provider — Monitoring respons & log error** | **Tersedia** | `/admin/monitoring/log` (sumber `attempts`, `callbacks`, `catalog`, `jobs`) + payload mentah di `/admin/transaksi/{id}`. |
| **Manajemen Pesanan — Daftar, detail, status** | **Tersedia** | `/admin/transaksi`, `/admin/transaksi/{transaction}`. |
| **Manajemen Pesanan — Cari & filter tanggal** | **Parsial** | Cari (`ref_id`, `trx_id`, `destination`), filter `status`, `mode` (opsi `sandbox` hilang dari UI), `today`, `review`, `stale`. **Tidak ada filter rentang tanggal**. |
| **Manajemen Pesanan — Pemrosesan, refund, retry, rekonsiliasi** | **Tersedia (terbatas aman)** | `check` (cek referensi sama), `flag`/`resolve`, `refund` (khusus failed + sudah didebit + belum direfund), halaman `/admin/rekonsiliasi`. Belum ada retry manual antar-seller / force-check TriPay / impor mutasi pemasok. |
| **Pengaturan — Identitas, logo, favicon** | **Tidak tersedia** | Logo/favicon statis di `public/images/sakustok/`. |
| **Pengaturan — Kontak, harga, deposit** | **Parsial** | Kontak di `/admin/company`; `min_deposit` & `default_margin` di `/admin/pengaturan`. |
| **Pengaturan — Metode pembayaran, API, sistem** | **Tidak tersedia** | Metode pembayaran terkunci di `config/h2h.php:18`; tidak ada UI konfigurasi fee/batas waktu/rate limit/maintenance. |

---

## 10. Reseller Panel Analysis

Seluruh fitur berada di `routes/web.php` dengan middleware `auth`, `verified` (kecuali `/profile` hanya `auth`).

| Fitur | Status Klasifikasi | Bukti Backend & UI | Catatan / Bug |
|---|---|---|---|
| Registrasi akun | **Tersedia lengkap** | `RegisteredUserController`, `RegisterRequest`, `auth/register.blade.php` | Validasi WA + S&K + disposable email + BotGuard. Catatan: pesan UI bilang min 10 karakter padahal non-prod `min(8)`. |
| Login & Logout | **Tersedia lengkap** | `AuthenticatedSessionController`, `LoginRequest`, `auth/login.blade.php` | Akun `frozen` masih bisa login ke web panel (hanya diblokir transaksi/deposit/API/CSV). |
| Lupa & Reset Password | **Tersedia (bug minor)** | `PasswordResetLinkController`, `NewPasswordController`, `auth/forgot-password.blade.php`, `reset-password.blade.php` | `NewPasswordController::store()` tidak `strtolower()` email (risiko gagal di DB case-sensitive seperti PostgreSQL). |
| Dashboard | **Tersedia lengkap** | `MemberController::index()`, `MemberPanel::home()`, `member/home.blade.php` | `Informasi terbaru` masih hardcoded; tile `Produk populer` menampilkan label Inggris `active` karena `member-status.blade.php` tidak punya mapping `'active'`. |
| Profil pengguna | **Tersedia (parsial)** | `ProfileController`, `profile/edit.blade.php` | Tidak menampilkan/mengizinkan ubah `whatsapp`. Hapus akun bisa HTTP 500 karena FK constraint jika user punya transaksi/deposit/API key/testimoni. |
| Informasi saldo | **Tersedia lengkap** | `WalletService::amount()`, tampil di dashboard, `/beli`, `/deposit`, `/mutasi` | Konsisten memakai integer rupiah. |
| Deposit saldo & riwayat | **Tersedia (terbatas gateway)** | `DepositController`, `DepositService`, `TripayDriver`, `member/deposit.blade.php`, `member/deposits.blade.php` | Hanya 3 kanal TriPay, tanpa preview biaya, tanpa filter/cari di `/deposit/riwayat`, dan terkunci jika `ordersEnabled() === false`. |
| Riwayat mutasi saldo | **Tersedia lengkap** | `MemberController::mutations()`, `member/mutations.blade.php` | Filter jenis mutasi ada; belum ada filter tanggal & pencarian/ekspor CSV mutasi. |
| Katalog / Daftar harga | **Tersedia lengkap** | `MemberController::prices()`, `ClientCatalogController::csv()`, `member/prices.blade.php` | Pagination 50 item, filter kategori/brand/search, unduh CSV. |
| Detail produk | **Tidak tersedia** | — | Hanya ada ringkasan di `/beli` dan `/daftar-harga` (tidak ada deskripsi, catatan cut-off, atau estimasi proses). |
| Pencarian produk | **Tersedia** | Di `/daftar-harga` (server-side SKU/nama) dan filter brand client-side di `/beli` | Di `/beli` hanya mencari nama brand yang tampil (bukan SKU/nama produk). |
| Pemesanan produk | **Tersedia (bug validasi format)** | `MemberController::order()`, `OrderRequest`, `TransactionService`, `member/buy.blade.php` | **Bug:** `destination`/`zone` wajib digit saja (`[0-9]`), belum ada tombol Cek ID game, belum ada modal konfirmasi akhir sebelum debit. |
| Riwayat pesanan | **Tersedia (kurang UX)** | `MemberController::history()`, `export()`, `member/history.blade.php` | Flash message menjanjikan auto-update padahal **tidak ada polling JS**; tidak ada link/modal detail pesanan. |
| Detail pesanan & status transaksi | **Tidak tersedia (halaman khusus)** | Data hanya tampil dalam satu baris list di `/riwayat` | Tidak menampilkan `trx_id`, `message` normalisasi, mutasi refund, atau tombol salin SN. |
| Dokumentasi API | **Tersedia (parsial)** | `/docs` → `resources/views/api/docs.blade.php` | Kurang contoh respons JSON, cURL/Node/Python, tabel kode error, jadwal retry webhook. |
| Pengaturan API key | **Tersedia (parsial)** | `CredentialController`, `CredentialService`, `api/credentials.blade.php` | Tidak ada revoke key, tombol copy, resend webhook, log penuh, dan timestamp log tampil UTC mentah (bukan WIB). |

---

## 11. Digiflazz Integration Analysis

Diperiksa menyeluruh dari `config/h2h.php`, `DigiflazzDriver.php`, `DigiflazzSendLock.php`, `CatalogSyncService.php`, `ImportCatalogOffer.php`, `ImportAllCatalogOffers.php`, `TransactionProcessor.php`, `DigiflazzCallbackRequest.php`, dan `routes/api.php`.

| Aspek | Kondisi Implementasi | Temuan & Risiko |
|---|---|---|
| **Autentikasi & Pemisahan Kunci** | `md5(username + key + suffix)` (`depo`, `pricelist`, `ref_id`). `DIGIFLAZZ_CATALOG_KEY` opsional baca-saja untuk `price-list` & `cek-saldo`; transaksi tetap memakai `DIGIFLAZZ_API_KEY`. | **Sangat baik.** Mencegah Production Key membuka jalur order sebelum live. Catatan: `balance()` hanya menerima `is_int($amount)`, akan mengembalikan `null` bila JSON mengembalikan string/float. |
| **Mode Testing & Guard** | `DigiflazzDriver::transaction()` memblokir pengiriman saat `DIGIFLAZZ_TESTING !== false`. `TradingMode::guard()` mengunci kelas mode di `settings.trading_mode` agar DB simulasi/testing/live tidak tercampur. | **Sangat baik.** |
| **Verifikasi Signature Callback** | `DigiflazzCallbackRequest::authorize()` memverifikasi `X-Hub-Signature: sha1=` + `HMAC-SHA1(secret, rawBody)` memakai `hash_equals()`, wajib JSON & tanpa query string. | **Sangat baik.** |
| **Sinkronisasi Katalog & Harga** | `CatalogSyncService::run()` memakai `Cache::lock('catalog:sync', 600)`, batas global 5 menit antar admin/CLI/scheduler, validasi ketat seluruh baris (duplikat case-insensitive, tipe boolean status/stok, angka bulat harga/stok), pembatalan atomik bila ada baris rusak, upsert per 100 baris, update harga otomatis `cost + min_margin` untuk SKU tidak terkunci. | **Perhatian performa:** Untuk 12.000+ SKU, `updateMappings()` melakukan `lockForUpdate()` dan Eloquent `save()`/`update()` satu per satu di dalam satu DB transaction panjang → rawan timeout atau lock contention di shared hosting. |
| **Impor Produk (`ImportAllCatalogOffers`)** | Menarik semua `catalog_offers` aktif yang belum terpetakan dan langsung menjadikannya `status = 'active'`, `locked = false`. | **2 Risiko Penting:** (1) `needs_zone` hanya di-regex `/mobile\s*legends/i` (`ImportAllCatalogOffers.php:59`) — game lain yang butuh Server/Zone ID (mis. Genshin, HSR, Ragnarok, dll.) akan salah aktif tanpa zona! (2) Menyalin `product_name`, `brand`, dan sanitasi `buyer_sku_code` langsung menjadi nama/SKU publik (berpotensi melanggar PRD Tujuan #3 soal menyembunyikan identitas pemasok) + query N+1 saat cek SKU bentrok (`ImportAllCatalogOffers.php:93`). |
| **Update Status & Penanganan Timeout** | Timeout `price-list` = **60 detik**, transaksi/cek saldo = **12 detik**, `connectTimeout = 3` detik, `withoutRedirecting()`. Timeout/RC `01`/`70` dianggap `pending`, **bukan gagal**. RC `43/62/66/68/69` hanya dianggap gagal bila `initial_rejection` (POST pertama); penolakan pada cek ulang tidak menimpa status transaksi asal. | **Sangat baik & akurat.** |
| **Serialisasi Cek Ulang vs Callback** | `DigiflazzSendLock` menggunakan kunci sesi DB (`GET_LOCK` di MySQL/MariaDB, `pg_advisory_lock` di PostgreSQL, `flock` di SQLite) sampai byte unggahan pertama (`uploaded > 0`), disertai verifikasi kepemilikan sesi (`connection_id()` / `pg_locks`) sebelum kirim dan di dalam retry transaksi callback. | **Sangat matang.** *Catatan kecil:* nama lock `'sakustok.digiflazz.'.$orderId` belum menyertakan prefix nama database; jika 2 instance DB berbagi 1 server MySQL, lock `orderId` yang sama dapat saling tunggu. |
| **Callback Processing** | `routes/api.php:20` memproses callback secara sinkron (menunggu lock hingga 20 detik). | Disengaja demi serialisasi dengan `DigiflazzSendLock` (`docs/pemulihan-pengiriman.md`). Risiko: jika worker menahan lock > 20 detik, Digiflazz bisa menerima HTTP 503 dan tidak selalu mengulang callback. |
| **Failover Seller** | Failover hanya dijalankan pada RC gagal tertentu (`02`, `53`, `55`, `58`, `71`, `74`, dan `initial_rejection` `43/62/66/68/69`); RC `51/52/54/57/59/72/73/84` langsung final `failed` + refund tanpa failover. `supplier_ref_id` unik per attempt (`'S'.Str::ulid()`). | **Sangat baik.** |
| **Cek Koneksi & Logging Error** | Penolakan HTTP 400 dengan `data.rc` (41, 42, 45, 83) dipetakan ke pesan ramah Indonesia tanpa menyimpan pesan mentah pemasok. | **Baik.** Namun belum ada notifikasi saldo rendah atau logging terstruktur untuk kegagalan HTTP non-`rc` Digiflazz. |
| **Rekonsiliasi Digiflazz** | Jadwal harian `00:30` WIB menghitung modal sukses hari sebelumnya (`expected`) dan membandingkannya dengan angka `reported` yang diisi admin manual. | Belum ada impor otomatis mutasi/statement eksternal Digiflazz. |
| **Pascabayar (`cmd: pasca`)** | **Belum tersedia.** | Perlu modul terpisah (`inquiry` + `pay` + kolom tagihan/admin). |

---

## 12. Deposit & Wallet Analysis

### A. Balance & Wallet (`WalletService`, `balances`, `balance_mutations`)

| Aspek | Status | Bukti Implementasi | Catatan |
|---|---|---|---|
| Penyimpanan saldo | **Sangat baik** | `balances.amount` (`bigInteger`, integer rupiah, unik `user_id`) | Tidak memakai `float` di mana pun. |
| Sumber kebenaran mutasi | **Sangat baik** | `balance_mutations` (`type`, `amount` signed, `balance_after`, `reference_type`, `reference_id`, `note`) | Unique constraint `unique_ledger_entry` (`reference_type`, `reference_id`, `type`) mencegah double debit/refund/deposit. |
| Pengurangan & penambahan atomik | **Sangat baik** | `WalletService::change()` (`WalletService.php:61-74`): conditional `decrement` (`where amount >= -$amount`) & conditional `increment` (`where amount <= PHP_INT_MAX - $amount`) | Mencegah saldo negatif dan integer overflow secara atomik di level DB. |
| Pencegahan race condition `balance_after` | **Perlu penyempurnaan kecil** | `WalletService.php:76`: memanggil `$this->amount($userId)` (plain `SELECT` tanpa `lockForUpdate()`). | Aman jika tidak ada plain `SELECT` pada `balances` sebelumnya di transaksi yang sama. Untuk menjamin kebal terhadap stale snapshot MySQL `REPEATABLE READ` bila caller masa depan membaca saldo lebih dulu, gunakan `lockForUpdate()` saat membaca `balance_after`. |
| Idempotency & pencegahan double debit | **Sangat baik** | Transaksi: unique `(user_id, ref_id)`. Koreksi admin: unique `audit_logs.request_id` (UUID) + `lockForUpdate()`. | Teruji di `H2hTest` dan `AdminPanelTest`. |
| Audit trail | **Sangat baik** | Semua koreksi saldo manual wajib alasan (`5–200` karakter), konfirmasi password admin, tercatat di `audit_logs` + `balance_mutations`. | Tidak bisa dihapus/diubah dari panel. |

### B. Order Processing (`TransactionService`, `TransactionProcessor`)

- **Alur:** Validasi akun (`verified`, tidak `frozen`) → cek idempotency `(user_id, ref_id)` → cek `TradingMode::ordersEnabled()` → validasi produk aktif, `needs_zone`, `max_price`, ketersediaan seller dalam margin → `DB::transaction`: insert `transactions` (`pending`) + `WalletService::purchase()` + `ProcessTransaction::dispatch()->onQueue('transactions')->afterCommit()`.
- **Catatan unik `(user_id, ref_id)` lintas mode:** Karena constraint unik tidak mencakup kolom `mode` (`2026_12_18_000003_create_h2h_tables.php:121`), `ref_id` yang dipakai di `sandbox` tidak dapat dipakai ulang di `production` oleh user yang sama (HTTP 409 kode `24`). Sudah didokumentasikan di `/docs`, tetapi penting diketahui reseller.
- **Pencegahan double order:** Selain unique `(user_id, ref_id)`, `ProcessTransaction` memakai middleware `WithoutOverlapping('transaction:'.$id)->dontRelease()->expireAfter(90)` dan `transactions.send_token`.
- **Pengelolaan status pending > 15 menit:** `TransactionProcessor::poll()` dan `recoverLocked()` menandai `needs_review = true` jika masih memegang `send_token` atau ada attempt ambigu, atau otomatis gagal+refund jika tidak ada attempt terkirim / semua attempt gagal pasti.

### C. Deposit (`DepositService`, `TripayDriver`, `TripayCallbackRequest`)

| Aspek | Status | Detail |
|---|---|---|
| Deposit otomatis (TriPay) | **Tersedia** | Closed payment (`QRIS`, `BRIVA`, `BNIVA`), signature create `HMAC-SHA256(merchant + merchant_ref + amount, private_key)`, redirect ke `checkout_url` (validasi prefix `https://tripay.co.id/`). |
| Deposit manual / transfer bank / e-wallet | **Tidak tersedia** | Tidak ada OVO/DANA/ShopeePay/LinkAja, VA BCA/Mandiri/Permata/BSI, retail, maupun transfer bank manual. |
| Callback verification & idempotency | **Sangat baik** | `TripayCallbackRequest`: cek `X-Callback-Event === 'payment_status'`, `HMAC-SHA256` raw body, `is_closed_payment === 1`, wajib JSON tanpa query. `DepositService::callback()`: `lockForUpdate()`, cocokkan `gateway_ref`, `method`, `total_amount`, `fee_customer`, `amount_received`, tahan `REFUND`, konflik, dan pembayaran telat ke `needs_review = true`. |
| Penambahan saldo otomatis | **Tersedia** | `WalletService::creditDeposit()` dalam DB transaction yang sama dengan update `status = 'paid'`. |
| Pembayaran ganda | **Tercegah** | Cek `$deposit->status !== 'unpaid'` + unique ledger `('deposit', $deposit->id, 'deposit')`. |
| Celah operasional | **Perlu perbaikan** | (1) `TradingMode::depositsEnabled()` menggantungkan deposit pada `ordersEnabled()` (tidak bisa menguji/buka deposit TriPay terpisah dari Digiflazz live). (2) Jika `TripayDriver::create()` gagal/timeout, deposit tertahan `unpaid` + `needs_review` tanpa fasilitas cek status ke TriPay API. (3) Tidak ada batas kuota jumlah invoice `unpaid` aktif per user (hanya throttle `5/menit`). (4) Hanya 1 jam expiry hardcoded (`now()->addHour()`), tidak bisa diatur admin. |

---

## 13. API H2H Analysis

### Daftar Lengkap Endpoint API (`routes/api.php`)

| Method | Endpoint | Middleware | Controller / Handler | Fungsi | Status |
|---|---|---|---|---|---|
| `GET` | `/api/v1/balance` | `AuthenticateH2h` | `Api\H2hController@balance` | Cek saldo rupiah (sandbox mengembalikan tetap `1000000`). | Selesai |
| `GET` | `/api/v1/products` | `AuthenticateH2h` | `Api\H2hController@products` | Daftar SKU, harga, ketersediaan + `meta` + header `ETag` (`304 Not Modified`). | Selesai (tanpa paginasi — pertimbangkan untuk 12k+ SKU) |
| `POST` | `/api/v1/check-id` | `AuthenticateH2h` | `Api\H2hController@checkId` | Cek nickname game (`sandbox` simulasi; `production` HTTP 503). | Parsial |
| `POST` | `/api/v1/transactions` | `AuthenticateH2h` | `Api\H2hController@store` | Buat order baru (idempotent per `user_id + ref_id`). | Selesai |
| `GET` | `/api/v1/transactions/{ref_id}` | `AuthenticateH2h` | `Api\H2hController@show` | Cek status transaksi milik user pada mode kunci aktif. | Selesai |
| `POST` | `/api/callbacks/tripay` | `TripayCallbackRequest` | `DepositController@callback` | Webhook pembayaran TriPay (`payment_status`). | Selesai |
| `POST` | `/api/callbacks/digiflazz` | `DigiflazzCallbackRequest` | Closure di `routes/api.php:20` | Webhook status Digiflazz (diproses sinkron di bawah `DigiflazzSendLock`). | Selesai |

### Evaluasi Keamanan & Kesiapan untuk Reseller Eksternal

- **Kelebihan kuat:**
  - `api_key` hanya disimpan sebagai `SHA-256` hash (`api_key_hash`) + `api_key_prefix`; `secret` dienkripsi (`encrypted` cast) dan hanya tampil sekali saat dibuat.
  - Wajib `X-API-Key`, `X-Timestamp` (toleransi ±300 detik), `X-Signature` (`HMAC-SHA256(timestamp + "." + rawBody, secret)` via `hash_equals`).
  - Menolak query string dan memastikan `GET` ber-body kosong & `POST` wajib `application/json`.
  - IP whitelist wajib di mode `production` (`code: 12`, HTTP 403).
  - Rate limit `300/menit` per IP dan `120/menit` per API key (`code: 29`, HTTP 429).
  - Format respons konsisten (`success`, `code`, `data` / `message`), dan identitas pemasok (seller, WA, Telegram, modal, `buyer_sku_code`) tidak pernah bocor.
  - Webhook keluar memuat `X-SakuStok-Event`, `X-SakuStok-Event-Id`, dan `X-SakuStok-Signature`, dengan proteksi SSRF (`CURLOPT_RESOLVE` IPv4 publik + `withoutRedirecting()` + `proxy => ''`).
- **Keterbatasan untuk reseller eksternal:**
  - **Tidak ada endpoint/tombol revoke API key** atau rotasi secret dengan *grace period*.
  - **Tidak ada IPv6 support** pada SSRF guard webhook (`WebhookService.php:91`: `gethostbyname` + `FILTER_FLAG_IPV4` saja).
  - **Tidak ada webhook test/ping button** & **tidak ada resend webhook manual** di `/integrasi`.
  - `GET /api/v1/products` mengembalikan seluruh katalog sekaligus (`full: true`) tanpa kompresi/paginasi opsional (tetapi terbantu `ETag`).
  - `api_logs.request` hanya menyimpan `{mode, bytes}` — bagus untuk privasi, tetapi reseller tidak bisa melihat `ref_id`/SKU dari request gagal di log API mereka sendiri.
  - **Tidak ada OpenAPI/Swagger** atau koleksi Postman.

---

## 14. UI/UX Comparison with VIPayment

> [!IMPORTANT]
> **Keterbatasan Akses Referensi:** Pemeriksaan langsung ke `https://vip-reseller.co.id/` dan `https://vip-reseller.co.id/page/demo-admin` tidak dapat dijalankan karena *Chrome remote debugging* (`DevToolsActivePort`) belum aktif di lingkungan audit ini. Dokumen ini **tidak mengarang** tampilan atau DOM VIPayment. Perbandingan di bawah mengevaluasi kondisi aktual UI SakuStok terhadap seluruh 16 aspek benchmark yang diminta pada prompt dan ekspektasi standar panel reseller/admin H2H.

### Evaluasi 16 Aspek UI/UX SakuStok

| # | Aspek | Lokasi File Utama | Kondisi Sekarang | Kondisi yang Diharapkan (Benchmark Panel H2H) | Rekomendasi Perbaikan |
|---|---|---|---|---|---|
| 1 | **Layout dashboard** | `resources/views/member/home.blade.php`, `resources/views/admin/index.blade.php` | Layout bersih, palet indigo–teal konsisten. Dashboard reseller sudah rapi (hero saldo + layanan + produk populer + info + deposit). Dashboard admin sangat minimalis (hanya 6 tile hitungan + antrean review). | Dashboard admin memuat KPI finansial (omzet, modal, profit, deposit), grafik tren, dan aktivitas terbaru. | Tambahkan blok KPI finansial + grafik tren + widget deposit/member terbaru di `admin/index.blade.php`. |
| 2 | **Sidebar** | `resources/views/components/member-menu.blade.php`, `components/admin/layout.blade.php` | Sidebar reseller bertingkat (`<details>`). Sidebar admin datar (13 tautan sejajar tanpa pengelompokan). **Duplikasi:** `Riwayat deposit` muncul 2× di menu reseller (di bawah *Riwayat* dan *Deposit*). | Sidebar admin dikelompokkan (Dashboard, Transaksi & Deposit, Produk & Provider, Pengguna, Laporan, Sistem). Tidak ada duplikasi menu. | Rapikan `member-menu.blade.php` (hapus duplikasi) dan kelompokkan menu admin di `components/admin/layout.blade.php`. |
| 3 | **Top navigation** | `resources/views/layouts/navigation.blade.php`, `components/admin/layout.blade.php` | Topbar bersih, ada tombol `Isi saldo` & profil di member panel. **Inkonsistensi:** tombol `Isi saldo` tetap tampil di topbar (`navigation.blade.php:10`) dan `buy.blade.php:102` meski `$depositsEnabled === false`. Tidak ada indikator saldo ringkas di topbar. | Topbar menampilkan saldo ringkas (member), notifikasi/badge antrean (admin), dan menghormati status `depositsEnabled`. | Sembunyikan/ubah CTA `Isi saldo` saat nonaktif, tampilkan badge saldo & dropdown akun (Profil, API, Keluar). |
| 4 | **Breadcrumb** | `components/member-page.blade.php`, `components/admin/layout.blade.php` | **Tidak tersedia** di seluruh halaman admin maupun member. | Breadcrumb jelas terutama di halaman dalam (`/admin/produk/{id}`, `/admin/member/{id}`, `/admin/transaksi/{id}`, `/admin/katalog/{id}`). | Tambahkan slot breadcrumb opsional di `member-page.blade.php` dan `components/admin/layout.blade.php`. |
| 5 | **Cards statistik** | `components/stat-tile.blade.php`, `admin/index.blade.php`, `member/report.blade.php` | Reseller `/laporan` sudah pakai `<x-stat-tile>`. Admin dashboard memakai `<a>` inline biasa tanpa angka omzet/profit/persentase sukses/delta harian. | Kartu KPI seragam dengan ikon, nilai `tabular-nums`, dan perbandingan periode/konteks status. | Gunakan komponen `<x-stat-tile>` lintas panel + tambah KPI omzet/profit/success rate. |
| 6 | **Tabel data** | `member/history.blade.php`, `member/prices.blade.php`, `member/mutations.blade.php`, `admin/members.blade.php`, `components/admin/orders.blade.php` | Memakai CSS grid berbasis `<div>`/`<article>` (responsif di mobile, tanpa horizontal scroll). Namun tidak ada sorting kolom, tidak ada kolom profit/margin di admin transaksi, dan tidak ada `trx_id` di ringkasan list. | Tabel terstruktur dengan sorting, badge status jelas, kolom aksi cepat (Salin SN, Detail, Cek Status). | Tambah sorting dasar & tombol salin SN/detail tanpa mengorbankan tampilan kartu mobile. |
| 7 | **Filter** | `admin/transactions.blade.php`, `admin/products.blade.php`, `member/history.blade.php`, `member/deposits.blade.php` | `admin/transactions.blade.php` **tidak punya filter tanggal** dan **tidak ada opsi `sandbox`** pada dropdown mode (`line 4`). `admin/products.blade.php` tidak punya filter kategori/brand. `member/deposits.blade.php` **tidak punya filter sama sekali**. `member/mutations.blade.php` tanpa filter tanggal. | Semua halaman riwayat memiliki filter status, rentang tanggal, kategori/metode, dan tombol reset. | Lengkapi filter tanggal di admin transaksi, mutasi, deposit admin & member; tambah opsi `sandbox` dan filter kategori produk. |
| 8 | **Search** | `member/buy.blade.php`, `member/prices.blade.php`, `admin/members.blade.php` | Pencarian server-side baik (`catalog`, `history`, `prices`, `members`, `transactions`). Namun `admin/members.blade.php` belum mencari berdasarkan **WhatsApp**; `member/buy.blade.php` hanya memfilter nama brand client-side (tidak mencari SKU/nominal). | Pencarian cepat lintas kolom penting (termasuk WA member & kode SKU). | Perluas query pencarian member (`whatsapp`) dan tambahkan quick-jump pencarian SKU di `/beli`. |
| 9 | **Pagination** | `components/pagination.blade.php` | Konsisten memakai pagination kustom di seluruh halaman list (15/20/25/30/50 item per halaman) dengan `withQueryString()`. | Baik. Pertimbangkan opsi `per_page` (20/50/100) untuk admin & pricelist. | Opsional P3: tambah selector `per_page`. |
| 10 | **Modal** | `components/modal.blade.php` | Hanya dipakai 1 kali di `profile/partials/delete-user-form.blade.php`. Halaman `/beli` tidak memakai modal konfirmasi pembayaran (hanya checkbox). Halaman `/riwayat` tidak punya modal detail pesanan. | Modal konfirmasi untuk aksi finansial (bayar, refund, koreksi saldo) dan modal detail transaksi/deposit. | Tambah modal konfirmasi order di `/beli` (tampilkan produk, tujuan, zona, harga, sisa saldo) & modal detail di `/riwayat`. |
| 11 | **Form** | `member/buy.blade.php`, `member/deposit.blade.php`, `admin/product.blade.php`, `admin/member.blade.php` | Aksesibilitas & styling input bagus (`min-h-11`/`46px`, fokus ring jelas). Kekurangan: `/beli` tidak ada tombol Cek Nickname, `/deposit` tidak menampilkan estimasi biaya per metode, `admin/product.blade.php` dan `admin/seller.blade.php` menyembunyikan seller di `<details>` tertutup. | Form transaksi memuat preview harga/biaya/nickname & validasi ramah (termasuk format ID non-numerik untuk game tertentu). | Perbarui validasi & UI `/beli`, preview biaya di `/deposit`, dan tampilan tabel seller lebih mudah dibaca di `admin/product.blade.php`. |
| 12 | **Alert dan notification** | `components/member-page.blade.php`, `components/admin/layout.blade.php`, `member/home.blade.php` | Flash notice & error `role="status"`/`role="alert"` konsisten. **Inkonsistensi:** flash di `MemberController::order()` menjanjikan *"Status diperbarui otomatis di halaman ini"*, namun tidak ada polling. Tidak ada toast/notifikasi bell icon. | Notifikasi jelas, akurat sesuai perilaku sistem, plus alert operasional (pending/deposit/tiket). | Tambah polling status di `/riwayat` dan panel pengumuman dinamis dari admin. |
| 13 | **Loading state** | `admin/catalog.blade.php`, `admin/monitoring.blade.php`, `member/buy.blade.php`, `member/deposit.blade.php` | Tombol submit kritis memakai Alpine `busy`/`sent` untuk mencegah double click. Namun navigasi filter/brand reload penuh tanpa indikator progres, dan form admin lain (`member`, `transaction`, `product`) belum punya disable-on-submit. | Semua form mutasi finansial & aksi berat menonaktifkan tombol saat submit dan menampilkan status proses. | Tambahkan guard double-submit seragam di form admin & indikator loading ringan saat pindah brand di `/beli`. |
| 14 | **Empty state** | Berbagai view (`member/*`, `admin/*`) | Sudah ada teks empty state singkat di seluruh daftar (`@empty`). Namun di `member/history.blade.php`, `member/deposits.blade.php`, dan `admin/transactions.blade.php` belum ada CTA kembali/aksi atau ikon ilustrasi. | Empty state informatif + CTA kontekstual (mis. reset filter atau beli produk pertama). | Percantik empty state utama dengan tombol reset filter / aksi relevan. |
| 15 | **Error state** | `bootstrap/app.php`, `resources/views/errors/` | **Tidak ada halaman error kustom** (`resources/views/errors/403.blade.php`, `404.blade.php`, `419.blade.php`, `500.blade.php`, `503.blade.php`) — masih memakai tampilan default Laravel berbahasa Inggris! | Halaman error bermerek SakuStok dalam bahasa Indonesia dengan tombol kembali ke beranda/panel. | Buat template error 403/404/419/429/500/503 sesuai identitas SakuStok (P2). |
| 16 | **Mobile responsiveness** | `layouts/app.blade.php`, `components/admin/layout.blade.php`, `resources/css/app.css` | Sangat baik! Ada bottom nav 5 tab di mobile untuk member & admin, drawer menu Alpine, padding `safe-area-inset-bottom`, target sentuh >= 44px. | Baik. Perlu perhatian khusus pada `member/report.blade.php:20` (`grid-cols-[1.6fr_1fr_1fr_1.2fr]`) yang agak rapat di layar 320–360px, dan `member/buy.blade.php` bila ada ratusan brand. | Uji & bungkus tabel `/laporan` dengan `overflow-x-auto` atau stack mobile; batasi/kelompokkan grid brand di `/beli`. |

**Bug UI tambahan yang ditemukan:**
- `resources/views/components/member-status.blade.php:2` tidak memuat mapping `'active'` dan `'inactive'` → `member/home.blade.php:40` merender teks Inggris **`active`** di kartu Produk Populer.
- `resources/views/api/credentials.blade.php:124,139` menampilkan timestamp `created_at` dan `delivered_at` mentah UTC tanpa konversi `Asia/Jakarta` (WIB).
- `resources/views/api/credentials.blade.php:96` tidak mencantumkan `TEST-TIMEOUT` pada daftar SKU sandbox (berbeda dari `docs.blade.php:57`).
- `resources/views/api/credentials.blade.php:1` dan `profile/edit.blade.php:1` mengirim prop `panel` ke `<x-app-layout>`, padahal `layouts/app.blade.php` tidak menggunakannya.
- `resources/views/admin/catalog.blade.php:19` dan `README.md:45,56` masih menyebut jadwal sync **10 menit** dan rekonsiliasi **00:20 WIB**, padahal aktual di `routes/console.php` adalah **30 menit** dan **00:30 WIB**.
- `resources/views/auth/register.blade.php:20` menyebut *"minimal 10 karakter..."* secara statis, padahal `AppServiceProvider.php:50` menerapkan `min(8)` di non-production.

---

## 15. Security Findings

Seluruh kode diaudit secara statis (tidak ada nilai credential/secret yang dibaca atau ditampilkan).

### Ringkasan Postur Keamanan Saat Ini (Kuat)
- **CSRF:** Aktif di seluruh form web; dikecualikan hanya untuk `routes/api.php` yang memakai autentikasi HMAC-SHA256 / signature callback.
- **XSS:** Tidak ditemukan `{!! ... !!}` di seluruh Blade view! Seluruh output di-escape otomatis; CSV export (`MemberController::export`, `ClientCatalogController::csv`) menetralisir formula injection (`=`, `+`, `@`, `-`).
- **SQL Injection:** Tidak ada interpolasi input user pada `whereRaw`/`selectRaw`/`orderByRaw`/`havingRaw`. Seluruh nilai input masuk lewat parameter binding.
- **Mass Assignment:** `User::$fillable` hanya `name`, `email`, `password` (`role`, `status`, `whatsapp`, `terms_accepted_at` ditetapkan eksplisit lewat `forceFill`). Model lain memakai `$guarded = ['id']` tetapi input selalu disaring FormRequest `validated()`.
- **Secret Handling & Encryption:** `ApiCredential::$casts['secret'] = 'encrypted'`; `api_key` di-hash `SHA-256`; `api_logs` tidak menyimpan key/secret/body mentah; `security_events` hanya menyimpan kolom eksplisit; `CreateAdminCommand` & `ConfigureDigiflazzCommand` menolak mode non-interaktif & menulis `.env` dengan `chmod 0600`.
- **Webhook & SSRF:** `WebhookService` memakai `CURLOPT_RESOLVE` ke IPv4 publik, `withoutRedirecting()`, `proxy => ''`, dan header `X-SakuStok-Signature`.
- **Security Headers:** `SecurityHeaders` menyetel `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, `COOP: same-origin`, dan CSP ketat (`frame-ancestors 'none'`, `object-src 'none'`, tanpa inline script).
- **Anti-Bot & Brute Force:** `BotGuard` + Turnstile opsional + rate limiting per-IP & per-akun (`login-ip`, `register`, `password-reset`, `h2h:ip`, `h2h:key`, serta throttle per route admin).
- **Authorisasi Admin:** `can:admin` memeriksa `role === 'admin' && !isFrozen() && hasVerifiedEmail()`; aksi sensitif meminta konfirmasi `current_password`.

### Temuan Keamanan & Risiko yang Perlu Ditangani

| ID | Tingkat | Temuan | Bukti File & Baris | Dampak | Rekomendasi |
|---|---|---|---|---|---|
| **SEC-01** | **Tinggi (P0 jika pakai proxy/CDN)** | **`TrustProxies` belum dikonfigurasi** di `bootstrap/app.php`. | `bootstrap/app.php:20-26`, `ForceHttps.php:14`, `AuthenticateH2h.php:21,37` | Jika aplikasi dijalankan di belakang reverse proxy/Cloudflare/load balancer, `$request->secure()` bisa selalu `false` (loop redirect 301), dan `$request->ip()` menjadi IP proxy sehingga **IP whitelist produksi API H2H**, rate limiter per-IP, audit IP, dan anti-fraud gagal mengenali IP asli. | Konfigurasikan `$middleware->trustProxies(at: ...)` berbasis env `TRUSTED_PROXIES` (jangan wildcard `*` tanpa kontrol jaringan) sebelum deploy di balik proxy/CDN. |
| **SEC-02** | **Sedang (P1)** | **Tidak ada fitur revoke/nonaktifkan API key** selain mengganti ulang (*regenerate*). | `routes/web.php:31-34`, `CredentialController.php` | Jika secret reseller bocor dan reseller ingin menghentikan akses seketika tanpa menerbitkan kunci baru, belum tersedia tombol cabut/nonaktifkan akses. | Tambahkan status `is_active` / aksi `DELETE /integrasi/{mode}` yang memerlukan konfirmasi sandi dan mencatat `security_events`. |
| **SEC-03** | **Sedang (P1)** | **`ProfileController::destroy()` gagal / berpotensi merusak integritas referensi** dan tidak mengecek saldo tersisa. | `ProfileController.php:40-56`, `2026_12_18_000003_create_h2h_tables.php` | FK `restrictOnDelete()` pada `api_credentials`, `balance_mutations`, `transactions`, `deposits`, `testimonials` menyebabkan error 500 saat user yang pernah beraktivitas mencoba menghapus akun; untuk akun baru tanpa histori, tidak ada logging ke `security_events`. | Tolak hapus mandiri jika saldo ≠ 0 atau ada transaksi/mutasi (arahkan ke permintaan penutupan akun via admin / soft-deactivate), dan catat event penutupan. |
| **SEC-04** | **Sedang (P2)** | **Akun `frozen` tetap bisa login ke panel web** dan mengunduh skrip/mengubah profil. | `LoginRequest.php:47-60`, `ClientCatalogController.php:14` | Meskipun transaksi, deposit, API, dan unduhan CSV/skrip ditolak (`403`), pengguna yang dibekukan masih dapat membuka sesi web dan melihat dashboard/riwayat. | Pastikan apakah kebijakan bisnis memang membolehkan akses baca; jika tidak, blokir login/sesi aktif untuk akun `frozen` dan invalidate session saat admin membekukan member. |
| **SEC-05** | **Rendah (P2)** | **`'unsafe-eval'` pada CSP `script-src` dan `'unsafe-inline'` pada `style-src`**. | `SecurityHeaders.php:22-24` | Dibutuhkan oleh Alpine.js standar, namun memperlemah pertahanan XSS jika suatu saat ada injection vector. | Evaluasi build `@alpinejs/csp` saat pengerjaan hardening fase lanjut. |
| **SEC-06** | **Rendah (P2)** | **Validasi email profil tidak konsisten dengan registrasi & password change tidak meng-logout sesi lain.** | `ProfileUpdateRequest.php:18-29`, `PasswordController.php:16-28`, `NewPasswordController.php:39` | Ganti email bisa memakai domain disposable; `NewPasswordController` tidak `strtolower($email)`; ganti sandi tidak memicu `logoutOtherDevices()` maupun notifikasi email/event keamanan. | Terapkan rule anti-disposable di `ProfileUpdateRequest`, lowercase email di `NewPasswordController`, catat `security_events` pada perubahan email/sandi, dan evaluasi logout sesi lain. |
| **SEC-07** | **Rendah (P2)** | **Belum ada `img-src` untuk QRIS/aset eksternal & tidak ada rotasi/pruning log.** | `SecurityHeaders.php:26`, `routes/console.php` | Tidak ada celah langsung saat ini, namun `api_logs`, `security_events`, dan `catalog_syncs` tumbuh tanpa batas dan tidak ada kebijakan retensi. | Tambahkan command pruning terjadwal (mis. 90/180 hari untuk log teknis; pertahankan `audit_logs` & `balance_mutations`). |
| **SEC-08** | **Rendah (P3)** | **`DigiflazzSendLock` memakai nama lock tanpa prefix DB**, dan `FraudMonitor` memakai `config('app.key')` untuk hash `destination`. | `DigiflazzSendLock.php:106`, `FraudMonitor.php:68` | Benturan lock jika 2 schema di 1 server MySQL; fingerprint alert `destination` berubah jika `APP_KEY` dirotasi. | Prefix nama lock dengan `hash('crc32b', $db->getDatabaseName())` dan gunakan kunci terpisah/versioned bila rotasi `APP_KEY` direncanakan. |
| **SEC-09** | **Rendah (P2)** | **Konfigurasi `BOT_GUARD_ENABLED`, `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`, `SESSION_SECURE_COOKIE` belum terdokumentasi di `.env.example`.** | `.env.example`, `config/security.php`, `config/session.php` | Operator mudah lupa mengaktifkan Turnstile atau `SESSION_SECURE_COOKIE=true` saat rilis produksi. | Lengkapi `.env.example` dengan variabel kosong & komentar jelas. |

---

## 16. Code Quality Findings

- **TODO / FIXME / HACK / XXX / `dd()` / `dump()` / `var_dump()`:** **0 ditemukan** di `app/`, `routes/`, `config/`, `resources/`. Sangat bersih!
- **Controller & route tanpa implementasi:** **0 ditemukan.** Semua route mengarah ke method nyata.
- **View Blade yang tidak terpakai (sisa Breeze):**
  - `resources/views/components/danger-button.blade.php`
  - `resources/views/components/dropdown-link.blade.php`
  - `resources/views/components/dropdown.blade.php`
  - `resources/views/components/nav-link.blade.php`
  - `resources/views/components/responsive-nav-link.blade.php`
  - `resources/views/components/secondary-button.blade.php`
- **CSS & dependency tidak terpakai:**
  - `package.json`: `@tailwindcss/vite` `^4.0.0` terpasang bersama `tailwindcss` `^3.1.0`, tetapi `vite.config.js` tidak memakai plugin Tailwind v4.
  - `resources/css/app.css:183-199`: selektor `#riwayat`, `#mutasi > section` adalah sisa dari `dashboard.blade.php` lama (yang sudah dihapus pada PR #4).
- **Bug/inkonsistensi kode minor:**
  1. `app/Models/Transaction.php:13`: `$hidden` mencantumkan `'request_hash'`, padahal kolom di migrasi adalah `'buyer_hash'` (tidak ada kolom `request_hash`). Kolom `cost` belum dicast ke `integer` di `$casts`.
  2. `app/Http/Requests/OrderRequest.php:15-16`: regex `destination` (`[0-9]{3,32}`) dan `zone` (`[0-9]{1,12}`) terlalu ketat untuk game/PPOB dengan ID alfanumerik (Valorant, Genshin `os_asia`, Steam, dsb.).
  3. `app/Services/ImportAllCatalogOffers.php:59`: `needs_zone` hanya mendeteksi `/mobile\s*legends/i`; baris `93` melakukan N+1 `Product::where('sku', $sku)->exists()` per item dalam impor massal.
  4. `app/Http/Requests/Admin/ImportAllOffersRequest.php:12`: memakai rule `integer`, berbeda dari `SettingRequest` yang memakai `parseDefaultMargin()` ketat (menolak `+500`, spasi).
  5. `app/Services/FraudMonitor.php:98`: menjalankan `AdminReconciliationService::discrepancies()` (agregasi penuh `SUM(amount) GROUP BY user_id` pada seluruh `balance_mutations`) **setiap 1 menit** lewat `h2h:monitor` — berpotensi jadi bottleneck besar saat ledger membesar.
  6. `app/Services/WebhookService.php:91`: `gethostbyname()` hanya IPv4, sehingga webhook domain IPv6-only otomatis `blocked`; exception non-`ConnectionException` pada `Http::post()` akan meninggalkan `claim_token` & `post_started_at` tertahan sampai pemulihan manual operator.
  7. `app/Services/TransactionProcessor.php:455-465`: tidak menggunakan model/index khusus `needs_review` saat `poll()`, serta `ProcessTransaction` tidak menetapkan `$timeout` eksplisit (mengandalkan default PHP/queue worker).
  8. `app/Services/CatalogSyncService.php:154-194`: `updateMappings()` memakai `lockForUpdate()` + Eloquent save per baris untuk 12k produk dalam satu transaksi tunggal.
  9. **Drift dokumentasi & label UI:** `README.md:45,56` dan `admin/catalog.blade.php:19` masih menyebut sync tiap 10 menit / rekonsiliasi 00:20 WIB (aktual: 30 menit / 00:30 WIB). `README.md` menyebut queue `callbacks, sync, curation` yang tidak dipakai. `docs/PRD.md` menyebut `api_credentials.api_key` dan `webhook_deliveries.response_body` yang tidak ada di migrasi aktual (diubah jadi `api_key_hash` dan dihapus demi keamanan).
  10. `app/Http/Middleware/AuthenticateH2h.php:60` dan `api_logs`: belum ada indeks pada `(user_id, created_at)` untuk query riwayat log API per member di `MemberPanel::integration()`.

---

## 17. Testing Coverage

Inventarisasi statis dari `tests/` (**25 file test**, total **143 method `test_*`**, belum termasuk ekspansi data provider `#[TestWith]`). CI (`.github/workflows/tests.yml`) menguji PHP `8.2` dan `8.4`, Composer `2.11.4`, `composer audit --locked`, `npm ci`, `npm audit`, `npm run build`, dan `php -l resources/client/sakustok-sync.php`.

### Inventaris Test Saat Ini

| File Test | Jumlah `test_*` | Fokus Cakupan |
|---|---:|---|
| `tests/Feature/SupplierRaceTest.php` | 26 | Race condition pengiriman Digiflazz, konflik callback, failover, `send_token`, pemulihan operator |
| `tests/Feature/CatalogSyncTest.php` | 17 | Sync Digiflazz, validasi baris, `DIGIFLAZZ_CATALOG_KEY`, RC HTTP 400, impor satu & massal, margin |
| `tests/Feature/H2hTest.php` | 12 | Auth HMAC, timestamp, IP, idempotency, debit atomik, refund sekali, failover, sandbox, webhook retry |
| `tests/Feature/WebhookRaceTest.php` | 10 | Klaim upaya webhook, duplikat worker, crash sebelum/sesudah POST, `webhooks:recover` |
| `tests/Feature/AdminPanelTest.php` | 9 | Otorisasi `/admin`, koreksi saldo, validasi `default_margin`, freeze, refund manual, seller priority restore, rekonsiliasi |
| `tests/Feature/MemberFlowTest.php` | 7 | Katalog publik, beli, deposit mock, riwayat, CSV, mutasi, daftar harga, laporan, TriPay callback, Digiflazz driver guard |
| `tests/Feature/MonitoringTest.php` | 6 | Dashboard monitoring, filter 11 log, aturan anti-fraud, review kasus |
| `tests/Feature/ProfileTest.php` | 6 | Edit profil, verifikasi ulang email, hapus akun tanpa transaksi |
| `tests/Feature/SecurityHardeningTest.php` | 6 | Honeypot, timing, token bot, Turnstile, rate limit IP, anti-enumerasi lupa sandi, CSP/header |
| `tests/Feature/Auth/*Test.php` (6 file) | 19 | Login, logout, register, email verification, password confirm/reset/update |
| `tests/Unit/DigiflazzSendLockTest.php` | 6 | Penguncian & verifikasi kepemilikan sesi kunci |
| `tests/Unit/RaceDatabaseTest.php` | 5 | Guard isolasi database pengujian konkurensi |
| `tests/Feature/ClientCatalogTest.php` | 3 | Unduh skrip `sakustok-sync.php`, CSV, ETag 304 |
| `tests/Feature/PublicLaunchTest.php` | 3 | Halaman Company, kontak, newsletter, testimoni |
| `tests/Feature/BrandingTest.php` | 2 | Aset logo/ikon branding |
| `tests/Feature/ExampleTest.php` | 2 | Smoke test halaman awal |
| `tests/Feature/DigiflazzBoundaryTest.php` | 1 | Batas koneksi & sesi Digiflazz |
| `tests/Feature/RaceIsolationTest.php` | 1 | Sentinel isolasi DB/queue tes race |
| `tests/Feature/ScheduleTest.php` | 1 | Validasi jadwal terhadap cron hosting `*/5` dan `*/6` |
| `tests/Unit/ExampleTest.php` | 1 | Bawaan Laravel |

### Celah Pengujian yang Belum Ada
1. **Hapus akun (`ProfileController::destroy`) dengan data terkait** (memiliki transaksi, deposit, mutasi, atau API credential) — tidak diuji sehingga bug 500 FK constraint lolos.
2. **Alur `TripayDriver::create()` gagal/timeout/invalid response** dan rekonsiliasi status TriPay (hanya callback yang diuji di `MemberFlowTest`, belum `TripayDriver` itu sendiri).
3. **Skenario `frozen` user mencoba login & mencoba semua endpoint web** (`/beli`, `/order`, `/riwayat`, `/integrasi/download`, `/integrasi/produk.csv`).
4. **Skenario validasi `OrderRequest` untuk format tujuan alfanumerik / server game non-numerik** (dan `ImportAllCatalogOffers` untuk game selain MLBB).
5. **Pengujian performa/memori untuk sinkronisasi 12.000 SKU** dan pemindaian `FraudMonitor` pada dataset besar.
6. **Test `DigiflazzCallbackRequest` dengan payload rusak / non-JSON / query string / signature salah** secara eksplisit per kasus edge (sebagian sudah ada di `H2hTest`).
7. **Test `CreateAdminCommand` & `ConfigureDigiflazzCommand`**, serta **test `NewPasswordController` dengan email huruf kapital** (mis. kompatibilitas PostgreSQL).
8. **Test browser/E2E (Dusk/Playwright)** untuk alur Alpine.js (`/beli`, `/deposit`, dropdown/drawer mobile, modal hapus akun).

---

## 18. Developer 2 Work Assignment

### A. Pekerjaan Tim Sebelumnya yang Sudah Selesai (JANGAN dikerjakan ulang)
- Auth Breeze Indonesia + BotGuard + SecurityHeaders/CSP + rate limit IP.
- Engine inti saldo atomik (`WalletService`), ledger `balance_mutations`, idempotency `(user_id, ref_id)`.
- Engine transaksi (`TransactionService`, `TransactionProcessor`), failover terkendali, `DigiflazzSendLock`, pemulihan `h2h:settle-stopped`.
- Webhook reseller aman (`WebhookService`, `event_id`, `claim_token`, SSRF IPv4 guard, `webhooks:recover`).
- Sinkronisasi katalog Digiflazz prabayar + key terpisah + timeout 60s + impor manual/massal + optimasi query 12k SKU.
- Pusat monitoring admin + 11 log metadata + 11 aturan anti-fraud + rekonsiliasi dasar.
- Panel member multi-halaman ala VIPayment + ekspor CSV + skrip `sakustok-sync.php`.
- Jadwal cron hosting `*/5` & `*/6` + CI PHP 8.2/8.4 + isolasi test race condition.

### B. Pekerjaan Tim Sebelumnya yang Belum Selesai (lanjutkan/lengkapi)
- **Deposit TriPay:** perlu kanal tambahan (e-wallet/VA/retail), preview biaya, cek status tagihan ke TriPay, dan pemisahan konfigurasi testing bila diperlukan.
- **API H2H `check-id`:** baru simulasi sandbox, produksi masih stub 503.
- **Panel reseller `/riwayat` & `/integrasi`:** live polling status pending, detail transaksi, revoke API key, copy button, resend webhook manual, konversi waktu log ke WIB, `TEST-TIMEOUT` di kartu sandbox.
- **Panel admin:** filter tanggal & opsi `sandbox` di transaksi, filter kategori di produk, info detail webhook di detail transaksi, kolom WA di member, omzet/profit di dashboard & rekonsiliasi.
- **Dokumentasi `/docs`, `README.md`, dan `admin/catalog.blade.php`:** sinkronkan jadwal cron (30 mnt / 00:30 WIB), hapus sebutan queue yang tidak dipakai, lengkapi contoh API.

### C. Pekerjaan yang Masih Berada di Branch Terpisah
- **Tidak ada.** Seluruh 8 branch remote (`origin/feature/*`, `origin/fix/*`, `origin/perf/*`) sudah 100% ter-merge ke `main`. Anda dapat mulai membuat branch baru langsung dari `main` (`bdcf139`).

### D. Fitur yang Belum Pernah Dibuat
- Produk pascabayar (PPOB tagihan: `cmd: pasca`, inquiry/pay).
- Manajemen multi-provider di panel admin.
- Tier / level member & harga bertingkat (manfaatkan `product_prices.tier`).
- 2FA (TOTP) opsional & manajemen sesi aktif / notifikasi login perangkat baru.
- Deposit manual (transfer bank + verifikasi admin).
- Grafik tren transaksi/omzet/profit (admin & reseller).
- Sistem pengumuman dinamis admin → reseller.
- Notifikasi eksternal otomatis (Telegram/Email/WA) untuk saldo Digiflazz rendah, alert `critical`, transaksi tertahan, dan deposit masuk.
- Halaman error kustom bermerek SakuStok (`403`, `404`, `419`, `429`, `500`, `503`).
- Pruning/retensi log otomatis (`api_logs`, `security_events`, `catalog_syncs`).

### E. Bug yang Perlu Diperbaiki
1. **`TrustProxies` belum dikonfigurasi** di `bootstrap/app.php` (risiko IP whitelist & redirect HTTPS loop di balik proxy/Cloudflare).
2. **`ProfileController::destroy()` error 500** akibat FK constraint bagi akun yang punya histori transaksi/deposit/API key/testimoni.
3. **`OrderRequest` menolak ID tujuan/zona alfanumerik** (hanya `[0-9]`).
4. **`ImportAllCatalogOffers` hanya mendeteksi `needs_zone` untuk Mobile Legends** + N+1 query saat buat SKU unik + kebocoran pola nama/kode pemasok ke publik.
5. **`member-status.blade.php`** menampilkan teks Inggris mentah `active`/`inactive` di dashboard member.
6. **`MemberController::order()`** menjanjikan update status otomatis di `/riwayat` padahal belum ada polling JS.
7. **`FraudMonitor::scan()`** menjalankan `SUM(amount) GROUP BY user_id` penuh setiap 1 menit.
8. **`NewPasswordController::store()`** tidak men-`strtolower()` email; `ProfileUpdateRequest` belum memblokir domain email disposable.
9. **`Transaction.php`** mencantumkan `'request_hash'` (bukan `'buyer_hash'`) di `$hidden` dan belum cast `cost => 'integer'`.
10. **`WebhookService::deliver()`** belum menangani host IPv6 & exception transport non-`ConnectionException` bisa meninggalkan klaim tertahan.
11. **`api/credentials.blade.php`** menampilkan waktu UTC mentah (bukan WIB) dan tidak mencantumkan `TEST-TIMEOUT`.
12. **Drift dokumentasi/teks UI** (sync 10 vs 30 menit, rekonsiliasi 00:20 vs 00:30 WIB, password min 10 vs 8 non-prod).

### F. Fitur Baru yang Direkomendasikan
- **Analitik & Laporan Keuangan Admin** (omzet, modal, laba kotor, laba per kategori/brand, ekspor CSV).
- **Bulk Pricing & Markup Rules** (markup nominal atau persentase per kategori/brand/global + arsip produk).
- **Resend Webhook Manual & API Log Viewer Penuh** bagi reseller di `/integrasi/log`.
- **Notifikasi Telegram Admin** untuk alert `critical`, saldo pemasok < ambang batas, transaksi tertahan > 15 mnt.
- **OpenAPI 3.0 spec** + endpoint ping/test webhook sandbox.

### G. Fitur UI/UX untuk Mendekati Standar Benchmark VIPayment
- Modal konfirmasi pembelian di `/beli` + tombol Cek Nickname game + tampilan kartu brand yang ringan untuk ratusan brand.
- Halaman/modal detail transaksi reseller + live polling status `pending` + tombol salin SN.
- Breadcrumb konsisten, pengelompokan sidebar admin, hapus duplikasi menu reseller (`Riwayat deposit`).
- Grafik tren transaksi & KPI finansial di dashboard admin.
- Pengumuman dinamis + preview biaya deposit sebelum checkout.
- Halaman error kustom Indonesia + filter tanggal lengkap + empty state ber-CTA + rapikan CSS legacy & komponen Breeze tak terpakai.

### Rincian Tugas yang Paling Tepat Diambil Developer 2 (Urutan Pengerjaan)

1. **T1 — Hardening Proxy, Penghapusan Akun, dan Quick Bug Fixes** *(P0)*
   - File: `bootstrap/app.php`, `app/Http/Controllers/ProfileController.php`, `app/Http/Requests/ProfileUpdateRequest.php`, `app/Http/Controllers/Auth/NewPasswordController.php`, `app/Models/Transaction.php`, `resources/views/components/member-status.blade.php`, `.env.example`.
   - Fungsi: Tambah `trustProxies` berbasis env, cegah hapus akun ber-histori (atau ubah ke nonaktif aman + cek saldo = 0), lowercase email reset, blok disposable email di profil, perbaiki label `member-status` (`active` → `Tersedia`), perbaiki `$hidden`/`$casts` `Transaction`, perbarui `.env.example`.
   - Relasi modul: Auth, Profile, API IP Whitelist, BotGuard, Admin Audit.
   - Risiko: Salah konfigurasi `TRUSTED_PROXIES` bisa membuka spoofing `X-Forwarded-For` — batasi default kosong (tidak percaya proxy mana pun sampai dikonfigurasi eksplisit).
   - Acceptance criteria: Test membuktikan akun bertransaksi tidak HTTP 500 saat delete, IP whitelist bekerja di balik proxy terpercaya & menolak header palsu dari IP tak terpercaya, `member-status` berbahasa Indonesia.

2. **T2 — Perbaikan Format ID Tujuan/Zona & `needs_zone` Katalog** *(P0)*
   - File: `app/Http/Requests/OrderRequest.php`, `app/Services/ImportAllCatalogOffers.php`, `app/Services/CatalogService.php`, `resources/views/member/buy.blade.php`, migrasi opsional kolom `input_pattern` / `zone_label` di `products`.
   - Fungsi: Dukungan ID alfanumerik aman (sesuai aturan per kategori/produk, tetap cegah karakter berbahaya), daftar/metadata aturan `needs_zone` untuk game populer (Genshin, HSR, Ragnarok, dll.), hilangkan N+1 di `ImportAllCatalogOffers::sku()`.
   - Relasi modul: Transaksi panel, API H2H `POST /transactions`, Katalog sync.
   - Risiko: Jangan melonggarkan sanitasi hingga memicu error Digiflazz atau masalah XSS/CSV injection.
   - Acceptance criteria: Unit/Feature test untuk ID numerik & alfanumerik, `needs_zone` benar pada game uji selain MLBB, `OrderRequest` menolak karakter ilegal.

3. **T3 — Penguatan UX Reseller: Polling `/riwayat`, Detail Transaksi, Revoke API Key & Resend Webhook** *(P1)*
   - File: `routes/web.php`, `app/Http/Controllers/MemberController.php`, `app/Http/Controllers/Api/CredentialController.php`, `app/Services/CredentialService.php`, `app/Services/WebhookService.php`, `resources/views/member/history.blade.php`, `resources/views/api/credentials.blade.php`.
   - Fungsi: Endpoint JSON ringan status pesanan milik sendiri (rate-limited) + polling JS Alpine saat ada order `pending`; modal/halaman detail transaksi reseller; tombol salin SN; aksi revoke API key (`is_active` / hapus dengan konfirmasi sandi); tombol kirim ulang webhook manual untuk status final (dengan guard agar tidak bentrok `claim_token`); konversi timestamp WIB & tampilkan `TEST-TIMEOUT` di `/integrasi`.
   - Relasi modul: `WebhookService`, `TransactionService`, `AuthenticateH2h`.
   - Risiko: Pastikan endpoint polling & resend selalu memeriksa ownership (`user_id`) dan **tidak pernah** mengubah `WebhookService` klaim lock yang sudah teruji PR #13.
   - Acceptance criteria: Feature test ownership (user A tidak bisa baca/resend order user B), test revoke key langsung menolak `X-API-Key` dengan HTTP 401 kode `13`, polling berhenti saat tidak ada `pending`.

4. **T4 — Analitik Finansial Admin, Filter Lengkap & Ekspor CSV Admin** *(P1)*
   - File: `app/Actions/AdminPanel.php`, `app/Http/Controllers/AdminController.php`, `app/Services/AdminReconciliationService.php`, `resources/views/admin/index.blade.php`, `resources/views/admin/transactions.blade.php`, `resources/views/admin/transaction.blade.php`, `resources/views/admin/members.blade.php`, `resources/views/admin/products.blade.php`.
   - Fungsi: KPI omzet (`SUM price`), modal (`SUM cost`), profit (`SUM price - cost`) hari ini & bulan ini; grafik tren harian (SVG ringan / Chart.js terbundel Vite agar patuh CSP tanpa inline script); filter tanggal & opsi `sandbox` di transaksi admin; info `event_id`/`outcome`/`delivered_at`/`next_retry_at` webhook di detail transaksi; filter kategori di produk; pencarian WA di member; ekspor CSV transaksi & rekonsiliasi admin.
   - Relasi modul: `AdminPanel`, `SecurityHeaders` (CSP!).
   - Risiko: Query agregasi transaksi besar perlu memanfaatkan indeks `(mode, created_at)` atau `(status, finalized_at)`.
   - Acceptance criteria: Angka omzet/modal/profit akurat dengan transaksi sandbox dikecualikan; grafik patuh CSP tanpa inline `<script>`; ekspor CSV anti formula injection.

5. **T5 — Perluasan Deposit TriPay & Manajemen Produk Massal** *(P1)*
   - File: `config/h2h.php`, `app/Services/Deposits/TripayDriver.php`, `app/Services/Deposits/DepositService.php`, `resources/views/member/deposit.blade.php`, `app/Services/AdminCatalog.php`, `resources/views/admin/products.blade.php`, `routes/admin.php`.
   - Fungsi: Tambah metode TriPay (e-wallet/VA/retail sesuai akun merchant), endpoint/tampilan estimasi fee, tombol admin cek status tagihan TriPay, bulk markup (nominal / persentase %) & bulk aktif/nonaktif produk dengan audit log & konfirmasi sandi.
   - Relasi modul: `DepositService`, `CatalogSyncService`, `AdminAudit`.
   - Risiko: Jangan melanggar aturan `fee_customer` dibebankan ke pelanggan dan margin minimum `price >= cost + min_margin`.
   - Acceptance criteria: Callback/fee/bulk markup teruji PHPUnit; tidak ada produk aktif yang dijual di bawah modal+margin.

6. **T6 — Optimasi Skalabilitas (`CatalogSyncService`, `FraudMonitor`, Log Retention, Indeks DB)** *(P1/P2)*
   - File: `app/Services/FraudMonitor.php`, `app/Services/CatalogSyncService.php`, `routes/console.php`, migrasi indeks `api_logs(user_id, created_at)` & `transactions(status, finalized_at)`, command pruning log.
   - Fungsi: Turunkan frekuensi scan ledger penuh `wallet` (mis. tiap 15/30 menit, terpisah dari scan keamanan 1 menit), optimasi batch update `CatalogSyncService::updateMappings()` (hindari Eloquent save jika tak berubah / chunk lebih efisien), pruning `api_logs`/`security_events`.
   - Acceptance criteria: Uji performa lokal dengan dataset besar menunjukkan pengurangan query dan durasi signifikan.

7. **T7 — Cek Nickname Game Produksi (`POST /api/v1/check-id`)** *(P1)*
   - File: `app/Services/CatalogService.php`, interface/driver Cek ID baru, `resources/views/member/buy.blade.php`.
   - Fungsi: Integrasi API cek nickname resmi dengan caching (sesuai PRD FR-23), rate limit, dan tombol Cek ID di `/beli`.
   - Dependency: Pemilihan vendor/API cek nickname yang disetujui tim.

8. **T8 — Manajemen Member Lanjutan, Pengumuman Dinamis & Notifikasi Admin** *(P2)*
   - File: `AdminController`, `AdminOperations`, `member/home.blade.php`, migrasi `announcements`, notifikasi Telegram/Mail.
   - Fungsi: Tambah/edit member (dengan audit & tanpa bypass password rahasia), metadata API key di detail member, CRUD pengumuman dinamis admin → reseller, alert Telegram untuk fraud `critical` & saldo Digiflazz rendah.

9. **T9 — Penyempurnaan UI/UX, Halaman Error Kustom & Dokumentasi API** *(P2)*
   - File: `resources/views/errors/*.blade.php`, `components/member-menu.blade.php`, `components/admin/layout.blade.php`, `resources/views/api/docs.blade.php`, `README.md`, `resources/views/admin/catalog.blade.php`.
   - Fungsi: Breadcrumb, pengelompokan sidebar admin, hapus duplikasi menu reseller, modal konfirmasi `/beli`, halaman error Indonesia, dokumentasi `/docs` lengkap (tabel error, JSON response, cURL/JS/Python, jadwal retry webhook, OpenAPI spec), perbaiki drift teks cron 10 vs 30 menit & rekonsiliasi 00:20 vs 00:30 WIB.

10. **T10 — Fitur Jangka Panjang (Tier Harga, 2FA, Pascabayar, Multi-Provider, SEO)** *(P2/P3)*
    - Dibangun setelah transaksi prabayar live berjalan stabil.

---

## 19. Development Roadmap

### Tabel Prioritas Pekerjaan (P0 – P3)

| Priority | Task | Modul | File Terkait | Dependency | Acceptance Criteria |
|---|---|---|---|---|---|
| **P0** | Konfigurasi `TrustProxies` berbasis env `TRUSTED_PROXIES` + lengkapi `.env.example` | Keamanan / Infra | `bootstrap/app.php`, `.env.example` | — | IP asli terbaca benar di balik proxy terdaftar; header spoofing dari IP tak dikenal ditolak; IP whitelist H2H lulus test |
| **P0** | Perbaiki `ProfileController::destroy()` (cegah error 500 FK & cek saldo = 0) | Akun / Integritas Data | `ProfileController.php`, `delete-user-form.blade.php` | — | Akun dengan transaksi/deposit/API key tidak memicu HTTP 500; akun bersaldo ≠ 0 ditolak dengan pesan jelas |
| **P0** | Perbaiki validasi `destination`/`zone` non-numerik & logika `needs_zone` `ImportAllCatalogOffers` | Order / Katalog | `OrderRequest.php`, `ImportAllCatalogOffers.php`, `buy.blade.php` | — | Format ID alfanumerik aman didukung untuk produk terkait; game multi-zone selain MLBB tidak aktif tanpa zona; tidak ada N+1 SKU |
| **P0** | Pastikan kebijakan `frozen` user (login/sesi aktif) & lowercase email reset password + disposable email di profil | Auth / Keamanan | `LoginRequest.php`, `NewPasswordController.php`, `ProfileUpdateRequest.php`, `AdminOperations.php` | — | Kebijakan akses akun beku konsisten & teruji; reset sandi case-insensitive lulus test; profil blokir email disposable |
| **P0** | Kunci `lockForUpdate()` saat baca `balance_after` di `WalletService::change()` + perbaiki `$hidden`/`$casts` `Transaction` | Wallet / Model | `WalletService.php`, `Transaction.php` | — | `balance_after` selalu membaca nilai terbaru meski caller membaca `balances` lebih dulu; `cost` bertipe integer; `buyer_hash` tersembunyi |
| **P1** | Revoke/nonaktifkan API key reseller + tombol copy + resend webhook manual + konversi WIB log `/integrasi` | API H2H / Reseller | `CredentialController.php`, `CredentialService.php`, `WebhookService.php`, `api/credentials.blade.php`, `routes/web.php` | — | Key yang di-revoke langsung HTTP 401 (`13`); resend webhook hormati `claim_token` & ownership; waktu tampil WIB |
| **P1** | Live polling status `pending` di `/riwayat` & halaman/modal detail transaksi reseller | Panel Reseller | `MemberController.php`, `routes/web.php`, `member/history.blade.php` | — | Status `pending` diperbarui otomatis tiap 10–15 dtk dan berhenti saat final; reseller lihat `trx_id`, `sn`, `message`, mutasi |
| **P1** | KPI finansial admin (omzet, modal, profit harian/bulanan), filter tanggal & mode `sandbox`, info webhook lengkap, ekspor CSV admin | Panel Admin / Laporan | `AdminPanel.php`, `AdminController.php`, `admin/index.blade.php`, `admin/transactions.blade.php`, `admin/transaction.blade.php` | Indeks DB `(status, finalized_at)` | Omzet/modal/profit akurat tanpa sandbox; filter tanggal & CSV anti-formula-injection berfungsi |
| **P1** | Perluasan kanal TriPay, estimasi biaya deposit sebelum submit & cek status tagihan TriPay | Deposit | `config/h2h.php`, `TripayDriver.php`, `DepositService.php`, `member/deposit.blade.php` | Persetujuan channel merchant TriPay | Fee tampil sebelum redirect; minimal 6+ channel sesuai akun merchant; admin bisa cek status tagihan `needs_review` |
| **P1** | Bulk markup (nominal/%) & bulk aktif/nonaktif produk + filter kategori admin + arsip SKU | Manajemen Produk | `AdminCatalog.php`, `AdminController.php`, `admin/products.blade.php`, `routes/admin.php` | — | Update massal patuh `min_margin`, tercatat di `audit_logs`, memerlukan konfirmasi sandi |
| **P1** | Cek nickname game produksi (`POST /api/v1/check-id`) + tombol Cek ID di `/beli` | API H2H / Reseller | `CatalogService.php`, `buy.blade.php`, driver Cek ID baru | Vendor API cek ID | Produksi mengembalikan nickname ter-cache (bukan 503); gagal vendor fallback aman tanpa bocor kredensial |
| **P1** | Optimasi `FraudMonitor` (pisahkan scan ledger penuh) & batching `CatalogSyncService::updateMappings()` | Skalabilitas | `FraudMonitor.php`, `CatalogSyncService.php`, `routes/console.php` | — | Scan keamanan 1 mnt tidak lagi menjalankan `SUM(amount)` penuh tiap menit; sync 12k SKU hemat memori/waktu |
| **P2** | Grafik transaksi & omzet/profit (admin & reseller) | UI/UX / Dashboard | `admin/index.blade.php`, `member/report.blade.php`, `package.json`, `resources/js/` | KPI finansial P1 | Grafik tren 7/30 hari merender rapi di desktop/mobile & patuh CSP tanpa inline script |
| **P2** | Perbaikan UI/UX panel (label `member-status`, breadcrumb, grup sidebar admin, hapus duplikasi menu, modal konfirmasi `/beli`, error pages Indonesia, fix drift teks cron) | UI/UX | `member-status.blade.php`, `member-menu.blade.php`, `components/admin/layout.blade.php`, `resources/views/errors/*`, `admin/catalog.blade.php`, `README.md` | — | Tidak ada label Inggris mentah `active`, navigasi bebas duplikasi, error 403/404/419/500/503 bermerek SakuStok |
| **P2** | Tambah/edit member, kolom/cari WA, metadata API key di detail member & kelola pengumuman dinamis | Panel Admin | `AdminPanel.php`, `AdminOperations.php`, `admin/members.blade.php`, `admin/member.blade.php`, `member/home.blade.php` | — | Admin bisa edit kontak/status/lihat prefix API member; pengumuman di beranda member berasal dari DB |
| **P2** | Dokumentasi `/docs` lengkap (tabel error, contoh JSON semua endpoint & webhook, cURL/JS/Python, jadwal retry, OpenAPI) | API / Developer | `resources/views/api/docs.blade.php` | — | Developer eksternal dapat integrasi end-to-end hanya dari `/docs` |
| **P2** | Notifikasi eksternal Telegram/Email (alert `critical`, saldo Digiflazz rendah, pending lama, login perangkat baru) | Operasional | `FraudMonitor.php`, `routes/console.php`, `config/services.php` | Bot token/SMTP produksi | Notifikasi terkirim tanpa memuat rahasia/PII berlebih dan tahan kegagalan jaringan |
| **P2** | Indeks `api_logs(user_id, created_at)` + command pruning retensi log + IPv6 SSRF guard & tangani exception `WebhookService` | Skalabilitas / Keamanan | migrasi baru, `WebhookService.php`, `routes/console.php` | — | Pruning menjaga ukuran tabel terkendali; domain webhook IPv6 & non-`ConnectionException` ditangani aman |
| **P2** | Manajemen provider dasar di admin (status koneksi, kesehatan, config non-rahasia) + edit WA di `/profile` + deposit manual opsional | Admin / Profil / Deposit | `routes/admin.php`, `ProfileController.php`, `DepositService.php` | — | Admin memantau kesehatan provider dari 1 halaman; member dapat update WA tervalidasi |
| **P3** | Multi-tier harga reseller (`Basic`/`Pro`/`H2H`), skor otomatis seller (`seller_scores`), produk pascabayar (`cmd: pasca`) | Ekspansi Bisnis | `product_prices`, migrasi baru, `DigiflazzDriver.php`, `TransactionProcessor.php` | Live prabayar stabil | Harga terhitung sesuai tier member; skor seller tercatat otomatis; PPOB tagihan teruji sandbox |
| **P3** | 2FA (TOTP) opsional, manajemen sesi aktif, & CSP tanpa `'unsafe-eval'` (`@alpinejs/csp`) | Keamanan Lanjutan | `User.php`, `profile/edit.blade.php`, `SecurityHeaders.php`, `package.json` | — | User bisa aktifkan TOTP & logout sesi perangkat lain; CSP bebas `'unsafe-eval'` |
| **P3** | SEO publik lengkap (`sitemap.xml`, OG tags, `schema.org`, `/produk/{kategori}`, `/api-h2h`, `/reseller`) & bersihkan komponen Breeze/CSS legacy | Publik / Tech Debt | `HomeController.php`, `welcome.blade.php`, `resources/css/app.css`, `package.json` | — | Sitemap valid, OG terpasang, `@tailwindcss/vite` & 6 view unused dibersihkan |

### Tahapan Milestone yang Direkomendasikan

```mermaid
flowchart LR
    M1["Milestone 1: Safety & Quick Wins (1–2 minggu)"] --> M2["Milestone 2: UX Reseller & API H2H (2 minggu)"]
    M2 --> M3["Milestone 3: Admin Finansial & Produk Massal (2–3 minggu)"]
    M3 --> M4["Milestone 4: Deposit, Cek ID & Skala (2–3 minggu)"]
    M4 --> M5["Milestone 5: Fitur Lanjutan & SEO (berkelanjutan)"]
```

- **Milestone 1 (Paling Aman untuk Mulai):** T1 (`TrustProxies`, fix hapus akun FK, `member-status`, `Transaction` cast/hidden, reset email lowercase, `.env.example`) + T2 (`OrderRequest` & `needs_zone`) + perbaiki drift teks `admin/catalog.blade.php` & `README.md`. Perubahan terisolasi, tidak menyentuh `DigiflazzSendLock` maupun `WebhookService`.
- **Milestone 2:** T3 (polling `/riwayat`, detail transaksi, revoke key, resend webhook, WIB logs) + T9 (error pages, breadcrumb, `/docs` lengkap, rapikan sidebar).
- **Milestone 3:** T4 (KPI omzet/profit, grafik, filter tanggal, CSV admin) + bulk markup produk & filter kategori + pengumuman dinamis.
- **Milestone 4:** T5 (kanal TriPay tambahan, preview biaya, cek status tagihan) + T6 (optimasi `FraudMonitor` & `CatalogSyncService`, pruning log) + T7 (Cek ID produksi).
- **Milestone 5:** T10 (tier member, 2FA, skor seller otomatis, pascabayar, multi-provider, SEO).

---

## 20. Technical Risks

| # | Risiko | Dampak | Mitigasi |
|---|---|---|---|
| 1 | **Deploy di belakang Cloudflare/reverse proxy tanpa `TrustProxies`** | IP whitelist produksi salah menolak/mengizinkan IP, redirect HTTPS loop, rate limiter per-IP menyatu ke 1 IP proxy. | Prioritaskan konfigurasi `TRUSTED_PROXIES` sebelum go-live. |
| 2 | **Mengubah `TransactionProcessor`, `DigiflazzSendLock`, atau `WebhookService` secara tidak hati-hati** | Risiko double order, double debit, kehilangan refund, atau pengiriman webhook ganda. | Wajib baca `docs/pemulihan-pengiriman.md` & `docs/webhook-reseller.md`, wajib lolos `SupplierRaceTest`, `WebhookRaceTest`, `DigiflazzSendLockTest`, `RaceIsolationTest`. |
| 3 | **Sinkronisasi 12k SKU & `FraudMonitor` scan tiap menit di shared hosting** | Timeout PHP, memori habis, lock DB panjang, dan CPU spike pada tabel `balance_mutations` yang membesar. | Pisahkan jadwal scan ledger penuh, optimasi batch upsert/update, tambah indeks, dan pantau durasi eksekusi. |
| 4 | **Impor massal `ImportAllCatalogOffers` langsung mengaktifkan produk** | Game ber-Zone ID selain MLBB bisa gagal massal; nama/SKU pemasok bocor ke member. | Perbaiki deteksi `needs_zone` & pertimbangkan opsi impor sebagai `inactive` default atau kurasi sebelum aktif. |
| 5 | **Shared MySQL tanpa prefix database pada `DigiflazzSendLock`** | Dua instance aplikasi pada satu server MySQL dapat saling memblokir lock pesanan. | Prefix nama `GET_LOCK` dengan identitas database. |
| 6 | **Tidak adanya notifikasi/monitoring worker aktif** | `Antrean kosong` tidak membuktikan `queue:work` berjalan; transaksi bisa tertahan `pending` tanpa disadari admin. | Pasang supervisor/systemd/watchdog + heartbeat worker + alert Telegram/email. |
| 7 | **Keterbatasan benchmark VIPayment di sesi audit ini** | Mungkin ada micro-interaction atau detail menu spesifik di `demo-admin` VIPayment yang belum terlihat. | Aktifkan *Chrome remote debugging* (`chrome://inspect/#remote-debugging`) atau lampirkan screenshot `demo-admin` sebelum memulai desain ulang UI besar. |
| 8 | **Kepatuhan hukum & rilis operasional** | `README.md` menegaskan versi saat ini masih versi pengembangan, belum siap transaksi nyata; `ketentuan`/`privasi` dan `MAIL_MAILER` produksi belum ditinjau. | Review legal S&K/Privasi, konfigurasi SMTP produksi, VAPT ringan, backup harian + uji restore sebelum membuka layanan live. |

---

*Laporan ini disusun murni berdasarkan pembacaan source code nyata dan output perintah Git read-only pada `D:\sakustok\sakustok` commit `bdcf139`.*
