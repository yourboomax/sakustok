# SakuStok — Laporan Final Patch Milestone 1 & Persiapan Milestone 2

> **Branch:** `feat/ariq/m1-safety-hardening` (bercabang dari `main` @ `bdcf139`)
> **Status Git:** Belum di-commit, belum di-push, belum di-merge, belum di-deploy (menunggu pemeriksaan akhir & CI Linux).
> **Status Milestone 2:** Persiapan rencana saja — **tidak ada** source code Milestone 2 yang dibuat atau diubah.
> **Tanggal:** 20 Desember 2026

---

## 1. Ringkasan Perubahan Patch (REV-01 s.d. REV-04 + Frozen Policy)

| Item | Status | Perubahan yang Diterapkan |
|---|---|---|
| **REV-01** | **Selesai** | Di `app/Support/ProductInputProfile.php`, `forOffer()` kini hanya memanggil `matchBrand()` ketika `$categoryType === 'game'`. Produk kategori `voucher`, `streaming`, dan kategori lain yang tidak masuk `auto_active_categories` otomatis berstatus `inactive` dan `locked = true` untuk kurasi manual. |
| **REV-02** | **Selesai** | Pencocokan substring `str_contains()` diganti menjadi *exact match* setelah normalisasi spasi & lowercase (`normalizeBrand()`) disertai daftar `aliases` eksplisit di `config/h2h.php` (mis. `mobile legends: bang bang`, `mlbb`, `honkai star rail`, `hsr`, `codm`, `aov`, `garena free fire`, dsb.). Spin-off seperti `Mobile Legends: Adventure` dan `Free Fire MAX` tidak lagi otomatis mewarisi aturan brand utama dan masuk kurasi manual. |
| **REV-03** | **Selesai** | Di `app/Http/Controllers/ProfileController.php`, `destroy()` kini menolak: (1) penghapusan akun mandiri oleh pengguna dengan `role === 'admin'` (meski tanpa histori), dan (2) penghapusan akun yang memiliki catatan di `seller_order_logs.actor_id`. Seluruh pengecekan tetap berada di dalam `DB::transaction()` dengan `User::lockForUpdate()` dan mencatat `account.deletion_blocked` ke `security_events`. |
| **REV-04** | **Selesai** | Di `app/Support/ProductInputProfile.php`, `forProduct()` kini memeriksa `$product->relationLoaded('category') ? $product->getRelation('category')?->type : null` sehingga tidak pernah memicu lazy-loading query relasi `category`. Jika kategori belum dimuat dan `input_profile` kosong, sistem mengembalikan fallback aman (`alphanumeric` / `server`, `0` query). Bila kolom `input_profile` eksplisit sudah terisi, nilai tersebut tetap dihormati tanpa query tambahan. |
| **Akun `frozen` (Opsi A — Read-Only Access)** | **Ditetapkan & Teruji** | Kebijakan login web tidak diubah. Regression test ditambahkan untuk membuktikan akun `frozen` tetap boleh login dan membuka `/dashboard`, `/riwayat`, `/mutasi`, `/deposit/riwayat`, `/laporan`, `/daftar-harga`, namun ditolak pada `POST /order`, `POST /deposit`, `POST /integrasi`, `POST /testimoni`, `/integrasi/produk.csv`, `/integrasi/sinkron-katalog`, dan API H2H (`/api/v1/balance` → HTTP 401 `code: 13`). |

---

## 2. File yang Dimodifikasi pada Patch Ini

- `config/h2h.php` — restrukturisasi `catalog_input_rules.brands` menjadi key canonical + array `aliases` eksplisit.
- `app/Support/ProductInputProfile.php` — patch **REV-01**, **REV-02**, dan **REV-04**.
- `app/Http/Controllers/ProfileController.php` — patch **REV-03** (cek `role === 'admin'` & `seller_order_logs.actor_id`).
- `tests/Feature/MilestoneTwoCatalogAndOrderTest.php` — regression test `test_rev01_*`, `test_rev02_*`, `test_rev04_*`.
- `tests/Feature/ProfileTest.php` — regression test `test_account_with_seller_order_log_cannot_be_deleted` dan `test_admin_account_cannot_be_self_deleted_even_without_history`.
- `tests/Feature/MilestoneOneSecurityTest.php` — regression test `test_frozen_account_keeps_read_only_web_access_and_cannot_mutate_finances_or_use_h2h_api`.

