# SakuStok — Laporan Implementasi Milestone 1 (Safety, Security & Core Bug Fixes)

> **Branch:** `feat/ariq/m1-safety-hardening` (bercabang dari `main` @ `bdcf139`)
> **Status Git:** Belum di-commit dan belum di-push (menunggu review Developer 2).
> **File Audit Sebelumnya:** `docs/SAKUSTOK_GAP_ANALYSIS.md` tetap utuh dan tidak diubah.
> **Tanggal:** 20 Desember 2026

---

## 1. Ringkasan Implementasi

Milestone 1 telah diimplementasikan dalam dua tahap berurutan:

- **T1 — Security Hardening & Bug Fixes** (diselesaikan dan lulus 36/36 tes T1 sebelum T2 dimulai):
  - Konfigurasi `TrustProxies` aman berbasis env `TRUSTED_PROXIES` (default kosong, menolak wildcard `*`/`**`, serta memastikan `TrustConfiguredProxies` berjalan **sebelum** `ForceHttps` agar TLS termination di balik reverse proxy tidak memicu loop redirect 301).
  - Perlindungan penghapusan akun mandiri (`ProfileController::destroy()`) agar tidak pernah memicu HTTP 500 FK constraint, memeriksa saldo ≠ 0 dan seluruh histori finansial/audit/kredensial API, serta mencatat event audit (`account.deletion_blocked` dan `account.deleted`).
  - Ekstraksi rule `NotDisposableEmail` yang dipakai ulang oleh `RegisterRequest` dan `ProfileUpdateRequest`, normalisasi email `strtolower(trim(...))` di `ProfileUpdateRequest` dan `NewPasswordController`, serta `email:rfc,dns` di produksi untuk perubahan email profil.
  - Perbaikan `Transaction::$hidden` (menghapus nama kolom usang `request_hash`, menyembunyikan `buyer_hash` dan `supplier_product_id`) dan penambahan cast `cost => 'integer'`.
  - Perbaikan label status produk di komponen `member-status.blade.php` (`active` → `Tersedia`, `inactive` → `Tidak Aktif`, `disturbed` → `Gangguan`).
  - Dokumentasi variabel env `SESSION_SECURE_COOKIE`, `TRUSTED_PROXIES`, `BOT_GUARD_ENABLED`, `TURNSTILE_SITE_KEY`, dan `TURNSTILE_SECRET_KEY` di `.env.example`.
  - Audit kebijakan akun `frozen` (tidak diubah sepihak; lihat Bagian 6).

- **T2 — Validasi Game ID & Impor Katalog Massal**:
  - Migrasi ringan `2026_12_20_000001_add_input_metadata_to_products.php` menambahkan 3 kolom nullable (`input_profile`, `zone_profile`, `zone_label`) pada tabel `products`.
  - Helper terpusat `App\Support\ProductInputProfile` + mapping terkelola di `config/h2h.php` (`catalog_input_rules`) untuk profil tujuan (`numeric`, `alphanumeric`, `riot_id`) dan zona/server (`numeric`, `server`).
  - `OrderRequest` dan halaman `/beli` mendukung ID numerik, alfanumerik dengan `_`/`-`/`.`, Riot ID (`Nama#TAG`), dan server ID seperti `os_asia`, sambil tetap memblokir HTML/karakter berbahaya, menjaga `max_price`, serta mempertahankan aturan `needs_zone`.
  - `ImportAllCatalogOffers` tidak lagi bergantung pada regex `Mobile Legends` saja, memasukkan brand game/kategori tanpa aturan input jelas ke kurasi (`status = 'inactive'`, `locked = true`), dan menghilangkan N+1 query pada pengecekan SKU unik serta resolusi kategori.
  - Admin dapat mengatur atau mereset `input_profile`, `zone_profile`, dan `zone_label` per produk di `/admin/produk/{id}`.

- **Pembersihan Dokumentasi Jadwal**:
  - Menyelaraskan teks di `README.md` dan `resources/views/admin/catalog.blade.php` agar sesuai jadwal aktual `routes/console.php` (sinkronisasi katalog setiap **30 menit**, rekonsiliasi pukul **00:30 WIB**).

### File Kritis yang Dilindungi (ZERO Perubahan)
- `app/Services/TransactionProcessor.php` — tidak diubah.
- `app/Services/Suppliers/DigiflazzSendLock.php` — tidak diubah.
- `app/Services/WebhookService.php` — tidak diubah.
- `app/Services/TransactionService.php` — tidak diubah.

Mekanisme saldo atomik, idempotency, state machine transaksi, failover supplier, callback serialization, `claim_token` webhook, dan refund otomatis **tidak tersentuh**.

