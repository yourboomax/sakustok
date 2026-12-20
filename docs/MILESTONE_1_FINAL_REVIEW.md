# SakuStok — Final Review Milestone 1

> **Branch:** `feat/ariq/m1-safety-hardening` (bercabang dari `main` @ `bdcf139`)
> **Jenis Pemeriksaan:** READ-ONLY Final Review — tidak ada perubahan fitur baru, tidak ada perubahan source code pada tahap ini, tidak ada commit, push, merge, atau deploy.
> **Tanggal:** 20 Desember 2026

---

## 1. Ringkasan Status Kesiapan Merge

**Status:** **SIAP MERGE DENGAN 2 CATATAN PERBAIKAN MINOR (Conditionally Ready)**

- Seluruh tujuan keamanan inti Milestone 1 (`TrustConfiguredProxies` + urutan middleware + `config:cache`, perlindungan penghapusan akun & integritas finansial, normalisasi email & rule `NotDisposableEmail`, `Transaction::$hidden`/`$casts`, label `member-status`, migrasi `products`, optimasi N+1 impor katalog, dan sinkronisasi teks jadwal) **terverifikasi bekerja dengan benar**.
- Tidak ada file kritis/sensitif yang tersentuh (`TransactionProcessor.php`, `DigiflazzSendLock.php`, `WebhookService.php`, `TransactionService.php`, `WalletService.php`, `DepositService.php`, `TripayDriver.php`, `DigiflazzDriver.php`, `AuthenticateH2h.php`, `ConfigureDigiflazzCommand.php`, `CatalogSyncTest.php`, `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `routes/console.php`, `routes/api.php`).
- Dua kegagalan `CatalogSyncTest` di lokal **terbukti 100% disebabkan perilaku Windows NTFS** terhadap `chmod 0600` (bukan bug aplikasi) dan tidak mengubah perilaku verifikasi `0600` di Linux CI (`ubuntu-latest`).
- Ditemukan **2 temuan nyata baru** pada `ProductInputProfile::forOffer()` (urutan cek `matchBrand()` sebelum `$categoryType === 'game'` dan pencocokan substring) serta **2 catatan hardening minor** pada `ProfileController::destroy()` dan `ProductInputProfile::forProduct()` yang sebaiknya dicatat atau dirapikan dengan patch kecil sebelum mengimpor katalog live skala penuh.

---

## 2. Verifikasi 10 Poin Review

### 1–3. Investigasi `CatalogSyncTest.php` Baris 201 & 230 (Windows NTFS vs Linux CI)

- **Lokasi:**
  - `tests/Feature/CatalogSyncTest.php:201` (`test_configure_command_saves_credentials_privately_then_syncs_and_imports`)
  - `tests/Feature/CatalogSyncTest.php:230` (`test_catalog_key_is_saved_separately_without_touching_the_transaction_key`)
- **Assertion yang gagal:** `$this->assertSame('600', substr(sprintf('%o', fileperms($dir.'/.env')), -3));` — aktual `'666'` di mesin lokal Windows.
- **Bukti kode aplikasi:** `app/Console/Commands/ConfigureDigiflazzCommand.php:85-87` tetap memanggil `chmod($temp, 0600); rename($temp, $path);` dan **tidak diubah** pada branch ini (`git diff` kosong).
- **Bukti eksperimen Windows:**
  ```text
  PHP_OS_FAMILY=Windows
  perms=666
  ```
  Di Windows NTFS, `chmod($file, 0600)` tidak memetakan bit izin POSIX group/other, sehingga `fileperms()` mengembalikan mode `0666` untuk file writable biasa.
- **Verifikasi Linux CI:**
  - `.github/workflows/tests.yml` menjalankan `php artisan test` di `runs-on: ubuntu-latest` (Linux POSIX) dengan matrix PHP `8.2` dan `8.4`.
  - File `tests/Feature/CatalogSyncTest.php` **tidak dimodifikasi**, sehingga Linux CI tetap memverifikasi izin `0600` secara ketat tanpa melemahkan assertion.
- **Kesimpulan:** **Bukan bug aplikasi.** Jangan mengubah `chmod 0600` atau melemahkan assertion di `CatalogSyncTest.php` kecuali tim secara eksplisit ingin memakai `if (PHP_OS_FAMILY !== 'Windows')` pada pengujian lokal — untuk saat ini membiarkan test tetap ketat adalah pilihan yang aman.

### 4. Review Migrasi Baru (`2026_12_20_000001_add_input_metadata_to_products.php`)

- **Kolom yang ditambahkan pada `products`:**
  - `input_profile`: `string(24)->nullable()->after('needs_zone')`
  - `zone_profile`: `string(24)->nullable()->after('input_profile')`
  - `zone_label`: `string(40)->nullable()->after('zone_profile')`
- **Penilaian:**
  - `up()` & `down()` simetris dan aman di-rollback.
  - Seluruh kolom `nullable` tanpa default memaksa penulisan ulang baris lama (instan di MariaDB/MySQL/PostgreSQL/SQLite; `after()` diabaikan secara aman oleh PostgreSQL & SQLite).
  - Tidak ada konflik nama kolom maupun index dengan migrasi `2026_12_18_000003` s.d. `2026_12_19_161111`.
  - Ukuran `string(24)` dan `string(40)` sangat memadai untuk nilai allowlist (`numeric`, `alphanumeric`, `riot_id`, `server`) dan label singkat (`Zone ID`, `Server`).

### 5–6. Review Keamanan `TrustedProxies`, Urutan Middleware & `config:cache`

- **Urutan global middleware aktual** (hasil inspeksi `$kernel->getGlobalMiddleware()` di PHP 8.4):
  1. `App\Http\Middleware\TrustConfiguredProxies` ← **paling awal, tanpa duplikasi `TrustProxies` bawaan**
  2. `App\Http\Middleware\ForceHttps` ← menerima `$request->secure()` dan `$request->ip()` yang sudah akurat
  3. `Illuminate\Http\Middleware\ValidatePathEncoding`
  4. `Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks`
  5. `Illuminate\Foundation\Http\Middleware\HandleCors`
  6. `Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance`
  7. `Illuminate\Http\Middleware\ValidatePostSize`
  8. `Illuminate\Foundation\Http\Middleware\TrimStrings`
  9. `Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull`
  10. `App\Http\Middleware\SecurityHeaders`
- **Hasil uji `php artisan config:cache`** (dengan `TRUSTED_PROXIES="10.20.0.1,10.20.1.0/24,*"` saat cache dibuat, lalu variabel env proses dihapus):
  ```text
  CACHED_RAW="10.20.0.1,10.20.1.0\/24,*"
  PARSED=["10.20.0.1","10.20.1.0\/24"]
  ENV_DIRECT=false
  ```
  - Membuktikan `config/security.php` meng-cache `TRUSTED_PROXIES` dengan benar.
  - Membuktikan `TrustConfiguredProxies` membaca `config('security.trusted_proxies')`, bukan `env()`.
  - Membuktikan wildcard `*` tetap ditolak oleh `TrustedProxies::parse()`.
  - Cache dibersihkan kembali segera setelah pengujian (`CONFIG_CACHE_EXISTS=False`).
- **Keamanan spoofing:**
  - `TrustConfiguredProxies::setTrustedProxyIpAddresses()` di-override agar selalu memakai `setTrustedProxyIpAddressesToSpecificIps($request, $this->proxies())`, memutus fallback ke `config('trustedproxy.proxies')` maupun wildcard default Forge/Vapor/Cloud.
  - `TrustedProxies::parse()` hanya meloloskan IPv4/IPv6/CIDR valid dan menolak `*`, `**`, serta prefix di luar `0..32` (IPv4) / `0..128` (IPv6).
  - *Catatan:* `HEADER_X_FORWARDED_HOST` ikut dipercaya dari proxy terdaftar; pastikan di produksi origin tidak dapat diakses langsung dari internet publik (hanya dari IP proxy yang didaftarkan) dan pertimbangkan `TrustHosts` pada fase hardening berikutnya.

### 7. Review `ProfileController` & Integritas Histori Finansial

- Seluruh FK / referensi ke `users` dari seluruh 14 migrasi telah diaudit:
  - **Dicek & diblokir sebelum hapus:** `balances (amount != 0)`, `transactions.user_id`, `deposits.user_id`, `balance_mutations.user_id`, `api_credentials.user_id`, `testimonials.user_id`, `audit_logs.actor_id`, `catalog_syncs.actor_id`, `fraud_alerts.reviewer_id`.
  - **Aman `nullOnDelete()` (jejak tetap tersimpan tanpa FK error):** `api_logs.user_id`, `security_events.user_id`, `fraud_alerts.user_id`.
  - **Aman `cascadeOnDelete()`:** `balances.user_id` (hanya ikut terhapus ketika `amount === 0` dan tidak ada `balance_mutations`).
  - **Tanpa FK namun di-index:** `sessions.user_id`.
- `DB::transaction()` + `User::lockForUpdate()` memastikan pengecekan aman dari race condition.
- Ketika penghapusan ditolak, baris `security_events` (`account.deletion_blocked`) **tetap ter-commit** karena `return $blockedReason` keluar dari transaksi secara normal, baru `ValidationException` dilempar di luar transaksi.
- Ketika penghapusan diizinkan (akun baru tanpa saldo & histori), `security_events` (`account.deleted`, `user_id = null`) dan `audit_logs` (`actor_id = null`, `subject_type = 'user'`, `subject_id = $locked->id`) dicatat sebelum `$locked->delete()`.
- **Catatan minor (Low):**
  - `seller_order_logs.actor_id` (migrasi `2026_12_18_000007_create_seller_order_logs.php:15`, tanpa FK) tidak masuk daftar cek `ProfileController::destroy()`. Di alur normal setiap perubahan seller juga menulis `audit_logs` (yang sudah diblokir), namun karena `AdminPanel::product()` memakai inner `join('users as u', 'u.id', '=', 'l.actor_id')`, menambahkan cek `seller_order_logs.actor_id` (atau melarang self-delete untuk `role === 'admin'`) akan lebih defensif.

### 8. Review Kurasi Otomatis Produk Belum Dikenal

Hasil uji `ProductInputProfile::forOffer()`:
- `('Super Unknown RPG', 'game')` → `curated: false` (masuk `inactive` + `locked = true`) ✅
- `('Google Play', 'voucher')` → `curated: false` ✅
- `('Netflix', 'streaming')` → `curated: false` ✅
- `('Telkomsel', 'pulsa')` → `curated: true`, `input_profile: 'numeric'` ✅
- **⚠️ Temuan Nyata — Urutan `matchBrand()` sebelum cek `$categoryType` (`app/Support/ProductInputProfile.php:52-66`):**
  - Hasil uji aktual: `forOffer('Valorant', 'voucher')` mengembalikan `{"curated":true,"needs_zone":false,"input_profile":"riot_id",...}`!
  - Penyebab: `matchBrand()` dijalankan untuk **semua kategori**, sehingga penawaran **voucher / gift card** yang brand-nya sama dengan game terkenal (mis. *Valorant*, *Mobile Legends*, *Genshin Impact*) akan ikut terklasifikasi `curated: true` (`active`) dan memakai aturan input game direct top-up.
  - **Rekomendasi:** Batasi `matchBrand()` di `forOffer()` hanya ketika `$categoryType === 'game'`.
- **⚠️ Temuan Nyata Minor — Pencocokan Substring `str_contains()` (`app/Support/ProductInputProfile.php:141`):**
  - Hasil uji aktual: `forOffer('Mobile Legends: Adventure', 'game')` ikut cocok ke rule `'mobile legends'` (`needs_zone: true, zone_profile: 'numeric'`).
  - **Rekomendasi:** Pertimbangkan exact match / daftar alias eksplisit (mis. `'mobile legends'`, `'mobile legends: bang bang'`, `'mlbb'`) agar game spin-off masuk kurasi admin terlebih dahulu.

### 9. Kompatibilitas dengan Data Produk yang Sudah Ada

- Seluruh 3 kolom baru `nullable` — baris lama dengan `input_profile = null`, `zone_profile = null`, `zone_label = null` tetap valid.
- `CatalogService::products()` / `present()` dan `resources/client/sakustok-sync.php` **tidak diubah**, sehingga kontrak JSON, format CSV produk, dan `ETag` `GET /api/v1/products` tetap 100% kompatibel dengan toko klien lama.
- `AdminCatalog::product()` memakai `array_key_exists()`, sehingga caller lama (`ImportCatalogOffer` dan form tanpa field baru) tidak menimpa metadata eksisting, sementara admin dapat mengosongkan pilihan di form untuk reset ke `null`.
- `OrderRequest::resolveProduct()` dan `MemberPanel::buy()` selalu melakukan eager-load `with('category:id,type')` sehingga tidak memicu lazy-loading query.
- **Catatan minor (Low):** Di `app/Support/ProductInputProfile.php:108`, `$product->category?->type` dapat memicu query lazy-load bila ada caller masa depan yang mengirim `Product` tanpa relasi `category` ter-load (aman memakai `$product->relationLoaded('category') ? $product->category?->type : null` atau selalu eager-load).

### 10. Audit `git diff` & File Sensitif

- Seluruh 23 file modified + 7 file untracked M1 + `docs/SAKUSTOK_GAP_ANALYSIS.md` + laporan ini telah diperiksa:
  - Tidak ada credential, API key, token, atau `.env` yang ikut tersentuh/terbuat.
  - Tidak ada `dd()`, `dump()`, `var_dump()`, `{!! ... !!}`, atau `env()` baru di luar `config/*.php`.
  - `git diff` pada seluruh file kritis/terlindungi (`TransactionProcessor.php`, `DigiflazzSendLock.php`, `WebhookService.php`, `TransactionService.php`, `WalletService.php`, `DepositService.php`, `TripayDriver.php`, `DigiflazzDriver.php`, `AuthenticateH2h.php`, `ConfigureDigiflazzCommand.php`, `CatalogSyncTest.php`, `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `routes/console.php`, `routes/api.php`) **kosong (0 baris berubah)**.

---

## 3. Daftar Temuan & Risiko

| ID | Tingkat | Temuan | Lokasi | Rekomendasi |
|---|---|---|---|---|
| **REV-01** | **Medium** | `forOffer()` memanggil `matchBrand()` sebelum memastikan `$categoryType === 'game'`, sehingga voucher/gift card ber-brand game terkenal (mis. Valorant di kategori `voucher`) bisa otomatis `active` dengan profil ID game. | `app/Support/ProductInputProfile.php:52-66` | Batasi `matchBrand()` hanya untuk `$categoryType === 'game'` + tambah test voucher Valorant/MLBB masuk kurasi (`inactive` + `locked`). |
| **REV-02** | **Low–Medium** | `str_contains()` pada `matchBrand()` membuat spin-off seperti `Mobile Legends: Adventure` otomatis memakai aturan `Mobile Legends`. | `app/Support/ProductInputProfile.php:141` | Gunakan exact match + alias eksplisit per game (atau tolak spin-off ke kurasi). |
| **REV-03** | **Low** | `ProfileController::destroy()` belum memeriksa `seller_order_logs.actor_id` atau memblokir self-delete bagi akun `role === 'admin'`. | `app/Http/Controllers/ProfileController.php:66-74` | Tambah cek `seller_order_logs.actor_id` dan/atau blok self-delete `role === 'admin'`. |
| **REV-04** | **Low** | `ProductInputProfile::forProduct()` dapat memicu lazy-load `$product->category` jika dipanggil dengan model yang belum eager-load relasi `category`. | `app/Support/ProductInputProfile.php:108` | Gunakan guard `relationLoaded('category')` atau pastikan seluruh caller selalu eager-load. |
| **REV-05** | **Info** | `HEADER_X_FORWARDED_HOST` dipercaya bila request datang dari IP di `TRUSTED_PROXIES`. | `bootstrap/app.php:25-30` | Pastikan origin server memblokir koneksi langsung dari luar proxy/CDN dan pertimbangkan `TrustHosts`. |
| **REV-06** | **Info** | 2 test `CatalogSyncTest` (`fileperms() === '600'`) selalu gagal di Windows NTFS (`'666'`). | `tests/Feature/CatalogSyncTest.php:201,230` | Biarkan tetap ketat; jadikan hasil CI Linux (`ubuntu-latest`) sebagai acuan merge gate. |
| **REV-07** | **Info** | Kebijakan login web akun `frozen` masih terbuka untuk keputusan bisnis (`PRD` FR-04 hanya melarang transaksi & API). | `app/Http/Requests/Auth/LoginRequest.php` | Putuskan Opsi A (baca-saja) atau Opsi B (blok login & cabut sesi) sebelum rilis live. |

---

## 4. Test yang Dijalankan

| Suite / Pemeriksaan | Lingkungan | Hasil Aktual |
|---|---|---|
| Re-run seluruh 14 kelas test relevan (`TrustedProxiesTest`, `MilestoneOneSecurityTest`, `MilestoneTwoCatalogAndOrderTest`, `ProfileTest`, `PasswordResetTest`, `RegistrationTest`, `SecurityHardeningTest`, `PublicLaunchTest`, `CatalogSyncTest`, `MemberFlowTest`, `H2hTest`, `ClientCatalogTest`, `AdminPanelTest`, `ScheduleTest`) | Windows, PHP `8.4.12`, SQLite `:memory:` | **105 / 107 PASS** (1.137 assertions, 15,8 dtk) — 2 failure hanya `CatalogSyncTest.php:201,230` (`'666'` vs `'600'` NTFS). |
| Probe empiris `chmod(0600)` + `fileperms()` | Windows NTFS, PHP `8.4.12` | `PHP_OS_FAMILY=Windows`, `perms=666` (membuktikan penyebab OS). |
| Probe `php artisan config:cache` + `getGlobalMiddleware()` + `forOffer()` | Windows, PHP `8.4.12` (cache dibersihkan kembali setelah uji) | `config:cache` **PASS** (`ENV_DIRECT=false`, wildcard `*` tertolak); urutan middleware **PASS** (`TrustConfiguredProxies` → `ForceHttps`); `forOffer()` mengungkap **REV-01** dan **REV-02**. |
| Full PHPUnit Suite *(eksekusi implementasi M1 sebelumnya pada kode yang sama persis)* | Windows, PHP `8.4.12`, SQLite `:memory:` | **268 / 270 PASS** (2.539 assertions, 68,1 dtk) — 2 failure sama (`CatalogSyncTest.php:201,230`). |

---

## 5. Hasil Verifikasi Windows vs Linux

| Aspek | Windows Lokal (NTFS) | Linux CI (`ubuntu-latest`) |
|---|---|---|
| `ConfigureDigiflazzCommand::writeEnv()` | Memanggil `chmod($temp, 0600)`, namun NTFS menyimpan mode `0666`. | POSIX menerapkan mode `-rw-------` (`0600`). |
| `CatalogSyncTest` baris 201 & 230 | Gagal (`'666'` !== `'600'`). | Tetap ketat memverifikasi `'600'` (belum dijalankan di GitHub Actions karena branch belum di-push). |
| `TrustedProxies`, `config:cache`, `ProfileController`, `OrderRequest`, `ImportAllCatalogOffers`, dan seluruh suite lain | **100% lulus** (105/105 selain 2 cek NTFS). | Siap diverifikasi otomatis oleh workflow `.github/workflows/tests.yml` (PHP `8.2` & `8.4`) setelah PR dibuka. |

---

## 6. Rekomendasi Deployment

1. **Sebelum Merge:**
   - *(Opsional sangat disarankan — patch kecil 10–15 baris):* perbaiki **REV-01** (batasi `matchBrand()` hanya untuk `$categoryType === 'game'`), **REV-02** (alias eksplisit alih-alih substring longgar), dan **REV-03** (cek `seller_order_logs.actor_id` / blok self-delete admin) bila Anda menginginkan nol temuan Medium saat merge.
   - Commit perubahan branch `feat/ariq/m1-safety-hardening` (pastikan `vendor/`, `node_modules/`, `public/build/` tetap ter-gitignore), push ke remote, dan buka Pull Request ke `main` agar CI Linux (`ubuntu-latest`, PHP `8.2` & `8.4`) memverifikasi penuh termasuk `CatalogSyncTest` `0600`.
2. **Saat Deploy ke Staging/Produksi:**
   - Buat backup database terlebih dahulu.
   - Jalankan `php artisan migrate --force` (menambahkan 3 kolom nullable pada `products`).
   - Pastikan `.env` produksi mengatur `SESSION_SECURE_COOKIE=true`, `BOT_GUARD_ENABLED=true`, serta `TRUSTED_PROXIES` diisi **hanya** IP/CIDR proxy resmi (biarkan kosong bila trafik langsung).
   - Jalankan `php artisan config:cache` dan `npm run build` di environment rilis.
   - Verifikasi manual satu kali di staging: header `X-Forwarded-Proto: https` dari proxy tidak menimbulkan redirect loop 301, dan header spoofing dari IP non-proxy diabaikan.
   - Sebelum mengaktifkan transaksi live untuk game non-MLBB, audit metadata `input_profile`, `zone_profile`, dan `zone_label` produk hasil impor serta pastikan kecocokan penggabungan `destination . zone` dengan spesifikasi Digiflazz.

---

## 7. Keputusan yang Ditunggu Sebelum Milestone 2

1. Apakah **REV-01 s.d. REV-04** ingin diperbaiki sebagai patch kecil di `feat/ariq/m1-safety-hardening` sebelum commit/PR, atau langsung di-merge dengan catatan tindak lanjut?
2. Kebijakan akun `frozen` (**REV-07**): pertahankan akses baca-saja (Opsi A) atau blokir login & cabut sesi aktif (Opsi B)?
3. Konfirmasi untuk mulai **Milestone 2** setelah Milestone 1 disetujui.