### Verifikasi File Kritis & Sensitif (Phase 4)
Output `git diff` pada seluruh file berikut **kosong (0 baris berubah, `PROTECTED_EXIT=0`)**:
- `app/Services/TransactionProcessor.php`
- `app/Services/Suppliers/DigiflazzSendLock.php`
- `app/Services/WebhookService.php`
- `app/Services/TransactionService.php`
- `app/Services/WalletService.php`
- `app/Services/Deposits/*`
- `app/Services/Suppliers/DigiflazzDriver.php`
- `app/Http/Middleware/AuthenticateH2h.php`
- `app/Services/CatalogService.php`
- `resources/client/sakustok-sync.php`
- `app/Console/Commands/ConfigureDigiflazzCommand.php`
- `tests/Feature/CatalogSyncTest.php`
- `composer.json`, `composer.lock`, `package.json`, `package-lock.json`
- `routes/console.php`, `routes/api.php`

Tidak ada `.env`, credential, API key, token, `vendor/`, `node_modules/`, atau `public/build/` yang masuk ke daftar perubahan Git.

---

## 3. Perbandingan Test Sebelum vs Sesudah Patch

| Metrik | Sebelum Final Patch (M1 Awal) | Sesudah Final Patch | Selisih |
|---|---|---|---|
| **14 kelas relevan M1** | 105 / 107 pass (1.137 assertions) | **111 / 113 pass (1.225 assertions)** | +6 test, +88 assertions |
| **Full PHPUnit Suite** | 268 / 270 pass (2.539 assertions) | **274 / 276 pass (2.627 assertions)** | +6 test, +88 assertions |
| **Failure Windows NTFS** | 2 (`CatalogSyncTest.php:201,230`) | 2 (`CatalogSyncTest.php:201,230`) | Tidak berubah (assertion `0600` tetap ketat) |

---

## 4. Hasil Seluruh Pengujian & Verifikasi (Phase 3)

| Pemeriksaan | Hasil Aktual |
|---|---|
| Test khusus **REV-01, REV-02, REV-04, REV-03, Frozen Policy** | **PASS** — `OK (6 tests, 88 assertions, 1.38s)` |
| **14 kelas test relevan M1** | **111 / 113 PASS** (1.225 assertions, 18.06s) — 2 failure NTFS pra-ada |
| **Full PHPUnit Suite** (276 test case, SQLite `:memory:`) | **274 / 276 PASS** (2.627 assertions, 73.37s) — 2 failure NTFS pra-ada |
| **PHP syntax lint (`php -l`)** pada 6 file patch | **PASS** — 6/6 `No syntax errors detected` |
| **Laravel Pint (`vendor/bin/pint --test`)** pada 6 file patch | **PASS** — `{"tool":"pint","result":"passed"}` |
| **Vite build (`npm run build`)** | **PASS** — `built in 4.37s` |
| **Migrasi `up` / `rollback --step=1` / `up`** (SQLite temp terisolasi, dihapus setelah uji) | **PASS** — 3 kolom `input_profile`, `zone_profile`, `zone_label` berhasil dibuat, di-rollback ke `Pending`, lalu diterapkan ulang bersih (`TEMP_DB_EXISTS=False`) |
| **Verifikasi `config:cache` & urutan middleware** | **PASS** — `CACHED_RAW="10.20.0.1,10.20.1.0\/24,*"`, `PARSED=["10.20.0.1","10.20.1.0\/24"]`, `ENV_DIRECT=false`; middleware #1 `TrustConfiguredProxies` → #2 `ForceHttps`; `VALORANT_VOUCHER` & `ML_ADVENTURE` terverifikasi `curated: false`; cache dibersihkan (`CONFIG_CACHE_EXISTS=False`) |

