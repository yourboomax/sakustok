# Laporan Implementasi — SakuStok P0-2 Deployment Hardening

- **Tanggal:** 2026-12-21
- **Branch kerja:** `feat/ariq/p0-2-deployment-hardening`
- **Baseline (`origin/main` / PR #60):** `77af1c42ed920822268ad7641cd3003740ff21b3`
- **Branch referensi P0-2A (tidak di-merge/rebase):** `feat/ariq/p0-2a-deterministic-archive` (`bd9220439b1fa74c675d6e2978991b4f0bf3c7af`)
- **Status Git:** belum di-commit, belum di-push, belum dibuat PR, belum di-deploy.

---

## 1. Ringkasan Tujuan

Membangun satu implementasi P0-2 Deployment Hardening yang:
- mempertahankan fitur baik dari PR #60 (`SOURCE_DATE_EPOCH`, `--out DIR`, `unset _GNU_SOURCE`, `PHP_BIN`, pesan `old_sum`/`new_sum`, integrasi `.github/workflows/tests.yml`, dokumentasi `deploy/RILIS-DAN-ROLLBACK.md`);
- memporting perbaikan keamanan *fail-closed* dari P0-2A (`deploy/validate-archive.sh`, builder satu arsip GNU tar utuh, hardening `release-command.sh`, cakupan kasus uji negatif);
- menutup seluruh temuan kritis hasil audit mendalam PR #60 tanpa memperluas cakupan ke *atomic deployment* atau *rollback* otomatis.

---

## 2. Daftar File Berubah

| Status | File | Perubahan Utama |
| --- | --- | --- |
| Modified | `deploy/build-release.sh` | Menghapus `cat build.tar >> $sha.tar`; membangun ulang satu arsip GNU tar utuh dari staging dengan metadata deterministik; mempertahankan `--out`, `SOURCE_DATE_EPOCH`, `unset _GNU_SOURCE`. |
| New | `deploy/validate-archive.sh` | Validator *fail-closed* untuk envelope, checksum, quoting/newline/CR, tipe file ketat, duplikasi entri, path traversal, dan allow-list file sensitif/runtime. |
| Modified | `deploy/release-command.sh` | Menambahkan `export PATH="/usr/bin:/bin"`, `export LC_ALL=C`, penolakan argumen CLI, delegasi penuh ke `validate-archive.sh`, lock terpisah `release-command.lock`, dan atomic write `$TARGET`; mempertahankan `PHP_BIN` dan pesan `old_sum`/`new_sum`. |
| Modified | `deploy/authorize-deploy.sh` | Menambahkan `deploy/validate-archive.sh` ke daftar file wajib, cek `/usr/bin/bash`, dan memakai `/usr/bin/bash` pada forced command. |
| Modified | `.github/workflows/deploy.yml` | Menambahkan langkah `Validasi arsip rilis (fail-closed)` menggunakan `deploy/validate-archive.sh` sebelum upload SSH (mencocokkan SHA hasil validasi dengan `HEAD`). |
| Modified | `deploy/remote-release.sh` | Perubahan minimal: cek eksistensi `storage/app/deployed-sha.txt` sebelum dibaca, serta verifikasi `public/build/manifest.json` ada, bukan symlink, dan tidak kosong setelah ekstraksi arsip. |
| Modified | `deploy/test-release.sh` | Suite tunggal terpadu: determinisme, `SOURCE_DATE_EPOCH`, urutan build terbalik, ekstraksi penuh `public/build` tanpa `tar -i`, verifikasi tidak ada blok EOF nol di tengah arsip, metadata (`0/0`, mtime commit, `artisan` `0755`), 73 kasus negatif *fail-closed*, integrasi `release-command.sh`, serta perbaikan deteksi `PYTHON_BIN`. |
| Modified | `deploy/RILIS-DAN-ROLLBACK.md` | Memperbaiki penomoran duplikat `2.`, menambahkan verifikasi manifest Vite, serta memperjelas batasan *rollback* (`tar -xf` tidak menghapus file lama, migrasi DB tidak dibatalkan otomatis, belum ada *atomic deployment*/*rollback* otomatis, pemeriksaan backup). |
| New | `docs/P0-2_DEPLOYMENT_HARDENING_REPORT.md` | Laporan hasil implementasi dan verifikasi ini. |

Empat dokumen lokal untracked tetap utuh dan tidak dimodifikasi:
- `docs/M1_PRODUCTION_DEPLOYMENT_READINESS.md`
- `docs/M1_PRODUCTION_DEPLOYMENT_RUNBOOK.md`
- `docs/M2_1_IMPLEMENTATION_READINESS.md`
- `docs/PRODUCTION_LAUNCH_READINESS_AUDIT.md`

---

## 3. Temuan Audit yang Berhasil Ditutup

1. **K-1 (Kritis) — `cat build.tar >> $sha.tar` memotong `public/build` secara senyap:**
   - **Perbaikan:** `deploy/build-release.sh` mengekstrak `git archive` ke staging, memvalidasi source & `public/build` (menolak symlink, file khusus, dan memastikan `public/build/manifest.json` regular file tidak kosong), menyalin `public/build`, menormalkan izin (`755`/`644`), lalu membungkus ulang menjadi **satu arsip GNU tar utuh** (`--format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX'`).
   - **Bukti:** tidak ada blok EOF nol di tengah arsip, dan ekstraksi standar (`tar -xf` tanpa `-i`) memuat `public/build/manifest.json` serta seluruh aset secara utuh.
2. **K-2 (Kritis) — Regex validator PR #60 meloloskan 44/60 kasus berbahaya:**
   - **Perbaikan:** `deploy/release-command.sh` mendelegasikan seluruh validasi ke `deploy/validate-archive.sh` yang bersifat *fail-closed* (cek envelope, checksum satu baris, batas 100 MB, quoting `literal` vs `escape`, `^[-d][rwxstST-]{9}$`, tolak kontrol/CR/LF/backslash, traversal, `./`, `//`, entri ganda, `.env` dan seluruh variannya kecuali root regular file `.env.example`, `.gitignore`/`.gitkeep` hanya regular file, private/SSH keys, credentials, SQL/SQLite/dump, log, runtime Laravel, `vendor/`, `node_modules/`, `public/hot`, `public/storage/`, `sakustok-backups/`, `.git/`).
   - **Bukti:** seluruh **73 kasus negatif** (63 kasus isi arsip + 10 kasus envelope/checksum/oversize) ditolak.
3. **Mayor — Format hybrid PAX + GNU tar:**
   - **Perbaikan:** seluruh inner `$sha.tar` dan wrapper `release.tar` dibangun ulang dengan `--format=gnu --owner=0 --group=0 --numeric-owner`.
4. **Mayor — Hardening forced-command & race condition SSH:**
   - **Perbaikan:** `release-command.sh` menetapkan `export PATH="/usr/bin:/bin"`, `export LC_ALL=C`, menolak argumen CLI, memakai `flock -w 30` pada `release-command.lock` terpisah (tidak melemahkan `schedule-run.lock` di `remote-release.sh`), serta menulis `$TARGET` secara atomik lewat berkas sementara + `mv`.
5. **Mayor — Tidak ada validasi arsip di CI deploy sebelum SSH & tidak ada cek manifest pasca-ekstraksi:**
   - **Perbaikan:** `.github/workflows/deploy.yml` menjalankan `deploy/validate-archive.sh` sebelum koneksi SSH; `deploy/remote-release.sh` memeriksa `storage/app/deployed-sha.txt` sebelum dibaca dan memverifikasi `public/build/manifest.json` pasca-ekstraksi.
6. **Mayor & Minor — Suite pengujian & dokumentasi rollback:**
   - **Perbaikan:** dikonsolidasikan ke satu skrip `deploy/test-release.sh` (terhubung ke `.github/workflows/tests.yml`), typo `mkdir -p "$work/evil"` dibersihkan, `PHP_BIN` diteruskan pada uji rerun, deteksi `PYTHON_BIN` melewati stub Windows Store `python3`, serta `deploy/RILIS-DAN-ROLLBACK.md` diperbaiki penomorannya dan meluruskan keterbatasan *rollback*.

---

## 4. Hasil Pengujian & Validasi

| # | Pemeriksaan | Status | Bukti / Catatan |
| --- | --- | --- | --- |
| 1 | `bash -n` pada 6 skrip shell berubah | **PASS** | `build-release.sh`, `validate-archive.sh`, `release-command.sh`, `authorize-deploy.sh`, `remote-release.sh`, `test-release.sh` seluruhnya `SYNTAX_OK`. |
| 2 | `bash deploy/test-release.sh` | **PASS** (sebagian platform-gated) | Bagian 1 & 2 **PASS** (`Semua uji deploy lolos`, exit `0`); Bagian 3 (`release-command.sh` end-to-end) **NOT RUN** di Windows MSYS2 (dilewati karena `install -m` & `flock` POSIX; berjalan di Linux CI). |
| 3 | `php artisan test` | **PASS** | **`498 passed, 4 skipped (5.025 assertions)`**, durasi `213.12s`. Dijalankan di luar sandbox Windows karena `is_readable('vendor/autoload.php')` mengembalikan `false` di dalam sandbox. Skip: `SellerComparisonTest` (1, perlu Chrome + build Vite), `TripayRaceTest` (1, MySQL InnoDB), `WalletRaceTest` (2, MySQL InnoDB). |
| 4 | `git diff --check` | **PASS** | Exit `0` (tanpa whitespace/conflict error). |
| 5 | Validasi YAML workflow | **PASS** | `.github/workflows/deploy.yml` dan `.github/workflows/tests.yml` valid (`YAML_OK: 2`). |
| 6 | Determinisme arsip | **PASS** | Dua build dengan mtime berbeda menghasilkan hash identik: inner `1a8f030d7fa28ead500e122ec6ef4cca94431fc0ac888dbbbff2402352491dc1`, wrapper `321b81f6976cbf37a50b8ee9091dd9f994810819ea325419d95ec66ec724b69f`, `SHA256SUMS` identik. Uji urutan pembuatan terbalik + `chmod 666` juga identik. `SOURCE_DATE_EPOCH=1700000000` diterapkan merata (`2023-11-14 22:13 UTC`). |
| 7 | Ekstraksi TAR dengan GNU tar tanpa `-i` | **PASS** | `tar -xf` standar berhasil tanpa flag `-i`; tidak ditemukan data setelah blok EOF nol pada verifikasi Python `tarfile`. |
| 8 | Keberadaan manifest Vite & seluruh aset `public/build` | **PASS** | `public/build/manifest.json` hadir dan tidak kosong; seluruh file aset `public/build` lolos perbandingan byte-for-byte (`cmp -s`). |
| 9 | Owner/group `0/0` | **PASS** | Seluruh entri inner `$sha.tar` dan wrapper `release.tar` ber-owner `0/0`. |
| 10 | Mtime deterministik | **PASS** | Seluruh entri memakai mtime commit (`2026-12-21 07:59 UTC`) dan mendukung override `SOURCE_DATE_EPOCH`. |
| 11 | Mode executable `artisan` | **PASS** | `artisan` tetap `-rwxr-xr-x` (`0755`). |
| 12 | 71+ kasus negatif validator | **PASS** | **73/73** kasus negatif & envelope rusak ditolak oleh `deploy/validate-archive.sh` (termasuk seluruh 71 kasus P0-2A + `carriage_return_in_name` + `duplicate_entry`). |
| 13 | Integrasi `release-command.sh` (paket valid, rerun identik, argumen CLI, konflik `old_sum`/`new_sum`) | **NOT RUN (Windows)** | Dilewati di Windows MSYS2 (`install -m` dan `flock` POSIX tidak didukung penuh). **Wajib diverifikasi hijau di GitHub Actions Linux (PHP 8.2 & 8.4) setelah push/PR.** |
| 14 | Bebas file sensitif dalam release archive nyata | **PASS** | Paket hasil `build-release.sh` untuk `HEAD` (`77af1c42ed920822268ad7641cd3003740ff21b3`) lolos `deploy/validate-archive.sh`. |

*(Catatan: `tests/deploy-archive-test.sh` dan `tests/Feature/ReleaseArchiveTest.php` sengaja tidak ditambahkan agar tidak menduplikasi `deploy/test-release.sh` yang sudah terintegrasi ke `.github/workflows/tests.yml`.)*

---

## 5. Risiko yang Masih Terbuka (Di Luar Cakupan P0-2)

1. **Integrasi `release-command.sh` belum tereksekusi di Linux:** Bagian 3 `deploy/test-release.sh` (termasuk `flock`, `install -m 600`, argumen CLI, paket sah, rerun identik, dan pesan `old_sum`/`new_sum`) baru akan terverifikasi saat berjalan di Ubuntu CI (PHP 8.2 & 8.4) atau Linux.
2. **Belum ada *atomic deployment* & pembersihan file lama:** `remote-release.sh` tetap mengekstrak langsung dengan `tar -xf` ke `~/sakustok`, sehingga file yang sudah dihapus di commit baru tidak otomatis terhapus dari direktori live.
3. **Belum ada *rollback* otomatis & kegagalan parsial:** jika `composer install`, `artisan migrate --force`, atau cache rebuild gagal di tengah proses, aplikasi bisa tertinggal dalam kondisi campuran hingga ditangani manual.
4. **Backup database (`deploy/backup-database.php`):**
   - belum diverifikasi kesegaran dan integritas penutup dump SQL (`-- Dump completed`);
   - stderr `mysqldump` belum dicatat tersanitasi ketika gagal;
   - tidak ada retensi/pembersihan otomatis untuk `~/sakustok-backups/*.sql`;
   - backup tetap dijalankan sebelum `remote-release.sh` mengecek apakah `$CURRENT = "$SHA"` (rerun no-op tetap membuat file dump baru).
5. **Pengujian race MySQL 8.4:** 3 test MySQL InnoDB ter-skip pada SQLite lokal (dijalankan oleh workflow CI `Audit saldo` di GitHub Actions).
6. **Sinkronisasi server produksi setelah merge:** pastikan administrator server menyalin skrip terbaru (`validate-archive.sh`, `release-command.sh`, `remote-release.sh`, `authorize-deploy.sh`) ke `~/sakustok/deploy/` sebelum deploy otomatis pertama memakai `validate-archive.sh`, karena `release-command.sh` bersifat *fail-closed* dan akan menolak deploy jika `validate-archive.sh` belum terpasang di server.

---

## 6. Remediasi Pasca Independent Review

Berdasarkan `docs/P0-2_INDEPENDENT_REVIEW.md` (keputusan `APPROVE WITH CONDITIONS`), seluruh temuan **H-1**, **M-2..M-6**, dan **L-1..L-6** telah diperbaiki dan didokumentasikan secara rinci di `docs/P0-2_SECURITY_REMEDIATION_REPORT.md`:

- **H-1 & M-6:** helper deterministik `deploy/check-ci-runs.py` dan pembaruan `.github/workflows/deploy.yml` agar `workflow_dispatch` dibatasi ke `refs/heads/main`, wajib lolos `Tes SakuStok` + `Audit saldo`, memilih run berdasarkan `(id, run_attempt)`, dan gagal bila ambigu/belum hijau (**16/16 PASS**).
- **M-2, M-3, M-4, L-1, L-2:** penguatan `deploy/validate-archive.sh` (kebijakan izin ketat tanpa `s`/`S`/`t`/`T`/`g+w`/`o+w`, pemindaian blok 512-byte anti data setelah EOF nol, perluasan pola `.env`, pemblokiran `.sqlite-wal`/`.sqlite-shm`/`authorized_keys`/`*~`/`.php`/`.map` di `public/build/`, segmen `/./`, dan awalan `-`) — **102/102 kasus negatif PASS**.
- **M-5 & L-5:** penguatan `deploy/authorize-deploy.sh` (tolak CR/LF/opsi/multi-baris pada SSH public key sebelum menulis `authorized_keys` + cek `[ ! -L ]` pada file wajib) — `AUTH_M5_ALL_PASS` pada uji *scratch copy*; Bagian 2C penuh menunggu Linux CI.
- **L-3:** validasi non-empty & format `DEPLOY_HOST_FINGERPRINT` (`SHA256:`/`MD5:`) serta pencocokan kolom eksak di `.github/workflows/deploy.yml` (**PASS**).
- **L-4 & L-6:** penutupan FD lock pada subshell proses anak di `deploy/release-command.sh` dan assertion exit code ketat pada `deploy/test-release.sh` (menunggu verifikasi Linux CI).

## 7. Remediasi Final Pasca Second Independent Review

Berdasarkan `docs/P0-2_SECOND_INDEPENDENT_REVIEW.md`, seluruh temuan **SR-1**, **SR-2**, **SR-3**, serta **SR-5..SR-10** telah diselesaikan dan didokumentasikan di `docs/P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md`:

- **SR-1:** `gh api --paginate --slurp` di `.github/workflows/deploy.yml` dan validasi `total_count` + multi-halaman di `deploy/check-ci-runs.py` (**24/24 PASS**).
- **SR-2 & SR-3:** penanganan exit code `grep -v` (`0`/`1`/`>=2`), penggantian atomik di filesystem sama, cek `[ -f && ! -L && -r ]`, serta penolakan byte NUL/CR/LF/multi-baris sebelum command substitution di `deploy/authorize-deploy.sh` (`SR2_SR3_SCRATCH_ALL_PASS`; Bagian 2C penuh menunggu Linux CI).
- **SR-5 & SR-6:** uji non-inheritance FD **sekaligus** pembuktian induk tetap memegang `flock` (`flock -n` gagal di anak) serta isolasi mandiri uji konflik `arsip berbeda` di Bagian 3 `deploy/test-release.sh` (menunggu Linux CI).
- **SR-7 & SR-9:** helper tunggal `deploy/verify-host-fingerprint.sh` (format `SHA256:`/`MD5:` dan penolakan `known_hosts` multi-baris tidak dipin; **5/5 PASS**).
- **SR-8 & SR-10:** urutan `preg_match` sebelum `octdec` di `deploy/validate-archive.sh` (**102/102 PASS**) dan penyeragaman penomoran Bagian 1/2/2B/2C/3.

## 8. Status Kesiapan

**`READY FOR PR & LINUX CI VERIFICATION`** (lokal, sebelum commit/push).

Hasil `php artisan test` terakhir setelah remediasi final: **`498 passed, 4 skipped (5.025 assertions)` (`162.74s`)**.

Langkah berikutnya yang disarankan (setelah persetujuan pengguna):
1. Review `git diff` dan `docs/P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md` di branch `feat/ariq/p0-2-deployment-hardening`.
2. Commit & push (mengecualikan 4 dokumen lokal untracked) dan buka PR ke `main`.
3. Pastikan GitHub Actions (`Tes SakuStok` PHP 8.2 & 8.4 — termasuk Bagian 2C dan Bagian 3 `deploy/test-release.sh` di Linux — serta `Audit saldo`) seluruhnya **PASS**.
4. Pastikan skrip deploy terbaru (`validate-archive.sh`, `release-command.sh`, `remote-release.sh`, `authorize-deploy.sh`) terpasang di server produksi sebelum mengandalkan `release-command.sh` baru.