---

## 2. Daftar File yang Diubah dan Ditambahkan

### File Diubah (23 file)
- `.env.example`
- `README.md`
- `app/Actions/MemberPanel.php`
- `app/Http/Controllers/Auth/NewPasswordController.php`
- `app/Http/Controllers/ProfileController.php`
- `app/Http/Controllers/SupplierCatalogController.php`
- `app/Http/Requests/Admin/CatalogRequest.php`
- `app/Http/Requests/Auth/RegisterRequest.php`
- `app/Http/Requests/OrderRequest.php`
- `app/Http/Requests/ProfileUpdateRequest.php`
- `app/Models/Transaction.php`
- `app/Services/AdminCatalog.php`
- `app/Services/ImportAllCatalogOffers.php`
- `bootstrap/app.php`
- `config/h2h.php`
- `config/security.php`
- `resources/views/admin/catalog.blade.php`
- `resources/views/admin/product.blade.php`
- `resources/views/components/member-status.blade.php`
- `resources/views/member/buy.blade.php`
- `resources/views/profile/partials/delete-user-form.blade.php`
- `tests/Feature/Auth/PasswordResetTest.php`
- `tests/Feature/ProfileTest.php`

### File Baru (7 file M1 + 1 laporan audit sebelumnya)
- `app/Http/Middleware/TrustConfiguredProxies.php`
- `app/Rules/NotDisposableEmail.php`
- `app/Support/ProductInputProfile.php`
- `database/migrations/2026_12_20_000001_add_input_metadata_to_products.php`
- `tests/Unit/TrustedProxiesTest.php`
- `tests/Feature/MilestoneOneSecurityTest.php`
- `tests/Feature/MilestoneTwoCatalogAndOrderTest.php`
- `docs/SAKUSTOK_GAP_ANALYSIS.md` *(file audit dari sesi sebelumnya, tidak diubah)*

---

## 3. Penjelasan Setiap Perubahan

| Area | Perubahan | Catatan Desain / Keamanan |
|---|---|---|
| **TrustProxies** | `app/Support/TrustedProxies.php`, `app/Http/Middleware/TrustConfiguredProxies.php`, `config/security.php`, `bootstrap/app.php` | Tidak memanggil `env()` di `bootstrap/app.php` (aman untuk `config:cache`). Parser menolak `*`, `**`, CIDR tak valid, dan default kosong (`[]`). `setTrustedProxyIpAddresses()` di-override agar tidak jatuh ke wildcard default Forge/Vapor/Cloud atau `config('trustedproxy.proxies')`. `TrustConfiguredProxies` dijalankan **sebelum** `ForceHttps`. |
| **Penghapusan Akun** | `app/Http/Controllers/ProfileController.php`, `resources/views/profile/partials/delete-user-form.blade.php` | Berjalan di dalam `DB::transaction()` dengan `User::lockForUpdate()`. Menolak penghapusan jika saldo ≠ 0 atau terdapat data pada `transactions`, `deposits`, `balance_mutations`, `api_credentials`, `testimonials`, `audit_logs.actor_id`, `catalog_syncs.actor_id`, atau `fraud_alerts.reviewer_id`. Mencatat `account.deletion_blocked` ke `security_events` dan `account.deleted` ke `security_events` + `audit_logs` (`actor_id = null`). Tidak memakai cascade delete histori finansial. |
| **Email & Reset Password** | `app/Rules/NotDisposableEmail.php`, `RegisterRequest.php`, `ProfileUpdateRequest.php`, `NewPasswordController.php` | Menghilangkan duplikasi logika blok domain disposable. `ProfileUpdateRequest` dan `NewPasswordController` menormalisasi email ke lowercase dan trim spasi sebelum validasi/reset. `Rule::unique(User::class)->ignore(...)` tetap aktif. |
| **Transaction Model** | `app/Models/Transaction.php` | Menghapus `'request_hash'` (tidak ada di skema), memastikan `'buyer_hash'`, `'send_token'`, `'cost'`, `'max_cost'`, `'needs_review'`, dan `'supplier_product_id'` ada di `$hidden`, serta menambahkan `'cost' => 'integer'` di `$casts`. |
| **Status Produk UI** | `resources/views/components/member-status.blade.php` | Menambahkan `'active' => 'Tersedia'` (`bg-teal-50 text-teal-900`), `'inactive' => 'Tidak Aktif'` (`bg-slate-100 text-slate-700`), dan `'disturbed' => 'Gangguan'` (`bg-rose-50 text-rose-900`). |
| **Env Docs** | `.env.example` | Menambahkan `SESSION_SECURE_COOKIE`, `TRUSTED_PROXIES` (beserta panduan konfigurasi proxy/Cloudflare), `BOT_GUARD_ENABLED`, `TURNSTILE_SITE_KEY`, dan `TURNSTILE_SECRET_KEY` tanpa nilai rahasia. |
| **Validasi Order & UI Beli** | `app/Support/ProductInputProfile.php`, `config/h2h.php`, `OrderRequest.php`, `MemberPanel.php`, `resources/views/member/buy.blade.php`, `CatalogRequest.php`, `AdminCatalog.php`, `resources/views/admin/product.blade.php` | Menggunakan allowlist profil input (bebas risiko ReDoS, bukan regex bebas). Mendukung ID numerik, alfanumerik (`_`, `.`, `-`), Riot ID (`Nama#TAG`), dan server ID (`os_asia`). Menolak HTML, spasi, kutip, `;`, `=`, `/`, `@` di awal. `MemberPanel::buy()` menyertakan metadata form dinamis per produk tanpa mengubah kontrak JSON/ETag `GET /api/v1/products`. `AdminCatalog::product()` memakai `array_key_exists` agar admin bisa mereset kolom metadata kembali ke otomatis (`null`). |
| **Impor Katalog** | `app/Services/ImportAllCatalogOffers.php`, `app/Http/Controllers/SupplierCatalogController.php` | Memetakan 16 brand game populer (termasuk Genshin Impact, Honkai Star Rail, Zenless Zone Zero, Ragnarok M/Origin, Tower of Fantasy, LifeAfter, Valorant, Free Fire, PUBG Mobile, CODM, AoV, Higgs Domino, Point Blank, Mobile Legends). Kategori `pulsa`/`data`/`ppob` tetap otomatis aktif numerik. Brand game lain tanpa aturan input masuk kurasi (`status = 'inactive'`, `locked = true`). Preload `$usedSkus` & `$categoryCache` menghilangkan N+1 query lookup. |
| **Sinkronisasi Teks Jadwal** | `README.md`, `resources/views/admin/catalog.blade.php` | Memperbarui teks menjadi *setiap 30 menit* dan *00:30 WIB* tanpa mengubah `routes/console.php`. |