### Transparansi 2 Failure Windows NTFS
- `Tests\Feature\CatalogSyncTest::test_configure_command_saves_credentials_privately_then_syncs_and_imports` (`CatalogSyncTest.php:201`)
- `Tests\Feature\CatalogSyncTest::test_catalog_key_is_saved_separately_without_touching_the_transaction_key` (`CatalogSyncTest.php:230`)

Keduanya tetap memverifikasi `fileperms() === '600'`. Di Windows NTFS nilai dikembalikan `'666'` karena tidak menggunakan bit izin POSIX. Assertion tidak dilemahkan; **GitHub Actions Linux (`ubuntu-latest`, PHP `8.2` & `8.4`) tetap menjadi merge gate resmi** untuk kedua assertion tersebut.

---

## 5. Temuan Tersisa (Non-Blocker untuk Merge M1)

1. **Throttle bersama pada beberapa rute POST `routes/web.php`:** Saat menguji akun `frozen`, `POST /deposit` (`throttle:5,1`), `POST /integrasi` (`throttle:5,1`), dan `POST /testimoni` (`throttle:3,1`) berbagi key default per `user_id` (tidak memakai nama prefix limiter seperti `throttle:30,1,history-csv` atau `catalog-sync`). Akibatnya, 3 aksi POST berbeda berturut-turut dapat memicu HTTP 429 pada rute keempat (`POST /testimoni`). Layak dirapikan dengan key limiter eksplisit per fitur pada milestone berikutnya.
2. **Keamanan `HEADER_X_FORWARDED_HOST`:** Pastikan origin produksi tidak dapat diakses publik secara langsung di luar reverse proxy/CDN yang tercantum di `TRUSTED_PROXIES`, dan pertimbangkan `TrustHosts` pada tahap hardening berikutnya.
3. **Catatan `verify_m1.php` dengan `new Product([...])`:** Konstruktor `new Product(['sku' => ...])` (model `$guarded = ['id']`) tanpa bootstrap DB memicu lookup skema di Laravel `isGuarded()`. Di kode aplikasi dan test database, `OrderRequest`, `MemberPanel`, dan `test_rev04_*` memakai `Product::query()` sehingga terbukti **0 lazy-load query** dari `ProductInputProfile::forProduct()`.
4. **Penggabungan `customer_no` ke Digiflazz (`destination . zone`)** tetap perlu diverifikasi per SKU pada sandbox resmi Digiflazz sebelum transaksi live dibuka.

---

## 6. Rekomendasi Merge

**SIAP DI-COMMIT, DI-PUSH, DAN DIBUKA PULL REQUEST KE `main`.**

Alur yang disarankan (dieksekusi manual oleh Anda setelah pemeriksaan akhir):
1. Review `git status` dan pastikan hanya file Milestone 1 + dokumentasi yang ingin di-stage (tanpa `.env`, `vendor/`, `node_modules/`, `public/build/`).
2. Commit pada branch `feat/ariq/m1-safety-hardening`, push ke `origin`, dan buka PR ke `main`.
3. Tunggu **CI GitHub Actions (`ubuntu-latest`, PHP `8.2` & `8.4`) berstatus green** (termasuk 2 assertion `0600` di `CatalogSyncTest`).
4. Merge ke `main` dengan squash merge sesuai `CONTRIBUTING.md`.
5. Jalankan `php artisan migrate --force`, konfigurasi `TRUSTED_PROXIES` + `SESSION_SECURE_COOKIE=true`, `php artisan config:cache`, dan `npm run build` di staging/produksi.

---

## 7. Phase 5 — Persiapan Milestone 2 (Perencanaan Saja, Belum Diimplementasikan)

> **Catatan:** Jangan mulai menulis kode M2 sebelum M1 berhasil di-merge ke `main` dan CI Linux hijau. Buat branch baru `feat/ariq/m2-reseller-ux-api` dari `main` terbaru setelah merge.

### Daftar Pekerjaan Milestone 2 (UX Reseller, API H2H & Kelengkapan Dokumentasi)

