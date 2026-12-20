# SakuStok — Desain Arsitektur M2-1: API Key Management

> **Jenis Dokumen:** Design & Implementation Reference (M2-1 telah diimplementasikan pada commit `49d2c85`; PR terpisah dari PR #18).
> **Tanggal:** 20 Desember 2026
> **Cabang Saat Ini:** `feat/ariq/m2-api-key-management` @ `49d2c85` (basis `origin/main` `f19ce8b`; `docs/M2_1_API_KEY_MANAGEMENT_PRD.md` dan dokumen ini disiapkan untuk PR M2-1).

---

## Status Branch & PR #18

Verifikasi *read-only* terakhir (`git ls-remote` & `git log`):

| Ref | Commit Hash | Keterangan Terverifikasi |
|---|---|---|
| `refs/heads/main` (lokal) | `bdcf13913fee17e4eba22b98f101b75bd64385ad` | Baseline sebelum PR #17 & PR #18 |
| `refs/heads/origin/main` (remote) | **`f19ce8bc5dd37c70b05c8e7f9b943fc09b8a96b8`** | **PR #17** (`Lewati pemeriksaan izin POSIX di Windows pada uji konfigurasi katalog (#17)`) — basis branch M2-1 |
| `refs/heads/feat/ariq/m1-safety-hardening` / `refs/pull/18/head` | `566a9f376076c07bb0d2eee83598f3c5296abfe0` | **PR #18 — belum di-merge** ke `origin/main`, tidak disentuh oleh M2-1 |
| `refs/heads/feat/ariq/m2-api-key-management` (lokal) | **`49d2c85b31f6d74375d4d74cdd4547257569c605`** | Commit implementasi M2-1.1 s/d M2-1.5 (`feat(api): complete API key management`, **15 file**, `+1586 / -38`), belum di-push |

- **Irisan file PR #18–#21 vs M2-1:** Overlap bersih pada `routes/web.php` (PR #19 menambah `deposits.continue`, PR #21 menambah `sitemap`; tidak bersinggungan dengan blok `/integrasi`). Timestamp migrasi M2-1 diganti dari `2026_12_20_000002` menjadi `2026_12_20_000003` agar unik setelah migrasi PR #18 (`2026_12_20_000001`) dan PR #19 (`2026_12_20_000002`).
- **Dokumen lokal non-PR (tetap dikecualikan):** `docs/M1_PRODUCTION_DEPLOYMENT_READINESS.md`, `docs/M1_PRODUCTION_DEPLOYMENT_RUNBOOK.md`, dan `docs/M2_1_IMPLEMENTATION_READINESS.md`.

---

## Keputusan Desain yang Telah Disetujui

### 1. Kebijakan Webhook Saat API Key Dicabut — **Opsi A (DISETUJUI)**
- API Key yang dicabut (`revoked_at !== null`) **langsung menolak seluruh request API baru** dengan **HTTP `401`**, `code: '13'`.
- Transaksi `pending` yang sudah diterima sebelum pencabutan **tetap diproses**.
- Webhook untuk transaksi tersebut **tetap dikirim** ketika status final tersedia.
- **Larangan perubahan:** Mekanisme `claim_token`, retry, idempotency, SSRF guard, dan race protection pada `app/Services/WebhookService.php` **tidak boleh diubah** dalam M2-1.
- Wajib dilengkapi regression test yang membuktikan transaksi `pending` tetap menyelesaikan pengiriman webhook setelah API key dicabut.

### 2. Kebijakan Akun `frozen` untuk API Key — **Pengecualian Keamanan (DISETUJUI)**
- Akun `frozen` **tidak boleh** menerbitkan / membuat ulang API Key (`POST /integrasi` → ditolak via `H2hException` menjadi redirect dengan error bag `h2h`).
- Akun `frozen` **tidak boleh** menggunakan API H2H (`/api/v1/*` → ditolak `401`, `code: '13'`).
- Akun `frozen` **boleh mencabut (revoke) API Key miliknya sendiri** (`DELETE /integrasi/{mode}`) **setelah verifikasi `current_password`** (untuk memutus akses kunci yang diduga bocor).
- Akun `frozen` **tidak boleh** melakukan tindakan mutasi lainnya (order, deposit, testimoni, unduh CSV/skrip, dsb.).

---

## 1. Kondisi Arsitektur Sebelum M2-1 (Baseline)

> **Catatan:** Bagian 1, Bagian 2, dan Bagian 3 mendokumentasikan kondisi **sebelum** implementasi M2-1 (`f19ce8b`) sebagai dasar audit dan perancangan. Kondisi sistem **setelah** implementasi commit `49d2c85` dijelaskan lengkap pada Bagian 4 dan Bagian 5.

Seluruh komponen API key pada baseline sebelum M2-1:

| Area | File | Ringkasan Implementasi Baseline (Sebelum M2-1) |
|---|---|---|
| **Model** | `app/Models/ApiCredential.php` | `$guarded = ['id']`; `$hidden = ['api_key_hash', 'api_key_prefix', 'secret']`; casts: `secret => 'encrypted'`, `ip_whitelist => 'array'`, `last_used_at => 'datetime'`; relasi `belongsTo(User::class)`. |
| **Migration** | `database/migrations/2026_12_18_000003_create_h2h_tables.php:16-28` | Kolom: `id`, `user_id` (`restrictOnDelete()`), `mode` (`string(20)`, default `'production'`), `api_key_hash` (`string(64)` unique), `api_key_prefix` (`string(16)`), `secret` (`text`), `ip_whitelist` (`json` nullable), `webhook_url` (`string` nullable), `last_used_at` (`timestamp` nullable), `created_at`, `updated_at`. Unique index: `(user_id, mode)`. **Tidak ada** kolom status aktif/nonaktif atau pencabutan. |
| **Controller** | `app/Http/Controllers/Api/CredentialController.php` | Hanya memiliki `index()` (render `api.credentials` + `Cache-Control: no-store`) dan `store()` (panggil `CredentialService::issue()` dan kembalikan `['issued' => $issued]` sekali tampil + `Cache-Control: no-store`). Belum ada `destroy()` / `revoke()`. |
| **FormRequest** | `app/Http/Requests/CreateCredentialRequest.php` | Validasi `password` (`current_password`), `mode` (`production`/`sandbox`), `ip_whitelist` (wajib saat `production`, max 20 IP valid), `webhook_url` (opsional, HTTPS, max 255). |
| **Service** | `app/Services/CredentialService.php` | `issue(User $user, string $mode, array $whitelist, ?string $webhookUrl): array`. Menolak akun `frozen` atau belum verifikasi email (`H2hException('13', ..., 403)`). Validasi regex `webhook_url` HTTPS tanpa port/kredensial/query string. Membuat/menimpa record dengan `ApiCredential::updateOrCreate(['user_id' => $user->id, 'mode' => $mode], [...])`. |
| **Middleware H2H** | `app/Http/Middleware/AuthenticateH2h.php` | Cek limit IP (`300/mnt`), hash `SHA-256` atas `X-API-Key`, cari `api_credentials.api_key_hash`, cek `!$key \|\| isFrozen() \|\| !hasVerifiedEmail()` (`401 code: 13`), limit key (`120/mnt`), timestamp ±300 dtk (`code: 11`), `HMAC-SHA256` (`code: 10`), IP whitelist untuk `production` (`403 code: 12`), tolak query string / body tak sesuai (`code: 23`), update `last_used_at = now()`, catat metadata ke `api_logs`. |
| **Routes** | `routes/web.php:31-34` | `GET /integrasi` (`credentials.index`) dan `POST /integrasi` (`credentials.store`, `throttle:5,1` tanpa nama prefix). Di bawah grup `['auth', 'verified']`. |
| **Blade View** | `resources/views/api/credentials.blade.php` | Menampilkan alert kuning sekali-tampil untuk `key` dan `secret` baru (`data-sensitive select-all`), kartu `Sandbox` dan `Produksi`, prefix ter-masking (`$credential->api_key_prefix . '••••••••'`), form buat/buat ulang kunci, 10 log API terkini, dan 10 log webhook terkini. |
| **Presenter** | `app/Actions/MemberPanel.php:225-234` | `integration(User $user)`: memuat `apiCredentials()->get()->keyBy('mode')`, 10 `api_logs` terbaru, dan 10 `webhook_deliveries` terbaru. |
| **Pemanggil Lain** | `app/Services/WebhookService.php:26-29,81`, `app/Http/Controllers/ProfileController.php:76` | `WebhookService::credential()` mengambil baris `api_credentials` berdasarkan `(user_id, mode)` untuk mengambil `webhook_url` & `secret`. `ProfileController::destroy()` memblokir penghapusan akun yang memiliki baris di `api_credentials`. |
| **Event & Audit** | `app/Services/SecurityEvents.php:35`, `audit_logs` | `SecurityEvents::response()` mencatat `api.key_issued` hanya jika `POST /integrasi` mengembalikan HTTP `200` (`ip`, `user_id`, `http_status`). `CredentialService::issue()` belum menulis ke `audit_logs`. |

---

## 2. Alur Pembuatan & Autentikasi API Key (Baseline Sebelum M2-1 & Tanya Jawab Audit)

Diagram di bawah ini menggambarkan alur **baseline sebelum M2-1** (`f19ce8b`, belum memiliki `revoke()`, reset status reissue, maupun audit `audit_logs`):

```mermaid
sequenceDiagram
    participant R as Reseller (Web)
    participant C as CredentialController
    participant S as CredentialService
    participant DB as api_credentials
    participant A as AuthenticateH2h
    participant H as API Client H2H

    R->>C: POST /integrasi (password, mode, ip_whitelist, webhook_url)
    C->>S: issue(user, mode, whitelist, webhookUrl)
    S->>S: Cek verified, !frozen, validasi HTTPS webhook
    S->>S: key = sks_{test|prod}_ + 48 hex (192-bit), secret = 64 hex (256-bit)
    S->>DB: updateOrCreate(user_id, mode) [api_key_hash=sha256, secret=encrypted, last_used_at=null]
    C-->>R: HTTP 200 (no-store) — key & secret plaintext tampil 1x saja

    H->>A: Request + X-API-Key, X-Timestamp, X-Signature
    A->>DB: SELECT WHERE api_key_hash = sha256(X-API-Key)
    A->>A: Cek ada, !frozen, verified, rate limit, ts ±300s, HMAC-SHA256, IP whitelist
    A->>DB: UPDATE last_used_at = now()
    A-->>H: Teruskan ke H2hController
```

### Jawaban Langsung atas Seluruh Pertanyaan Audit (Baseline → Solusi M2-1)

| Pertanyaan | Jawaban Berdasarkan Kode Aktual |
|---|---|
| **Bagaimana API Key dibuat saat ini?** | `CredentialService::issue()` membuat string `'sks_' . ($mode === 'sandbox' ? 'test_' : 'prod_') . bin2hex(random_bytes(24))` (57 karakter) dan `secret` `bin2hex(random_bytes(32))` (64 karakter). |
| **Bagaimana API Key disimpan?** | `api_key` **tidak** disimpan plaintext; hanya `hash('sha256', $key)` (`api_key_hash`, unique 64 char) dan 15 karakter awal (`api_key_prefix`). `secret` disimpan terenkripsi via cast `encrypted` (AES-256-CBC berbasis `APP_KEY`). |
| **Apakah plaintext API Key masih tersedia setelah dibuat?** | **Tidak.** Plaintext dikirim 1× melalui response HTTP `200` (`Cache-Control: no-store`) untuk ditampilkan sementara kepada pengguna, tidak disimpan secara persisten di browser (`localStorage`/`sessionStorage`/cookie), dan tidak dapat diambil kembali setelah halaman dimuat ulang. |
| **Bagaimana sistem memvalidasi API Key pada setiap request?** | `AuthenticateH2h` menghitung `hash('sha256', (string) $request->header('X-API-Key'))` lalu mencari baris di `api_credentials` (`where('api_key_hash', $digest)`), kemudian memverifikasi status user, rate limit, timestamp, HMAC-SHA256 memakai `$key->secret`, dan IP whitelist produksi. |
| **Bagaimana cara terbaik mencabut API Key?** | **Soft revocation** (`revoked_at` timestamp nullable + `revoked_reason` opsional), **bukan** hard delete baris. Hard delete akan memutus `WebhookService::credential()` untuk transaksi `pending` yang sedang berjalan, menghapus metadata `ip_whitelist`/`webhook_url`/`last_used_at`, dan menghilangkan jejak histori. |
| **Apakah tabel saat ini sudah mendukung status aktif/nonaktif?** | **Belum.** Tidak ada kolom `revoked_at` maupun `is_active`. |
| **Apakah perlu migration baru untuk `revoked_at` atau `is_active`?** | **Ya.** Disarankan memakai **`revoked_at` (nullable timestamp) sebagai *single source of truth*** — tanpa boolean `is_active` duplikat agar tidak mungkin terjadi inkonsistensi (`is_active = true` sementara `revoked_at != null`). Tambah `revoked_reason` (`string(200)` nullable) bila ingin menyimpan alasan opsional. |
| **Bagaimana memastikan API Key yang dicabut langsung ditolak?** | `AuthenticateH2h` memeriksa `$key->revoked_at !== null` (serta method helper `$key->isRevoked()` / `$key->isActive()`) langsung dari DB tanpa caching, sehingga pencabutan berlaku **seketika** (`HTTP 401`, `code: '13'`). |
| **Bagaimana mencegah reseller mencabut API Key milik pengguna lain?** | Route memakai parameter `{mode}` (`whereIn('mode', ['production', 'sandbox'])`), **bukan** `{id}` numerik, dan query selalu di-scope ke `where('user_id', $request->user()->id)->where('mode', $mode)->lockForUpdate()`. Ditambah konfirmasi `current_password` dan proteksi CSRF. |
| **Bagaimana mencatat aktivitas pencabutan?** | Catat langsung di dalam `DB::transaction()` pada `CredentialService::revoke()` ke **`audit_logs`** (`actor_id`, `action: 'api_credential.revoked'`, `subject_type: 'api_credential'`, `subject_id`, `before`, `after`, `ip` — tanpa `key`, `secret`, atau `api_key_hash`) **dan** ke **`security_events`** (`event: 'api.key_revoked'`, `user_id`, `ip`, `http_status`). Jangan hanya bergantung pada `SecurityEvents::response()` yang mengunci path & HTTP `200`. |
| **Bagaimana memastikan tombol copy tidak melanggar CSP?** | `SecurityHeaders.php` melarang inline `<script>` dan atribut `on*="..."` (`script-src 'self' 'unsafe-eval' https://challenges.cloudflare.com`). Gunakan komponen Alpine.js (`x-data` + `@click`) atau fungsi kecil di `resources/js/app.js` (terbundel Vite) yang memanggil `navigator.clipboard.writeText(...)` dengan fallback aman dan feedback `aria-live="polite"`. |

---

## 3. Gap Analysis (Baseline Sebelum M2-1)

Tabel berikut mencatat kesenjangan pada **baseline `f19ce8b` sebelum M2-1** (seluruh item prioritas Tinggi, Sedang, dan Rendah yang termasuk cakupan M2-1 telah diselesaikan pada commit `49d2c85`, kecuali item opsional #9):

| # | Kesenjangan Baseline (Sebelum M2-1) | Dampak | Prioritas M2-1 |
|---|---|---|---|
| 1 | Tidak ada aksi **revoke / nonaktifkan** API key tanpa mengganti ulang (*regenerate*). | Jika kunci bocor dan reseller ingin menghentikan akses segera, mereka terpaksa membuat kunci baru + mengisi ulang IP whitelist/webhook. | **Tinggi** |
| 2 | Tidak ada kolom `revoked_at` / status kredensial di `api_credentials`. | Tidak bisa membedakan "belum pernah dibuat", "aktif", dan "dicabut". | **Tinggi** |
| 3 | `api.key_issued` hanya dicatat oleh listener `SecurityEvents::response()` saat HTTP `200` pada path `integrasi`. | Jika di masa depan status menjadi `302` atau kunci diterbitkan/dicabut dari CLI/admin, event terlewat; belum ada entri `audit_logs` untuk penerbitan/pencabutan kunci. | **Sedang** |
| 4 | Tidak ada **tombol salin (copy)** di alert sekali-tampil `key` & `secret`. | Reseller rawan salah blok saat menyalin key/secret panjang di mobile. | **Sedang** |
| 5 | `POST /integrasi` memakai `throttle:5,1` tanpa nama prefix limiter. | Berbagi kuota `user_id` dengan `POST /deposit` dan `POST /testimoni` (temuan M1). | **Sedang** |
| 6 | Log API & webhook di `api/credentials.blade.php:124,139` tampil **UTC mentah** (bukan WIB), kartu sandbox tidak mencantumkan **`TEST-TIMEOUT`**, dan `<x-app-layout panel>` memakai prop `panel` tak terpakai. | Membingungkan reseller saat mencocokkan waktu insiden dan menguji skenario timeout. | **Rendah** |
| 7 | `AuthenticateH2h` selalu memuat `api_key_hash` lalu menolak akun `frozen` / unverified, tetapi belum ada pengecekan `revoked_at`. | Wajib ditambah bersamaan dengan migration. | **Tinggi** |
| 8 | Tidak ada tampilan `last_used_at` / `revoked_at` pada kartu kredensial. | Reseller tidak bisa melihat apakah kunci masih dipakai server mereka. | **Rendah** |
| 9 | Belum ada halaman daftar/filter log API penuh maupun fitur edit IP whitelist/webhook tanpa memutar secret *(catatan: pisahkan ke follow-up bila ingin menjaga cakupan M2-1 tetap ramping)*. | UX integrasi masih dasar. | **Opsional** |

---

## 4. Desain Database yang Diimplementasikan

### Migration Baru (Minimal & Backward-Compatible)

File aktual: `database/migrations/2026_12_20_000003_add_revocation_to_api_credentials.php`

```php
Schema::table('api_credentials', function (Blueprint $table) {
    $table->timestamp('revoked_at')->nullable()->after('last_used_at');
    $table->string('revoked_reason', 200)->nullable()->after('revoked_at');
});
```

**Catatan implementasi & verifikasi:**
- **Single source of truth:** `revoked_at === null` berarti **aktif**; `revoked_at !== null` berarti **dicabut**. Tidak menambah boolean `is_active` agar tidak berisiko konflik state.
- **Pertahankan `unique(['user_id', 'mode'])`:** Tidak memutus `MemberPanel::integration()` (`keyBy('mode')`), `WebhookService::credential()`, maupun `CredentialService::issue()` (`updateOrCreate`). Ketika reseller membuat ulang kunci setelah dicabut, `issue()` mereset `revoked_at = null`, `revoked_reason = null`, dan `last_used_at = null`, menghasilkan `api_key_hash` dan `secret` baru yang unik.
- **Row lama otomatis tetap aktif:** Semua baris `api_credentials` eksisting memiliki `revoked_at = NULL`, sehingga **nol downtime** dan **nol dampak** ke reseller aktif.
- **Status uji migrasi:** Lulus `up()`/`down()` pada database SQLite terisolasi dan tercatat `[1] Ran` saat diperiksa dengan `php artisan migrate:status` pada database MySQL lokal `sakustok_operasional` (Laragon). Belum diuji pada database MySQL/MariaDB staging atau produksi.
- **Opsi rotasi ganda (multi-key per mode):** *Tidak dikerjakan* pada M2-1 karena menuntut perubahan `unique(['user_id', 'mode'])`, `WebhookService::credential()`, dan `MemberPanel::integration()`. Simpan sebagai kandidat fase lanjutan bila kebutuhan *zero-downtime key rotation* muncul.

---

## 5. Implementasi Backend & Frontend Aktual (`49d2c85`)

### Backend
1. **Model (`app/Models/ApiCredential.php`):**
   - Menambahkan `'revoked_at' => 'datetime'` pada `casts()`.
   - Menambahkan helper `isRevoked(): bool` (`return $this->revoked_at !== null;`) dan `isActive(): bool` (`return ! $this->isRevoked();`).
   - `api_key_hash`, `api_key_prefix`, dan `secret` tetap di `$hidden`.
2. **Service (`app/Services/CredentialService.php`):**
   - `issue(User $user, string $mode, array $whitelist, ?string $webhookUrl, ?string $ip = null): array`: dibungkus `DB::transaction(..., 3)` dengan `lockForUpdate()`, mereset `revoked_at => null`, `revoked_reason => null`, dan `last_used_at => null`, lalu menulis langsung ke `audit_logs` (`action: 'api_credential.issued'`, `before` merekam status/waktu sebelumnya saat reissue, `after: ['mode', 'status' => 'active', 'revoked_at' => null]`) dan `security_events` (`event: 'api.key_issued'`) **tanpa** `AdminAudit::record()` dan **tanpa** `key`, `secret`, `api_key_hash`, `api_key_prefix`, `password`, signature HMAC, maupun URL webhook.
   - `revoke(User $user, string $mode, ?string $reason = null, ?string $ip = null): ApiCredential`:
     - Guard: **`$user->hasVerifiedEmail() && in_array($mode, ['production', 'sandbox'], true)`** (lempar `H2hException('13', ..., 403)` bila ditolak). **Tidak memblokir `$user->isFrozen()`** sesuai pengecualian keamanan yang disetujui; `issue()` tetap menolak `$user->isFrozen()`.
     - `DB::transaction(..., 3)`: `ApiCredential::where('user_id', $user->id)->where('mode', $mode)->lockForUpdate()->first()`.
     - Jika tidak ada → lempar `ModelNotFoundException` (menghasilkan **HTTP `404`** nyata pada route web).
     - Idempotent: jika sudah `isRevoked()`, tidak mengubah `revoked_at`/`revoked_reason` lama dan tidak membuat log duplikat.
     - Update `revoked_at = now()`, `revoked_reason = $cleanReason` (trim → `null` bila kosong) tanpa mengubah `last_used_at` maupun kolom kredensial lainnya.
     - Mencatat langsung ke `audit_logs` (`action: 'api_credential.revoked'`, `subject_type: 'api_credential'`, `subject_id: $credential->id`, `before`, `after`, `ip` — tanpa `key`, `secret`, `api_key_hash`, maupun `api_key_prefix`) dan `security_events` (`event: 'api.key_revoked'`, `user_id: $user->id`, `ip`, `http_status: 200`).
     - **`WebhookService` tidak diubah (Opsi A):** `WebhookService::credential()` tetap memakai query `(user_id, mode)` tanpa filter `revoked_at`.
3. **Request (`app/Http/Requests/RevokeCredentialRequest.php` — file baru):**
   - `authorize()` memastikan user login & terverifikasi (tanpa memblokir `frozen`).
   - `prepareForValidation()` mengikat `mode` strictly dari `$this->route('mode')` (mengabaikan `mode`/`user_id`/`credential_id` dari body).
   - Validasi `mode` (`Rule::in(['production', 'sandbox'])`), `password` (`required`, `current_password`), `reason` (`nullable`, `string`, `max:200`).
   - Error bag dipisah per mode: `revokeProduction` dan `revokeSandbox` agar modal yang gagal otomatis terbuka kembali tanpa mencampuri error form `POST /integrasi`.
4. **Controller (`app/Http/Controllers/Api/CredentialController.php`):**
   - `store()` meneruskan `$request->ip()` ke `$service->issue(...)` dan tetap mengembalikan HTTP `200` + `Cache-Control: no-store`.
   - `destroy(RevokeCredentialRequest $request, string $mode, CredentialService $service): RedirectResponse` memanggil `$service->revoke(...)` dan redirect ke `credentials.index` dengan flash `status` bahasa Indonesia (membedakan pencabutan baru vs sudah dicabut sebelumnya via `wasChanged('revoked_at')`) + `Cache-Control: no-store`.
5. **Middleware (`app/Http/Middleware/AuthenticateH2h.php:25`):**
   - Perubahan minimal 1 kondisi:
     ```php
     if (! $key || $key->isRevoked() || $key->user->isFrozen() || ! $key->user->hasVerifiedEmail()) {
         throw new H2hException('13', 'Akses API ditolak.', 401);
     }
     ```
   - Dicek langsung dari DB tanpa caching dan sebelum pembaruan `last_used_at` sehingga kunci yang dicabut selalu ditolak `HTTP 401`, `code: '13'` (`api_logs.user_id` tetap `null`).
6. **Routes (`routes/web.php:34-38`):**
   - `POST /integrasi` → `throttle:5,1,credentials-store`
   - `DELETE /integrasi/{mode}` (`credentials.destroy`, `->whereIn('mode', ['production', 'sandbox'])`) → `throttle:5,1,credentials-revoke`
7. **SecurityEvents (`app/Services/SecurityEvents.php`):**
   - Baris duplikat `api.key_issued` pada listener `RequestHandled` telah dihapus; seluruh listener event lainnya tidak diubah.

### Frontend (`resources/views/api/credentials.blade.php` & `resources/js/app.js`)
1. **Badge status & metadata kartu:**
   - Kartu terpisah `Sandbox` dan `Produksi` (dengan peringatan eksplisit `Perhatian Produksi:`) dan badge `Aktif`, `Dicabut`, atau `Belum dibuat`.
   - Menampilkan `api_key_prefix` ter-masking, `last_used_at` (`Belum pernah digunakan` atau WIB), `revoked_at` WIB + alasan bila dicabut, webhook URL, dan IP whitelist produksi.
   - Tombol utama berubah kontekstual: `Buat API key` vs `Buat ulang API key` (dengan aria-label `Buat API key Sandbox/Produksi` dan `Buat ulang API key Sandbox/Produksi`).
   - Saat akun `frozen`: menampilkan pemberitahuan read-only, menonaktifkan form issue/reissue, dan tetap mengaktifkan tombol/modal `Cabut API key` untuk kredensial aktif.
2. **Modal Cabut Akses (`<x-modal>`):**
   - Hanya tampil bila `$credential?->isActive()`; auto-reopen menggunakan `:show="$revokeBag->isNotEmpty()"` dengan error bag terpisah (`revokeSandbox` / `revokeProduction`).
   - Input `password` (`current_password`), `reason` opsional, tombol `Batal`, *loading state* via `Alpine.data('submitState')`, serta submit `DELETE /integrasi/{mode}` dengan `@csrf` + `@method('DELETE')`.
3. **Tombol Copy Patuh CSP:**
   - Komponen `Alpine.data('copyField')` di `resources/js/app.js` membaca teks dari `<dd x-ref="value">` (plaintext key/secret tidak pernah ditaruh di atribut `x-data`), memakai `navigator.clipboard.writeText` + fallback `<textarea>` sementara, feedback `Tersalin` / `Salin manual` dengan `aria-live="polite"`.
   - Tanpa inline `<script>`, `onclick=`, `localStorage`, `sessionStorage`, cookie, maupun `console.log`.
4. **Perapian Tambahan:**
   - Menambahkan `TEST-TIMEOUT` → `Koneksi terputus (tetap tertunda, bukan dicabut)` pada kartu info Sandbox.
   - Log API diformat ke WIB (`Asia/Jakarta`); baris konfirmasi pengiriman webhook mempertahankan timestamp **UTC** asli berdampingan dengan **WIB** agar kontrak `WebhookRaceTest` tetap terpenuhi.
   - Prop tak terpakai `panel` pada `<x-app-layout>` telah dihapus.

### Diagram Alur & Arsitektur Aktual M2-1 (`49d2c85`)

#### 1. Sequence Diagram — Issue API Key
```mermaid
sequenceDiagram
    participant R as "Reseller (Browser)"
    participant Req as CreateCredentialRequest
    participant C as "CredentialController::store"
    participant S as "CredentialService::issue"
    participant DB as "Database (api_credentials / audit_logs / security_events)"

    R->>Req: "POST /integrasi (throttle:5,1,credentials-store + CSRF)"
    Req->>Req: "Validasi current_password, mode, ip_whitelist, webhook_url"
    Req->>C: "Request tervalidasi"
    C->>S: "issue(user, mode, whitelist, webhookUrl, request.ip)"
    S->>S: "Tolak jika frozen, unverified, mode tidak valid, atau webhook non-HTTPS"
    S->>S: "Generate key (192-bit) & secret (256-bit)"
    S->>DB: "DB::transaction + lockForUpdate (user_id, mode)"
    S->>DB: "updateOrCreate: hash SHA-256, secret encrypted, reset revoked_at/reason/last_used_at"
    S->>DB: "INSERT audit_logs (api_credential.issued, tanpa rahasia/prefix)"
    S->>DB: "INSERT security_events (api.key_issued, user_id, ip, http_status=200)"
    S-->>C: "return {key, secret, mode}"
    C-->>R: "HTTP 200 (Cache-Control: no-store) — tampil sementara + tombol salin Alpine"
```

#### 2. Sequence Diagram — Revoke API Key & Webhook Opsi A
```mermaid
sequenceDiagram
    participant R as "Reseller (termasuk akun frozen)"
    participant Req as RevokeCredentialRequest
    participant C as "CredentialController::destroy"
    participant S as "CredentialService::revoke"
    participant DB as "Database (api_credentials / audit_logs / security_events)"
    participant H as "API Client H2H"
    participant A as AuthenticateH2h
    participant W as "WebhookService (Opsi A)"

    R->>Req: "DELETE /integrasi/{mode} (throttle:5,1,credentials-revoke + CSRF)"
    Req->>Req: "Cek verified (izinkan frozen), ikat mode dari route, validasi current_password & reason"
    Req->>C: "Request tervalidasi (error bag revokeSandbox / revokeProduction bila gagal)"
    C->>S: "revoke(user, mode, reason, request.ip)"
    S->>DB: "DB::transaction + lockForUpdate WHERE user_id & mode"
    alt Credential tidak ditemukan
        S-->>C: "ModelNotFoundException -> HTTP 404"
    else Sudah dicabut sebelumnya (idempotent)
        S-->>C: "Kembalikan record tanpa ubah timestamp & tanpa log duplikat"
    else Pencabutan pertama
        S->>DB: "UPDATE revoked_at = now(), revoked_reason (last_used_at tetap)"
        S->>DB: "INSERT audit_logs (api_credential.revoked, tanpa rahasia/prefix)"
        S->>DB: "INSERT security_events (api.key_revoked, user_id, ip, http_status=200)"
        S-->>C: "return ApiCredential"
    end
    C-->>R: "Redirect /integrasi (Cache-Control: no-store) + flash status"

    H->>A: "Request /api/v1/* memakai API key yang sudah dicabut"
    A->>DB: "SELECT api_credentials WHERE api_key_hash = sha256(X-API-Key)"
    A->>A: "$key->isRevoked() === true"
    A-->>H: "HTTP 401 code: 13 (last_used_at tidak diperbarui)"

    Note over W,DB: "Opsi A: transaksi pending yang diterima sebelum revoke tetap diproses"
    W->>DB: "credential(order): lookup (user_id, mode) tanpa filter revoked_at"
    W-->>R: "Kirim webhook status final dengan X-SakuStok-Event-Id & HMAC valid"
```

#### 3. Sequence Diagram — Reissue API Key Setelah Revoke
```mermaid
sequenceDiagram
    participant R as "Reseller (Aktif & Verified)"
    participant C as "CredentialController::store"
    participant S as "CredentialService::issue"
    participant DB as "Database (api_credentials / audit_logs / security_events)"
    participant A as AuthenticateH2h
    participant H as "API Client H2H"

    R->>C: "POST /integrasi (password, mode, ip_whitelist, webhook_url)"
    C->>S: "issue(user, mode, whitelist, webhookUrl, request.ip)"
    S->>DB: "DB::transaction + lockForUpdate (user_id, mode)"
    DB-->>S: "Record lama (status: revoked, revoked_at lama)"
    S->>DB: "updateOrCreate: hash & secret baru; reset revoked_at=null, revoked_reason=null, last_used_at=null"
    S->>DB: "INSERT audit_logs (before: revoked + revoked_at lama, after: active)"
    S->>DB: "INSERT security_events (api.key_issued)"
    C-->>R: "HTTP 200 (Cache-Control: no-store) — key & secret baru tampil 1x"

    H->>A: "Request memakai API key lama"
    A-->>H: "HTTP 401 code: 13 (hash lama sudah diganti)"
    H->>A: "Request memakai API key & secret baru"
    A-->>H: "Diteruskan ke H2hController (HTTP 200 bila valid)"
```

#### 4. Diagram Hubungan Komponen M2-1
```mermaid
flowchart LR
    UI["credentials.blade.php + resources/js/app.js"] -->|"POST /integrasi"| StoreReq["CreateCredentialRequest"]
    UI -->|"DELETE /integrasi/{mode}"| RevokeReq["RevokeCredentialRequest"]
    StoreReq --> Ctrl["CredentialController"]
    RevokeReq --> Ctrl
    Ctrl -->|"issue() / revoke()"| Svc["CredentialService"]
    Svc -->|"updateOrCreate / lockForUpdate"| Model["ApiCredential (api_credentials)"]
    Svc -->|"INSERT atomik"| Audit["audit_logs"]
    Svc -->|"INSERT atomik"| Sec["security_events"]

    H2H["API Client H2H"] -->|"/api/v1/*"| Auth["AuthenticateH2h"]
    Auth -->|"lookup api_key_hash + isRevoked()"| Model
    Auth -->|"INSERT metadata"| ApiLogs["api_logs"]
    Auth -->|"lolos autentikasi"| H2hCtrl["H2hController"]

    Webhook["WebhookService (Opsi A - 0 diff)"] -->|"lookup (user_id, mode)"| Model
```

---

## 6. Security Considerations

1. **Pencegahan IDOR / Cross-tenant Revocation:** Lookup wajib kombinasi `user_id = Auth::id()` dan `mode ∈ {production, sandbox}`, tanpa menerima `api_credential.id` dari klien.
2. **Step-up Auth (Password Confirmation):** Pencabutan kunci wajib `current_password` agar sesi browser yang dibajak sebentar tidak bisa mematikan toko produksi tanpa sandi.
3. **Kebijakan Webhook Saat Key Dicabut — Opsi A (DISETUJUI):**
   - `revoked_at` memblokir seluruh request masuk `/api/v1/*` seketika (`HTTP 401`, `code: '13'`).
   - `WebhookService::credential()` **tidak diubah**: transaksi `pending` yang sudah diterima sebelum pencabutan tetap diproses dan webhook tetap dikirim saat status final tersedia (mekanisme `claim_token`, retry, idempotency, dan race protection tetap utuh).
   - Jelaskan di modal konfirmasi pencabutan: *"Request API baru akan ditolak seketika (HTTP 401). Transaksi pending yang sudah diterima tetap diproses dan webhook tetap dikirim. Jika Anda mencurigai secret bocor, gunakan Buat ulang API key untuk memutar secret."*
4. **Tidak Ada Secret di Log & Cache:** `audit_logs`, `security_events`, dan `api_logs` tidak boleh memuat `key`, `secret`, atau `api_key_hash`. Response `/integrasi` tetap `Cache-Control: no-store`.
5. **Kepatuhan CSP & Anti-XSS:** `SecurityHeaders.php` (`script-src 'self' 'unsafe-eval' ...`) tetap utuh dan `SecurityHardeningTest::test_security_headers_and_csp_block_inline_scripts()` tetap lulus.
6. **Akun `frozen` (Pengecualian Keamanan — DISETUJUI):**
   - Akun `frozen` **tidak boleh** menerbitkan / membuat ulang API key (`POST /integrasi` → `403`, `code: '13'`).
   - Akun `frozen` **tidak boleh** memanggil API H2H (`/api/v1/*` → `401`, `code: '13'`).
   - Akun `frozen` **boleh mencabut** API key miliknya sendiri (`DELETE /integrasi/{mode}`) **hanya setelah verifikasi `current_password`** (dan email terverifikasi).
   - Akun `frozen` **tidak boleh** melakukan tindakan mutasi lainnya (order, deposit, testimoni, ekspor CSV/skrip, dsb.).
   - Di UI `/integrasi`, bila `auth()->user()->isFrozen()`, tetap tampilkan tombol **Cabut akses** untuk kunci yang masih aktif dan tampilkan pesan bahwa penerbitan kunci baru dinonaktifkan selama akun dibatasi.

---

## 7. Daftar File yang Diubah pada Commit `49d2c85` (15 File)

| File | Jenis Perubahan |
|---|---|
| `database/migrations/2026_12_20_000003_add_revocation_to_api_credentials.php` | **Baru** — tambah `revoked_at` & `revoked_reason` nullable |
| `app/Models/ApiCredential.php` | Cast `revoked_at`, helper `isRevoked()` / `isActive()` |
| `app/Services/CredentialService.php` | Transaksi + reset `revoked_at`/`revoked_reason`/`last_used_at` di `issue()`, tambah `revoke()`, audit trail `audit_logs` + `security_events` tanpa `api_key_prefix`/rahasia |
| `app/Services/SecurityEvents.php` | Hapus cabang duplikat `api.key_issued` |
| `app/Http/Requests/RevokeCredentialRequest.php` | **Baru** — validasi `mode` dari route, `current_password`, `reason` opsional, error bag `revokeProduction`/`revokeSandbox` |
| `app/Http/Controllers/Api/CredentialController.php` | Teruskan IP di `store()`, tambah `destroy()` |
| `app/Http/Middleware/AuthenticateH2h.php` | Tambah cek `$key->isRevoked()` (1 baris) |
| `routes/web.php` | Tambah `DELETE /integrasi/{mode}` + limiter `credentials-store` & `credentials-revoke` |
| `resources/js/app.js` | Tambah komponen Alpine `copyField` (`x-ref="value"`) & `submitState` patuh CSP |
| `resources/views/api/credentials.blade.php` | Badge status, peringatan Produksi, modal revoke per mode, tombol copy, metadata WIB + UTC webhook, `TEST-TIMEOUT`, notice akun `frozen`, hapus prop `panel` |
| `tests/Feature/ApiCredentialRevocationTest.php` | **Baru** — uji model, serialization, constraint unik, dan migrasi `up()`/`down()` |
| `tests/Feature/ApiKeyRevocationFlowTest.php` | **Baru** — uji seluruh alur revoke, IDOR, akun `frozen`, dan limiter revoke |
| `tests/Feature/H2hRevokedKeyAuthTest.php` | **Baru** — uji penolakan instan `401 code: '13'`, regresi H2H, dan regresi webhook **Opsi A** |
| `tests/Feature/ApiKeyAuditAndRateLimitTest.php` | **Baru** — uji audit atomik, rollback, reissue, kerahasiaan log, dan limiter `credentials-store` |
| `tests/Feature/ApiKeyManagementUiTest.php` | **Baru** — uji UI `/integrasi`, modal/error bag, WIB, `TEST-TIMEOUT`, dan kepatuhan CSP |

*(Opsi A: `app/Services/WebhookService.php` memiliki **0 diff**. Dokumentasi PR M2-1 terdiri dari `docs/M2_1_API_KEY_MANAGEMENT_PRD.md` dan dokumen desain ini.)*

---

## 8. Acceptance Criteria

1. Tabel `api_credentials` memiliki kolom nullable `revoked_at` dan `revoked_reason` tanpa menghapus/mengubah baris eksisting (`up()`/`down()` simetris).
2. Reseller terverifikasi dan aktif dapat mencabut API key `sandbox` maupun `production` dengan konfirmasi kata sandi; status berubah menjadi **Dicabut** dan `revoked_at` terisi.
3. Request H2H memakai API key yang baru dicabut **langsung ditolak** HTTP `401`, `code: '13'`, tanpa memperbarui `last_used_at`.
4. Reseller A **tidak dapat** mencabut API key milik Reseller B maupun mode selain `sandbox`/`production`.
5. Pencabutan dan penerbitan kunci tercatat di `audit_logs` dan `security_events` tanpa membocorkan plaintext `key`, `secret`, atau `api_key_hash`.
6. Reseller dapat menerbitkan kembali kunci baru pada mode yang sudah dicabut, dan kunci baru langsung aktif (`revoked_at = null`) sementara kunci lama tetap ditolak.
7. Tombol copy `key` dan `secret` berjalan tanpa inline `<script>` / `onclick=`, patuh CSP, dan lolos `SecurityHardeningTest`.
8. **Opsi A Webhook:** Transaksi `pending` yang sudah diterima sebelum pencabutan tetap diproses dan webhook status final tetap dikirim tanpa mengubah mekanisme claim, retry, idempotency, atau race protection `WebhookService` (dibuktikan regression test).
9. **Pengecualian Akun `frozen`:** Akun `frozen` tetap tidak dapat menerbitkan API key, memanggil API H2H, atau melakukan mutasi lain, tetapi **dapat mencabut API key miliknya sendiri** setelah verifikasi `current_password` (tercatat di `audit_logs` dan `security_events`).
10. `TEST-TIMEOUT`, `last_used_at`/`revoked_at`, dan log API tampil dalam **WIB** di `/integrasi` (konfirmasi webhook mempertahankan **UTC** berdampingan dengan **WIB**).
11. Tidak ada regresi pada suite penuh (**289 tests, 2.787 assertions** lulus pada SQLite `:memory:`, termasuk `H2hTest`, `ClientCatalogTest`, `MemberFlowTest`, `WebhookRaceTest`, `SecurityHardeningTest`, `ProfileTest`, dan `CatalogSyncTest`).

---

## 9. Test Scenarios

1. **Revoke produksi & penolakan instan:** Buat kunci → `GET /api/v1/balance` 200 → `DELETE /integrasi/production` dengan sandi benar → `GET /api/v1/balance` 401 `code: '13'` dan `last_used_at` tidak berubah.
2. **Revoke sandbox tidak memengaruhi produksi:** Cabut `sandbox` → `sandbox` ditolak 401, `production` tetap 200 (dan sebaliknya).
3. **Sandi salah / tanpa sandi ditolak:** `DELETE /integrasi/production` tanpa/salah password → error validasi, kunci tetap aktif.
4. **Idempotency revoke ganda:** Cabut dua kali → `revoked_at` awal tidak berubah dan tidak ada entri `audit_logs` ganda.
5. **Mode tidak valid:** `DELETE /integrasi/invalid` → HTTP 404.
6. **Isolasi lintas pengguna:** Reseller A mencabut `production` saat hanya B yang punya kunci → tidak memengaruhi kunci B (404 / error aman).
7. **Akun `frozen` & belum verifikasi email:**
   - Akun `frozen` **ditolak** pada `POST /integrasi` (`403` / error `h2h`), `/api/v1/*` (`401 code: '13'`), `POST /order`, `POST /deposit`, `POST /testimoni`, `/integrasi/produk.csv`, dan `/integrasi/sinkron-katalog`.
   - Akun `frozen` **berhasil** mencabut API key miliknya sendiri via `DELETE /integrasi/{mode}` **dengan `current_password` benar** (gagal bila sandi salah), tercatat di `audit_logs` & `security_events`, dan kunci langsung ditolak `401 code: '13'`.
   - Akun belum verifikasi email tetap ditolak pada `POST /integrasi` maupun `DELETE /integrasi/{mode}`.
8. **Audit & kerahasiaan log:** Pastikan `audit_logs` (`api_credential.issued`, `api_credential.revoked`) dan `security_events` (`api.key_issued`, `api.key_revoked`) tercatat tanpa string plaintext `key`, `secret`, atau `api_key_hash`.
9. **Re-issue setelah revoke:** Terbitkan kunci baru pada mode yang sudah dicabut → `revoked_at` kembali `null`, kunci baru HTTP 200, kunci lama tetap HTTP 401 `code: '13'`.
10. **Regression test Opsi A `WebhookService`:** Buat transaksi `pending` (dengan `webhook_url` terkonfigurasi) → cabut API key `production` → request API baru dengan key tersebut ditolak HTTP `401` `code: '13'` → selesaikan transaksi `pending` ke status final → pastikan webhook tetap dijadwalkan dan terkirim dengan `X-SakuStok-Event-Id` & signature valid.
11. **CSP & UI `/integrasi`:** Tidak ada inline `<script>` / `on*=`; `TEST-TIMEOUT` dan label `Dicabut` tampil; timestamp log dalam WIB; `Cache-Control: no-store` tetap ada.
12. **Throttle terpisah:** `POST /integrasi` dan `DELETE /integrasi/{mode}` tidak saling menghabiskan kuota `POST /deposit` atau `POST /testimoni`.
13. **Penghapusan akun tetap terlindungi:** User yang pernah punya API key (walau sudah dicabut) tetap tidak bisa menghapus akun mandiri (`ProfileTest`).

---

## 10. Risiko Kompatibilitas dengan API H2H yang Sudah Digunakan Reseller

| Risiko | Tingkat | Mitigasi |
|---|---|---|
| **Header, URL, signature, dan payload berubah** | **Nol** | M2-1 **tidak mengubah** endpoint `/api/v1/*`, format `X-API-Key` / `X-Timestamp` / `X-Signature`, kode respons (`00`, `10`–`13`, `29`, dll.), format JSON, maupun `ETag` `GET /api/v1/products`. |
| **Kunci aktif milik reseller eksisting mendadak gagal setelah migrasi** | **Rendah** | Kolom `revoked_at` bersifat `nullable` dengan default `NULL`; semua kunci lama otomatis tetap aktif tanpa migrasi data. |
| **Reseller tidak sadar mencabut kunci produksi saat integrasi toko masih live** | **Sedang** | Wajibkan modal konfirmasi eksplisit + input `current_password` + teks peringatan jelas bahwa seluruh panggilan toko eksternal akan berhenti seketika (`HTTP 401 code: 13`). |
| **Transaksi `pending` kehilangan webhook saat kunci dicabut** | **Sedang** | Dimitigasi dengan soft revocation (`revoked_at`) + **Opsi A** (`WebhookService::credential()` tidak diubah), disertai regression test khusus. |
| **Konflik dengan `ProfileTest` / `MemberFlowTest` lama** | **Rendah** | Pertahankan `POST /integrasi` tetap mengembalikan HTTP `200` dengan `issued` sekali tampil + `no-store` serta biarkan baris `api_credentials` tetap ada agar blokir hapus akun di `ProfileController` tetap bekerja. |
| **Kompatibilitas `resources/client/sakustok-sync.php`** | **Nol** | Skrip klien tidak memanggil endpoint manajemen kunci dan format `GET /api/v1/products` tidak berubah. |