### Panduan Konfigurasi `TRUSTED_PROXIES` di Hosting
- **Trafik langsung (tanpa reverse proxy/CDN):** Biarkan `TRUSTED_PROXIES=` kosong.
- **Nginx / Load Balancer lokal di satu server:** Isi `TRUSTED_PROXIES=127.0.0.1` atau IP privat ingress (`10.0.0.0/8` sesuai subnet).
- **Cloudflare / CDN:** Isi hanya daftar IP/CIDR proxy resmi yang dipisahkan koma (jangan pernah memakai `*`), dan pastikan server web membatasi akses origin agar trafik hanya datang dari proxy tepercaya tersebut.

---

## 4. Test yang Dijalankan & Hasil Aktual

> Lingkungan eksekusi lokal: PHP `8.4.12`, Composer `2.8.9`, Node `v24.21.0`, SQLite `:memory:` (`phpunit.xml`), `APP_KEY` sementara di memori proses (tidak ada `.env` yang dibuat, tidak ada DB produksi/eksternal yang disentuh). Dependensi terpasang ke folder ter-gitignore `vendor/` dan `node_modules/` langsung dari `composer.lock` dan `package-lock.json` tanpa mengubah lockfile.

| Pemeriksaan | Perintah / Cakupan | Hasil |
|---|---|---|
| **PHP Syntax Check (`php -l`)** | 24 file PHP yang diubah/ditambahkan | **PASS** — 24/24 `No syntax errors detected` |
| **Laravel Pint** | `php vendor/bin/pint --test` pada 24 file PHP | **PASS** — `{"tool":"pint","result":"passed"}` |
| **Vite Build** | `npm run build` | **PASS** — built in 3.48s (`public/build/manifest.json`) |
| **T1 Tests (setelah build Vite)** | `TrustedProxiesTest`, `MilestoneOneSecurityTest`, `ProfileTest`, `PasswordResetTest`, `RegistrationTest`, `SecurityHardeningTest`, `PublicLaunchTest` | **PASS** — `OK (36 tests, 240 assertions)` |
| **T2 Tests** | `MilestoneTwoCatalogAndOrderTest` (ID numerik, alfanumerik, underscore, Riot ID, server ID `os_asia`, tolak karakter ilegal, tanpa zone, multi-server, unknown game → kurasi, duplikasi SKU, 0 query N+1 SKU & kategori, edit/reset metadata admin) | **PASS** — `OK (4 tests, 69 assertions)` |
| **Full PHPUnit Suite** | `php vendor/bin/phpunit` (seluruh 270 test case termasuk `SupplierRaceTest`, `WebhookRaceTest`, `DigiflazzSendLockTest`, `RaceIsolationTest`, `H2hTest`, `MemberFlowTest`, `AdminPanelTest`, `MonitoringTest`, `ScheduleTest`) | **268 / 270 PASS** (2.539 assertions, 69 detik) — **2 failure pra-ada khusus Windows NTFS** (lihat di bawah) |