| # | Task M2 | File Target Perkiraan | Dependency | Acceptance Criteria |
|---|---|---|---|---|
| **M2-1** | **Revoke API key, copy button, `TEST-TIMEOUT` & konversi WIB di `/integrasi`** | `routes/web.php`, `CredentialController.php`, `CredentialService.php`, `AuthenticateH2h.php`, `api/credentials.blade.php`, migrasi `is_active`/`revoked_at` (opsional) | M1 merged | Reseller dapat mencabut/menonaktifkan API key (dengan konfirmasi sandi) dan key langsung ditolak HTTP 401 (`code: 13`); `security_events` mencatat pencabutan; timestamp log & webhook tampil WIB; `TEST-TIMEOUT` tampil di kartu sandbox; tombol salin aman & patuh CSP. |
| **M2-2** | **Kirim ulang (resend) webhook manual dari `/integrasi`** | `routes/web.php`, `CredentialController.php`, `WebhookService.php` (tambahan method terpisah tanpa mengubah logika klaim), `api/credentials.blade.php` | M2-1 | Hanya transaksi final milik user sendiri yang dapat dijadwalkan resend; tidak pernah bentrok dengan baris yang masih memiliki `claim_token` aktif; memakai `event_id` yang sama; rate-limited; lulus `WebhookRaceTest` tanpa regresi. |
| **M2-3** | **Live polling status `pending` & detail transaksi reseller di `/riwayat`** | `routes/web.php`, `MemberController.php`, `resources/views/member/history.blade.php`, `resources/views/member/home.blade.php` | M1 merged | Endpoint JSON ringan khusus status order milik sendiri (ownership ketat, rate-limited); polling Alpine tiap 10–15 detik saat ada `pending` dan berhenti otomatis saat semua final (sesuai janji flash message `MemberController::order()`); modal/halaman detail menampilkan `trx_id`, `ref_id`, `status`, `message` normalisasi, `sn` + tombol salin. |
| **M2-4** | **Prefix throttle eksplisit pada `routes/web.php`** | `routes/web.php` | M1 merged | `POST /deposit`, `POST /integrasi`, `POST /testimoni`, `POST /order` memakai nama limiter terpisah agar tidak saling menghabiskan kuota `user_id`. |
| **M2-5** | **Modal konfirmasi pembelian di `/beli` & perbaikan navigasi reseller/admin** | `resources/views/member/buy.blade.php`, `components/member-menu.blade.php`, `components/member-page.blade.php`, `components/admin/layout.blade.php`, `layouts/navigation.blade.php` | M1 merged | Modal konfirmasi tampilkan produk, tujuan, zona, harga, dan sisa saldo sebelum POST; hapus duplikasi `Riwayat deposit` di `member-menu.blade.php`; sembunyikan/sesuaikan CTA `Isi saldo` saat `$depositsEnabled === false`; tambah breadcrumb & pengelompokan sidebar admin. |
| **M2-6** | **Halaman error kustom bahasa Indonesia** | `resources/views/errors/{403,404,419,429,500,503}.blade.php` | M1 merged | Seluruh error HTTP utama tampil dalam bahasa Indonesia dengan branding SakuStok, tanpa stack trace, dan tombol kembali ke beranda/panel. |
| **M2-7** | **Perombakan Dokumentasi API (`/docs`)** | `resources/views/api/docs.blade.php`, (opsional) `public/openapi.yaml` atau route unduhan spec | M2-1, M2-2 | Memuat tabel kode error + HTTP status lengkap, contoh JSON request & response untuk seluruh 5 endpoint + payload webhook, contoh PHP/cURL/Node.js/Python, jadwal retry webhook (`1, 5, 15, 60, 360, 360, 360` menit), dan catatan `ref_id` unik lintas mode. |
| **M2-8** | **Test & Verifikasi M2** | `tests/Feature/ResellerApiUxTest.php`, `tests/Feature/MemberFlowTest.php`, `tests/Feature/WebhookRaceTest.php` | M2-1 s.d. M2-7 | Seluruh skenario ownership, revoke key, resend webhook aman dari `claim_token`, polling berhenti saat final, modal/error pages, dan CI Linux PHP `8.2` & `8.4` hijau tanpa regresi. |
