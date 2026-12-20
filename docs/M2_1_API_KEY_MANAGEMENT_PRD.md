# PRD SakuStok M2-1: API Key Management

> **Versi:** 1.0 (20 Desember 2026)
> **Status:** Diimplementasikan pada branch `feat/ariq/m2-api-key-management` (commit `49d2c85`, basis `origin/main` `f19ce8b`; terpisah dari PR #18)
> **Dokumen Teknis Pendamping:** `docs/M2_1_API_KEY_MANAGEMENT_DESIGN.md`
> **Acuan Produk Induk:** `docs/PRD.md`

---

## 1. Ringkasan Produk

Fitur **API Key Management (M2-1)** memberi reseller dan developer SakuStok kendali siklus hidup penuh atas kredensial API H2H untuk lingkungan **Sandbox** dan **Produksi** melalui halaman `/integrasi`. Sebelumnya, reseller hanya dapat menerbitkan atau mengganti ulang (*regenerate*) kunci tanpa mekanisme pencabutan (*revoke*), tanpa visibilitas status maupun waktu pakai, tanpa tombol salin aman, dan tanpa jejak audit penuh di `audit_logs`.

### Tujuan
1. Memungkinkan reseller menghentikan akses API H2H secara instan (*soft revocation*) tanpa harus membuat ulang kredensial baru.
2. Menjamin transaksi `pending` yang sudah diterima sebelum pencabutan tetap selesai diproses dan tetap mengirim webhook (**Opsi A**).
3. Menjaga keamanan kredensial: kredensial plaintext dikirim satu kali melalui response penerbitan (`Cache-Control: no-store`) untuk ditampilkan sementara kepada pengguna, tidak disimpan secara persisten di browser maupun di log/audit trail, dan pencabutan wajib verifikasi kata sandi (`current_password`).
4. Memberikan antarmuka `/integrasi` yang jelas, responsif, patuh CSP, dan memisahkan secara tegas lingkungan `Sandbox` vs `Produksi`.
5. Menyediakan jejak audit (`audit_logs`) dan `security_events` yang konsisten, atomik, bebas duplikasi, dan bebas rahasia.

---

## 2. Pengguna & User Stories

| Persona | Kebutuhan Utama |
|---|---|
| **Pemilik toko online / Reseller H2H** | Segera mencabut API key produksi bila server dicurigai bocor, tanpa kehilangan webhook transaksi `pending`. |
| **Developer integrasi** | Menguji sandbox (`TEST-SUCCESS`, `TEST-PENDING`, `TEST-FAILED`, `TEST-TIMEOUT`), menyalin key/secret baru dengan aman tanpa salah blok, dan memantau waktu pakai terakhir (`last_used_at`) serta waktu log dalam WIB. |
| **Admin / Tim Keamanan** | Melihat jejak audit penerbitan & pencabutan API key tanpa risiko kebocoran kredensial di log. |
| **Pemilik akun dibatasi (`frozen`)** | Tetap dapat mencabut API key miliknya yang diduga bocor (dengan `current_password`), tetapi tetap tidak bisa menerbitkan kunci baru atau melakukan transaksi. |

---

## 3. Ruang Lingkup (Scope)

### Termasuk dalam M2-1 (`49d2c85`)
- Kolom *soft revocation* (`revoked_at`, `revoked_reason`) pada `api_credentials`.
- Helper status `isRevoked()` dan `isActive()` pada model `ApiCredential`.
- Alur `DELETE /integrasi/{mode}` (`RevokeCredentialRequest`, `CredentialService::revoke()`, `CredentialController::destroy()`).
- Penolakan instan kunci yang dicabut pada `AuthenticateH2h` (`HTTP 401`, `code: '13'`).
- Reset status revocation dan pencatatan audit atomik pada `CredentialService::issue()`, penghapusan event duplikat `api.key_issued` dari `SecurityEvents::response()`, serta pemisahan bucket rate limiter (`credentials-store` & `credentials-revoke`).
- Pembaruan UI `/integrasi` (`resources/views/api/credentials.blade.php` & `resources/js/app.js`): kartu `Sandbox` & `Produksi`, badge status, metadata WIB, tombol salin Clipboard API patuh CSP, modal konfirmasi revoke per mode, notice akun `frozen`, dan info SKU `TEST-TIMEOUT`.
- Automated feature tests untuk seluruh alur backend, autentikasi H2H, audit, rate limiter, UI, CSP, dan regresi webhook **Opsi A**.

### Di Luar Ruang Lingkup (Non-Scope / Kandidat Fase Lanjutan)
- Multi-key aktif per mode untuk *zero-downtime key rotation* (memerlukan perubahan `unique(['user_id', 'mode'])` dan `WebhookService::credential()`).
- Edit IP whitelist / URL webhook tanpa merotasi `secret`.
- Halaman riwayat log API & webhook dengan pencarian, filter tanggal, dan pagination.
- Perubahan endpoint `/api/v1/*`, format HMAC-SHA256, `ETag`, `WebhookService`, engine transaksi, saldo, deposit, atau refund.

---

## 4. Aturan Bisnis & Keputusan Terkunci

1. **Soft Revocation sebagai *Single Source of Truth*:** Pencabutan hanya mengisi `revoked_at` (dan `revoked_reason` opsional maks. 200 karakter). Baris `api_credentials` tidak pernah dihapus dan tidak memakai kolom boolean `is_active` duplikat.
2. **Kebijakan Webhook — Opsi A (Disetujui):**
   - Request API H2H baru dengan kunci yang dicabut langsung ditolak (`HTTP 401`, `code: '13'`) tanpa memperbarui `last_used_at`.
   - Transaksi `pending` yang diterima sebelum pencabutan tetap diproses, dan webhook status final tetap dikirim memakai `secret` & `webhook_url` pada baris yang dipertahankan.
   - Mekanisme `claim_token`, retry, idempotency, dan SSRF guard pada `WebhookService` tidak diubah.
3. **Pengecualian Keamanan Akun `frozen` (Disetujui):**
   - Akun `frozen` **dilarang** menerbitkan/membuat ulang API key (`POST /integrasi`), memanggil `/api/v1/*`, maupun melakukan mutasi lain.
   - Akun `frozen` **diperbolehkan** mencabut API key miliknya sendiri (`DELETE /integrasi/{mode}`) setelah verifikasi `current_password` dan email terverifikasi.
4. **Kerahasiaan Kredensial:**
   - API key dan secret plaintext **dikirim satu kali melalui response HTTP penerbitan** (`POST /integrasi`, HTTP `200`, header `Cache-Control: no-store`) dan **ditampilkan sementara kepada pengguna** agar dapat disalin.
   - Kredensial plaintext **tidak disimpan secara persisten di browser** (`localStorage`, `sessionStorage`, maupun cookie), tidak ditaruh di atribut `x-data`, dan tidak dicatat ke `console.log`.
   - Di sisi server, `api_key` hanya disimpan sebagai hash SHA-256 (`api_key_hash`) bersama prefix ter-masking (`api_key_prefix`), sedangkan `secret` disimpan terenkripsi di database (cast `encrypted`). Setelah halaman dimuat ulang, kredensial plaintext tidak dapat diambil kembali.
   - Kredensial plaintext, `api_key_hash`, `api_key_prefix`, `password`, header `Authorization`, signature HMAC, dan path webhook **tidak dimasukkan ke log maupun audit trail** (`audit_logs`, `security_events`, `api_logs`).
5. **Anti-IDOR & Step-up Auth:** Tidak menerima `user_id` atau `credential_id` dari klien; `mode` dikunci dari route parameter (`production` / `sandbox`) dan query dikunci ke `(Auth user_id, mode)`. Pencabutan wajib `current_password` dan CSRF.
6. **Penerbitan Ulang (*Reissue*):** Menerbitkan ulang pada mode yang sama mereset `revoked_at`, `revoked_reason`, dan `last_used_at` ke `null`, mengganti hash dan secret sehingga kunci lama tetap ditolak secara permanen.
7. **Arti `TEST-TIMEOUT`:** `TEST-TIMEOUT` adalah SKU simulasi koneksi terputus pada Sandbox (`MockDriver`) yang membuat transaksi tetap `pending`, **bukan** status API key dicabut.

---

## 5. Kebutuhan Fungsional

| Kode | Kebutuhan | Status (`49d2c85`) |
|---|---|---|
| **FR-AKM-01** | Tabel `api_credentials` menyimpan `revoked_at` (nullable timestamp) dan `revoked_reason` (nullable string 200) tanpa merusak data lama atau constraint `unique(['user_id', 'mode'])`. | Selesai |
| **FR-AKM-02** | Reseller terverifikasi dapat mencabut API key `sandbox` atau `production` miliknya sendiri melalui `DELETE /integrasi/{mode}` dengan konfirmasi `current_password` dan alasan opsional. | Selesai |
| **FR-AKM-03** | Pencabutan berulang bersifat *idempotent*: tidak mengubah `revoked_at`/`revoked_reason` awal dan tidak membuat log duplikat. | Selesai |
| **FR-AKM-04** | Request ke `/api/v1/*` menggunakan kunci yang dicabut langsung ditolak `HTTP 401`, `code: '13'`, tanpa memperbarui `last_used_at` dan tanpa membocorkan detail internal. | Selesai |
| **FR-AKM-05** | Transaksi `pending` yang diterima sebelum pencabutan tetap diproses dan webhook status final tetap terkirim (**Opsi A**). | Selesai |
| **FR-AKM-06** | Penerbitan ulang setelah pencabutan mengaktifkan kunci baru (`revoked_at = null`, `revoked_reason = null`, `last_used_at = null`) sementara kunci lama tetap ditolak. | Selesai |
| **FR-AKM-07** | Akun `frozen` ditolak pada penerbitan/penggunaan API H2H tetapi tetap dapat mencabut kunci aktif miliknya sendiri setelah verifikasi `current_password`. Akun belum verifikasi email ditolak seluruhnya. | Selesai |
| **FR-AKM-08** | Penerbitan (`api_credential.issued` / `api.key_issued`) dan pencabutan pertama (`api_credential.revoked` / `api.key_revoked`) tercatat atomik masing-masing tepat satu kali tanpa `key`, `secret`, `api_key_hash`, `api_key_prefix`, `password`, `Authorization`, signature HMAC, maupun path webhook. | Selesai |
| **FR-AKM-09** | Rate limiter `POST /integrasi` (`throttle:5,1,credentials-store`) dan `DELETE /integrasi/{mode}` (`throttle:5,1,credentials-revoke`) terpisah satu sama lain serta terpisah dari `deposit` dan `testimoni`. | Selesai |
| **FR-AKM-10** | Halaman `/integrasi` menampilkan kartu `Sandbox` dan `Produksi` terpisah (dengan peringatan eksplisit pada Produksi), badge `Aktif` / `Dicabut` / `Belum dibuat`, prefix ter-masking, `last_used_at`, `revoked_at`, alasan pencabutan, webhook URL, IP whitelist, serta info `TEST-TIMEOUT`. | Selesai |
| **FR-AKM-11** | Tombol **Salin** hanya tampil pada alert sekali tampil `POST /integrasi` melalui Clipboard API + fallback aman di `resources/js/app.js` (patuh CSP, tanpa inline `<script>` / `on*=`), dan modal pencabutan terpisah memakai error bag `revokeSandbox` / `revokeProduction` dengan *loading state*. | Selesai |

---

## 6. Kebutuhan Non-Fungsional

- **Keamanan & CSP:** `Content-Security-Policy` (`script-src 'self' 'unsafe-eval' https://challenges.cloudflare.com;`) tetap utuh tanpa pelonggaran; respons `/integrasi` selalu membawa `Cache-Control: no-store`.
- **Konsistensi Waktu:** Metadata `last_used_at`, `revoked_at`, dan log API ditampilkan dalam **WIB (`Asia/Jakarta`)**; baris konfirmasi pengiriman webhook mempertahankan timestamp **UTC** asli berdampingan dengan **WIB** agar kompatibel dengan kontrak pengujian `WebhookRaceTest`.
- **Responsivitas & Aksesibilitas:** Layout responsif berbasis Tailwind (`md:grid-cols-2`, `flex-wrap`, `break-all`, `min-w-0`), feedback salin memakai `aria-live="polite"`, label aksesibilitas tombol aksi jelas (`Buat API key Sandbox/Produksi`, `Buat ulang API key Sandbox/Produksi`, `Salin API key`, `Salin Secret`).
- **Kompatibilitas H2H:** Tidak mengubah endpoint `/api/v1/*`, header autentikasi, signature HMAC-SHA256, format JSON, kode galat, maupun `ETag` katalog.

---

## 7. Kriteria Penerimaan & Verifikasi

- [x] Migrasi `2026_12_20_000003_add_revocation_to_api_credentials.php` bersifat *additive* nullable, `up()`/`down()` simetris, lolos uji pada database SQLite terisolasi, dan tercatat `[1] Ran` saat disinkronkan pada database MySQL lokal `sakustok_operasional` (Laragon). *(Sebelumnya bernama `2026_12_20_000002` lalu diubah ke `2026_12_20_000003` agar tidak bertabrakan dengan migrasi PR #19 `add_checkout_url_to_deposits`. Belum diuji pada database MySQL/MariaDB staging atau produksi.)*
- [x] Seluruh alur backend (`ApiCredentialRevocationTest`, `ApiKeyRevocationFlowTest`, `H2hRevokedKeyAuthTest`, `ApiKeyAuditAndRateLimitTest`) dan UI/CSP (`ApiKeyManagementUiTest`) lulus.
- [x] Suite PHPUnit penuh lulus: **289 tests, 2.787 assertions** (`PHP 8.4.12`, SQLite `:memory:`), `php -l` lulus, `vendor/bin/pint --test` lulus, `npm run build` lulus, dan `git diff --check` bersih.
- [x] Seluruh file terproteksi transaksi, saldo, deposit, webhook, `routes/api.php`, `ProfileController.php`, `composer.*`, dan `package*.json` memiliki **0 diff**.
- [ ] Uji visual & interaksi Clipboard API/modal langsung di browser desktop & mobile oleh developer/reviewer sebelum rilis produksi.
- [ ] CI GitHub Actions Linux (`PHP 8.2` & `8.4`) hijau sebagai merge gate PR M2-1.

---

## 8. Catatan Rilis & Operasional

- **Urutan deploy produksi (*expand-then-switch*):** jalankan `php artisan migrate --force` **sebelum** kode baru melayani trafik (karena `AuthenticateH2h` versi baru membaca kolom `revoked_at`).
- **Autoloader & aset:** jalankan `composer dump-autoload --optimize --no-dev` (class baru `RevokeCredentialRequest`) dan `npm run build` (perubahan `resources/js/app.js`).
- **Penggunaan `revoked_reason`:** ingatkan pengguna untuk tidak menuliskan kredensial atau informasi rahasia pada kolom alasan pencabutan opsional.
- **Integrasi pasca-M1:** karena PR #18 (`feat/ariq/m1-safety-hardening` @ `566a9f3`) belum di-merge, tidak ada file yang tumpang tindih, namun jalankan ulang CI penuh setelah M1 dan M2-1 sama-sama masuk `main`.