### Penjelasan 2 Failure Pra-Ada di Windows
1. `Tests\Feature\CatalogSyncTest::test_configure_command_saves_credentials_privately_then_syncs_and_imports` (`CatalogSyncTest.php:201`)
2. `Tests\Feature\CatalogSyncTest::test_catalog_key_is_saved_separately_without_touching_the_transaction_key` (`CatalogSyncTest.php:230`)

Keduanya mengharapkan `fileperms()` mengembalikan `'600'`, sedangkan di **Windows NTFS** PHP mengembalikan `'666'` karena tidak menggunakan bit izin POSIX (`chmod 0600`). Keduanya **bukan regresi dari Milestone 1** dan tidak diubah pada branch ini; di CI Linux (`ubuntu-latest`) izin `0600` berlaku penuh.

---

## 5. Git Diff Summary

Output `git diff --stat` (hanya file tracked yang dimodifikasi; di luar 7 file baru M1 dan `docs/SAKUSTOK_GAP_ANALYSIS.md`):

```text
 .env.example                                       |  13 ++
 README.md                                          |   4 +-
 app/Actions/MemberPanel.php                        |  25 +++-
 .../Controllers/Auth/NewPasswordController.php     |   4 +
 app/Http/Controllers/ProfileController.php         |  57 ++++++++-
 app/Http/Controllers/SupplierCatalogController.php |   3 +-
 app/Http/Requests/Admin/CatalogRequest.php         |   7 +-
 app/Http/Requests/Auth/RegisterRequest.php         |  16 +--
 app/Http/Requests/OrderRequest.php                 |  21 +++-
 app/Http/Requests/ProfileUpdateRequest.php         |  11 +-
 app/Models/Transaction.php                         |   4 +-
 app/Services/AdminCatalog.php                      |   6 +-
 app/Services/ImportAllCatalogOffers.php            |  44 +++++--
 bootstrap/app.php                                  |  12 +-
 config/h2h.php                                     |  23 ++++
 config/security.php                                |   3 +
 resources/views/admin/catalog.blade.php            |   2 +-
 resources/views/admin/product.blade.php            |   3 +
 resources/views/components/member-status.blade.php |   8 +-
 resources/views/member/buy.blade.php               |   7 +-
 .../profile/partials/delete-user-form.blade.php    |   4 +-
 tests/Feature/Auth/PasswordResetTest.php           |  20 ++++
 tests/Feature/ProfileTest.php                      | 132 +++++++++++++++++++++
 23 files changed, 384 insertions(+), 45 deletions(-)
```

---

## 6. Kebijakan Akun `frozen` (Hasil Audit — Tidak Diubah Sepihak)

- **Di `docs/PRD.md` (FR-04):** *"Admin bisa membekukan akun. Akun beku tidak bisa transaksi maupun memanggil API."*
- **Di `README.md`:** Tidak menetapkan larangan login web bagi akun `frozen`.
- **Perilaku aktual:** Akun `frozen` **diblokir** dari transaksi (`TransactionService`), deposit (`DepositService`), API H2H (`AuthenticateH2h`), unduh skrip/CSV (`ClientCatalogController`), testimoni (`CompanyService`), dan panel admin (`User::isAdmin()`), tetapi **masih bisa login** ke panel web untuk melihat riwayat/saldo.
- **Rekomendasi untuk keputusan bisnis:**
  - *Opsi A (pertahankan):* Biarkan login baca-saja agar reseller yang sedang diinvestigasi tetap bisa mengecek bukti transaksi/mutasi sendiri.
  - *Opsi B (ketat):* Blokir login di `LoginRequest::authenticate()` dan hapus sesi aktif di `sessions` ketika admin menekan *Bekukan member*.
  - Tidak ada perubahan kode dilakukan sebelum keputusan bisnis ditetapkan.

---

## 7. Risiko yang Masih Tersisa

