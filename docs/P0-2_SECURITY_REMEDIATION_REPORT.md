# Laporan Remediasi Keamanan — SakuStok P0-2 Deployment Hardening

- **Tanggal:** 2026-12-21
- **Repository:** `D:\sakustok\sakustok`
- **Branch:** `feat/ariq/p0-2-deployment-hardening`
- **Baseline:** `77af1c42ed920822268ad7641cd3003740ff21b3` (PR #60)
- **Acuan review:** `docs/P0-2_INDEPENDENT_REVIEW.md` *(tidak diubah)*
- **Status Git:** belum di-commit, belum di-push, belum dibuat PR, belum di-deploy.

---

## 1. Ringkasan Status Temuan (H-1 sampai L-6)

| ID | Severity | Status | File Utama | Bukti Pengujian |
| --- | --- | --- | --- | --- |
| **H-1** | High | **FIXED** (perlu verifikasi GitHub Actions) | `.github/workflows/deploy.yml`, `deploy/check-ci-runs.py` | Unit test `check-ci-runs.py` (16/16 **PASS**): `workflow_dispatch` non-`main`, `pull_request`, wrong SHA/branch, missing/in-progress/failed/cancelled CI semuanya ditolak. |
| **M-1** | Medium | **PENDING CI (NOT RUN di Windows)** | `deploy/test-release.sh` (Bagian 4) | Wajib hijau di Ubuntu CI (`Tes SakuStok` PHP 8.2 & 8.4) karena `install -m` & `flock` POSIX tidak tersedia penuh di Windows MSYS2 (WSL tidak terpasang). |
| **M-2** | Medium | **FIXED** | `deploy/validate-archive.sh:224,268` | **PASS**: `setuid`, `setgid`, `sticky`, `0777`, `0666`, `0664`, `0775`, envelope executable/setuid/world-writable seluruhnya ditolak; `artisan 0755` & `0644` diterima. |
| **M-3** | Medium | **FIXED** | `deploy/validate-archive.sh:31-189,212,248` | **PASS**: hidden `.env` archive & trailing garbage setelah EOF nol (inner maupun envelope) serta EOF terpotong (1 blok nol) seluruhnya ditolak; arsip nyata lulus GNU tar, Python `tarfile`, dan PHP `PharData`. |
| **M-4** | Medium | **FIXED** | `deploy/validate-archive.sh:312` | **PASS**: `config/prod.env.backup`, `config/.env.production.bak`, `database/.env.old`, `backup.env`, `prod.env`, `.env_backup`, `staging.env.save` ditolak; root `.env.example` & `config/env.php` diterima. |
| **M-5** | Medium | **FIXED** (perlu verifikasi ulang di Linux CI) | `deploy/authorize-deploy.sh:22-53` | **PASS (uji scratch MSYS2 tanpa cek `flock`)**: `AUTH_M5_ALL_PASS` (newline tersemat, dua baris, CR, injeksi opsi, newline mentah di base64, base64 rusak ditolak; kunci valid diterima). Bagian 2C penuh di `test-release.sh` **NOT RUN** di Windows karena MSYS2 tidak memiliki `/usr/bin/flock`. |
| **M-6** | Medium | **FIXED** | `deploy/check-ci-runs.py:67-84`, `.github/workflows/deploy.yml:83-112` | **PASS**: pemilihan deterministik `sort_by((id, run_attempt))`, deteksi ambiguitas `(id, run_attempt)` konflik, penolakan run gagal/dibatalkan/berjalan meski ada run lain ber-`run_attempt=1`. |
| **L-1** | Low | **FIXED** | `deploy/validate-archive.sh:320,324-328` | **PASS**: `.sqlite-wal`, `.sqlite-shm`, `authorized_keys`, `app.php~`, `public/build/shell.php`, `public/build/assets/app.js.map` ditolak. |
| **L-2** | Low | **FIXED** | `deploy/validate-archive.sh:282,286` | **PASS**: `app/./index.php`, `app/.`, `-rf`, `app/-evil.php` ditolak. |
| **L-3** | Low | **FIXED** | `.github/workflows/deploy.yml:136-148` | **PASS**: format `DEPLOY_HOST_FINGERPRINT` (`SHA256:`/`MD5:`) & non-empty divalidasi ketat + pencocokan kolom `$2` eksak via `awk`. |
| **L-4** | Low | **FIXED** (uji Linux **NOT RUN**) | `deploy/release-command.sh:61-62` | Subshell menutup FD lock sebelum `exec` ke `backup-database.php` & `remote-release.sh` sementara induk tetap memegang `flock`. Uji `/proc/self/fd` tersedia di `test-release.sh` Bagian 4 (Linux CI). |
| **L-5** | Low | **FIXED** (uji symlink Linux **NOT RUN**) | `deploy/authorize-deploy.sh:15-17` | Memeriksa `[ -f "$file" ] && [ ! -L "$file" ]` untuk seluruh 4 file deploy wajib + cek `/usr/bin/bash`, `/usr/bin/flock`, `/usr/bin/base64`. |
| **L-6** | Low | **FIXED** (uji Linux **NOT RUN**) | `deploy/test-release.sh:700-740` | Menghapus `|| true` buta pada `good.log`/`rerun.log`; memverifikasi exit code non-zero serta alasan berhenti spesifik (`backup-database.php`, bukan `Ditolak`/`GAGAL`/lock/IO). |

---

## 2. Detail Teknis per Perbaikan

### H-1 & M-6 — Gerbang CI Deterministik untuk `workflow_run` & `workflow_dispatch`
- **Root cause:** `deploy.yml` melewati langkah cek CI saat `workflow_dispatch`, tidak membatasi `github.ref == 'refs/heads/main'`, dan memilih workflow run dengan `max_by(.run_attempt)` (tidak deterministik saat dua run terpisah memiliki `run_attempt` sama).
- **Perbaikan:**
  - Menambahkan helper `deploy/check-ci-runs.py` (fail-closed) yang memvalidasi `SHA` (40-hex), `ref == refs/heads/main`, `event in (workflow_run, workflow_dispatch)`, keberadaan array `workflow_runs`, filter tepat `head_sha`/`head_branch=main`/`event=push`, deteksi ambiguitas `(id, run_attempt)`, serta pemilihan deterministik `(id, run_attempt)`.
  - Memperbarui `.github/workflows/deploy.yml`:
    - `workflow_dispatch` tetap tersedia tetapi dibatasi ke `refs/heads/main` dan **wajib** melewati `deploy/check-ci-runs.py` (gagal segera bila CI belum lengkap/hijau).
    - Menambahkan langkah `Tentukan SHA rilis dan pastikan sumber valid` dan `Verifikasi checkout sesuai SHA target`; memastikan `EXPECTED_SHA` sama dari checkout → build → validasi arsip → upload SSH.
    - `environment: production` dan `concurrency: deploy-production` tetap dipertahankan.

### M-2 — Kebijakan Izin TAR Eksplisit
- **Root cause:** Regex `^[-d][rwxstST-]{9}$` mengizinkan `setuid`/`setgid`/`sticky` serta `group-write`/`world-write`.
- **Perbaikan:**
  - Envelope (`deploy/validate-archive.sh:224`): `^-[r-][w-]-[r-]--[r-]--$` (hanya regular file non-executable tanpa `s`/`S`/`t`/`T`/`g+w`/`o+w`).
  - Inner (`deploy/validate-archive.sh:268`): `^[-d][r-][w-][x-][r-]-[x-][r-]-[x-]$` (mempertahankan `artisan 0755`, `0644`, `0755` dir, menolak `s`/`S`/`t`/`T`/`g+w`/`o+w`).
- **Bug ditemukan & diperbaiki saat pengujian:** regex envelope awal sempat salah hitung 9 karakter (`^-[r-][w-]-[r-]-[r-]-$`) dan langsung tertangkap oleh `bash deploy/test-release.sh`, lalu diperbaiki ke 10 karakter (`^-[r-][w-]-[r-]--[r-]--$`).

### M-3 — Deteksi Data Tersembunyi Setelah EOF TAR
- **Root cause:** `tar -tf` standar berhenti pada blok EOF nol pertama sehingga data/arsip yang ditempel setelah EOF tidak diperiksa.
- **Perbaikan:** Menambahkan fungsi `verify_tar_structure()` di `deploy/validate-archive.sh:31-189` (memakai `php`, fallback `python3`/`python`, fail-closed bila keduanya tidak ada) untuk memindai seluruh blok 512-byte pada envelope maupun arsip inner: memeriksa kelipatan 512-byte, checksum header, ukuran oktal (menolak base-256), minimal 2 blok nol EOF, serta **menolak byte non-nol apa pun setelah blok EOF nol pertama**.

### M-4, L-1, L-2 — Varian `.env`, File Sensitif Sekunder, dan Path Tidak Kanonis
- **Root cause:** Pola `lbase ~ /^\.env/ || lbase ~ /\.env$/` meloloskan `config/prod.env.backup`; ekstensi SQLite WAL/SHM, `authorized_keys`, backup `~`, `.php`/`.map` di `public/build/`, segmen `/./`, dan filename berawalan `-` belum ditolak.
- **Perbaikan (`deploy/validate-archive.sh`):**
  - `.env`: `lbase ~ /^\.env/ || lbase ~ /\.env($|\.)/` (root `.env.example` & `config/env.php` tetap diterima).
  - Tambahan blokir: `.sqlite-wal`, `.sqlite-shm`, `.sqlite3-wal`, `.sqlite3-shm`, `.db-wal`, `.db-shm`, `authorized_keys`/`authorized_keys2`, `*~`, serta `.php`/`.phtml`/`.phar`/`.map` di `public/build/`.
  - Catatan `vite.config.js`: tidak mengaktifkan `sourcemap` (`public/build` hanya berisi `manifest.json`, `.js`, `.css`), sehingga pemblokiran `.map` dan `.php` aman tanpa *false positive*.
  - Path: menolak komponen `.` di mana pun (`app/./index.php`, `app/.`) dan segmen berawalan `-` (`-rf`, `app/-evil.php`).

### M-5 & L-5 — Hardening `deploy/authorize-deploy.sh`
- **Root cause:** `case "$PUBKEY" in ssh-ed25519\ *)` tidak menolak CR/LF atau injeksi baris/opsi `authorized_keys`; cek file wajib tidak memakai `! -L`.
- **Perbaikan (`deploy/authorize-deploy.sh`):**
  - Menolak CR/LF/karakter non-base64 pada input `$PUBKEY_B64`.
  - Mendecode ke file sementara (`RAW_KEY`), menolak CR, menolak >1 baris, menolak LF tersemat (terdeteksi & diverifikasi lewat `od -An -tx1`).
  - Memvalidasi regex ketat `^ssh-ed25519 [A-Za-z0-9+/]{60,128}={0,2}( [A-Za-z0-9._@:-]+)?$` sebelum menyentuh `~/.ssh`.
  - Menambahkan `[ ! -L "$file" ]` pada keempat file wajib serta cek `/usr/bin/bash`, `/usr/bin/flock`, `/usr/bin/base64`.
- **Bug tes ditemukan & diperbaiki:** uji `newline_injection` di `deploy/test-release.sh` awalnya mengharapkan pesan `"tidak boleh lebih dari satu baris"` untuk input LF tersemat tanpa LF penutup (pesan aktual `"baris baru tersemat"`). Kini kedua kasus (LF tersemat dan 2 baris penuh) diuji terpisah dan keduanya **PASS**.

### L-3 — Validasi `DEPLOY_HOST_FINGERPRINT`
- **Perbaikan (`.github/workflows/deploy.yml:136-148`):** menolak nilai kosong, memvalidasi format `SHA256:`/`MD5:`, dan mencocokkan kolom `$2` eksak melalui `awk` alih-alih substring `grep -Fq`.

### L-4 — Non-Inheritance FD Lock
- **Perbaikan (`deploy/release-command.sh:61-62`):** menutup `${deploy_lock_fd}` di dalam subshell sebelum `exec` ke `backup-database.php` dan `remote-release.sh` sehingga kedua proses anak tidak mewarisi FD lock, sementara induk tetap memegang `flock` hingga selesai.

### L-6 — Assertion Exit Code Ketat di `deploy/test-release.sh`
- **Perbaikan (`deploy/test-release.sh:700-740`):** menghapus `|| true` buta pada uji `good.log`/`rerun.log`, menyimpan exit code aktual, serta memverifikasi alasan berhenti spesifik (`backup-database.php`, tanpa `GAGAL`/`Ditolak`).

---

## 3. Hasil Validasi & Pengujian

| Pengujian | Status | Bukti / Catatan |
| --- | --- | --- |
| `bash -n` (6 skrip shell) | **PASS** | Seluruhnya `SYNTAX_OK`. |
| `python -m py_compile deploy/check-ci-runs.py` | **PASS** | Exit `0`. |
| Validasi YAML (`.github/workflows/deploy.yml`, `tests.yml`) | **PASS** | `YAML_OK: 2`. |
| `git diff --check` | **PASS** | Exit `0`. |
| `deploy/test-release.sh` Bagian 1 (determinisme, `SOURCE_DATE_EPOCH`, urutan terbalik, ekstraksi tanpa `-i`, EOF, `0/0`, `artisan 0755`, validasi arsip nyata) | **PASS** | Inner `1a8f030d...`, wrapper `321b81f6...`, manifest & seluruh aset utuh. |
| `deploy/test-release.sh` Bagian 2 (`validate-archive.sh`) | **PASS** | **102/102** kasus negatif & envelope/EOF/izin rusak ditolak; positif valid (`.env.example`, `config/env.php`, `artisan 0755`) diterima. |
| `deploy/test-release.sh` Bagian 2B (`check-ci-runs.py` H-1/M-6 + fingerprint L-3) | **PASS** | **16/16** kasus CI gate lulus + validasi regex fingerprint lulus. |
| Cross-check pembaca arsip nyata (GNU tar, Python `tarfile`, PHP `PharData`) | **PASS** | Arsip hasil `build-release.sh` dibaca konsisten beserta seluruh aset `public/build` tanpa flag `-i`. |
| `authorize-deploy.sh` M-5 (uji *scratch copy* tanpa cek `/usr/bin/flock`) | **PASS** | `AUTH_M5_ALL_PASS` (2 valid + 6 kasus injeksi/rusak ditolak). |
| `deploy/test-release.sh` Bagian 2C penuh (`authorize-deploy.sh` + L-5 symlink) | **NOT RUN (Windows)** | `/usr/bin/flock` tidak tersedia di Windows MSYS2; berjalan penuh di Ubuntu CI. |
| `deploy/test-release.sh` Bagian 4 (`release-command.sh` end-to-end, L-4 FD lock, L-6 exit code) | **NOT RUN (Windows)** | `install -m` & `flock` POSIX tidak didukung penuh di Windows MSYS2 (WSL tidak terpasang); wajib hijau di Ubuntu CI (PHP 8.2 & 8.4). |
| `php artisan test` | **PASS** | **`498 passed, 4 skipped (5.025 assertions)`**, durasi `119.55s` (4 skip: 1 `SellerComparisonTest` Chrome+Vite, 1 `TripayRaceTest` MySQL InnoDB, 2 `WalletRaceTest` MySQL InnoDB). |

---

## 4. Risiko yang Masih Terbuka

1. **Verifikasi Linux CI wajib sebelum merge:** Bagian 2C (`authorize-deploy.sh` + symlink L-5) dan Bagian 4 (`release-command.sh`, `flock`, non-inheritance FD L-4, assertion L-6) pada `deploy/test-release.sh` belum dieksekusi di Linux karena keterbatasan host Windows tanpa WSL.
2. **Pra-pemasangan file di server produksi:** administrator wajib memasang `deploy/validate-archive.sh`, `deploy/release-command.sh`, `deploy/remote-release.sh`, dan `deploy/authorize-deploy.sh` terbaru di `~/sakustok/deploy/` sebelum deploy otomatis pertama memakai skrip baru.
3. **Konfigurasi GitHub Environment `production`:** tetap verifikasi di pengaturan GitHub bahwa *deployment branch policy* hanya mengizinkan `main` dan aktifkan *required reviewers* bila memungkinkan.
4. **Di luar cakupan P0-2 (untuk P1-10):** *atomic deployment* (file lama tertinggal pada `tar -xf`), *rollback* otomatis/penanganan gagal parsial, serta peningkatan `deploy/backup-database.php` (validasi penutup dump, retensi, stderr tersanitasi, cek `$CURRENT = "$SHA"` sebelum dump).