1. **Migrasi baru belum dijalankan di DB operasional/lokal** (`2026_12_20_000001_add_input_metadata_to_products.php`) — wajib dijalankan (`php artisan migrate`) saat rilis branch ini ke staging/produksi.
2. **Validasi `OrderRequest` pada `POST /api/v1/transactions`** kini menyesuaikan `input_profile` per produk; pastikan semua SKU game di produksi yang memakai ID alfanumerik/server sudah dikurasi `input_profile`/`zone_profile`/`zone_label`-nya sebelum mengaktifkan transaksi live.
3. **`TRUSTED_PROXIES` tetap kosong secara default** — operator wajib mengisinya bila deployment berada di belakang Cloudflare/reverse proxy; selain itu pertimbangkan juga pembatasan host (`TrustHosts`) bila memakai `X-Forwarded-Host`.
4. **Pengiriman `customer_no` ke Digiflazz untuk game multi-server** tetap mengikuti format `destination . zone` yang sudah ada di `TransactionProcessor::selectLocked()`. Pastikan format penggabungan tersebut sesuai spesifikasi SKU Digiflazz untuk setiap game non-MLBB saat uji sandbox resmi Digiflazz.
5. **Pengujian lokal `CatalogSyncTest` di Windows NTFS** masih memiliki 2 kegagalan `fileperms()` `'666'` vs `'600'` yang sudah ada sebelum M1; pastikan CI Linux (`ubuntu-latest`) tetap hijau setelah PR dibuka.
6. **File untracked `public/build/` dan `node_modules/` serta `vendor/`** diabaikan oleh `.gitignore` sehingga tidak ikut di-commit.

---

## 8. Acceptance Criteria

| # | Kriteria | Status |
|---|---|---|
| 1 | Konfigurasi proxy aman dan memiliki test | **Terpenuhi** (`TrustedProxiesTest`, `MilestoneOneSecurityTest`) |
| 2 | Penghapusan akun tidak merusak data finansial | **Terpenuhi** (`ProfileTest` — 6 skenario termasuk saldo ≠ 0, transaksi, deposit, API credential, mutasi) |
| 3 | Validasi email dan reset password konsisten | **Terpenuhi** (`NotDisposableEmail` reusable, lowercase di profil & reset, `PasswordResetTest`) |
| 4 | `Transaction` model benar | **Terpenuhi** (`buyer_hash` & `supplier_product_id` tersembunyi, `request_hash` dihapus, `cost` integer) |
| 5 | Status produk tampil dalam bahasa Indonesia | **Terpenuhi** (`active` → `Tersedia`, `inactive` → `Tidak Aktif`, `disturbed` → `Gangguan`) |
| 6 | ID game alfanumerik dapat digunakan dengan aman | **Terpenuhi** (`OrderRequest`, `ProductInputProfile`, `MilestoneTwoCatalogAndOrderTest`) |
| 7 | Kebutuhan zone tidak hanya mengenali Mobile Legends | **Terpenuhi** (16 brand mapping + kurasi otomatis game tak dikenal) |
| 8 | Import katalog tidak menggunakan N+1 SKU check | **Terpenuhi** (0 query `SELECT products WHERE sku = ?` dan 0 query `SELECT categories WHERE slug = ?`) |
| 9 | Seluruh test terkait berhasil | **Terpenuhi** (36/36 T1, 4/4 T2, 268/270 full suite; 2 failure hanya `chmod 0600` NTFS pra-ada) |
| 10 | Tidak ada regresi pada transaksi dan saldo | **Terpenuhi** (`H2hTest`, `SupplierRaceTest`, `WebhookRaceTest`, `DigiflazzSendLockTest`, `RaceIsolationTest`, `MemberFlowTest`, `AdminPanelTest` semuanya hijau) |

---

## 9. Rekomendasi Milestone Selanjutnya (Milestone 2)

Setelah `feat/ariq/m1-safety-hardening` direview dan di-merge ke `main`, lanjutkan ke **Milestone 2 — UX Reseller & API H2H**:
1. Revoke/nonaktifkan API key reseller + tombol salin + resend webhook manual (tetap menghormati `claim_token`) + konversi timestamp WIB dan tambah `TEST-TIMEOUT` di `/integrasi`.
2. Live polling status `pending` di `/riwayat` (sesuai janji flash message `MemberController::order()`) + modal/halaman detail transaksi reseller + tombol salin SN.
3. Halaman error kustom bahasa Indonesia (`403`, `404`, `419`, `429`, `500`, `503`), breadcrumb, rapikan duplikasi `Riwayat deposit` di `member-menu.blade.php`, dan kelompokkan sidebar admin.
4. Lengkapi `/docs` (tabel kode error + HTTP status, contoh JSON respons semua endpoint & webhook, contoh cURL/JS/Python, jadwal retry webhook).
