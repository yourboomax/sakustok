# Laporan Remediasi Keamanan Final — SakuStok P0-2

- **Tanggal:** 2026-12-21
- **Repository:** `D:\sakustok\sakustok`
- **Branch:** `feat/ariq/p0-2-deployment-hardening`
- **Baseline:** `77af1c42ed920822268ad7641cd3003740ff21b3` (PR #60)
- **Acuan review:** `docs/P0-2_SECOND_INDEPENDENT_REVIEW.md` *(tidak diubah)*
- **Review pertama:** `docs/P0-2_INDEPENDENT_REVIEW.md` *(tidak diubah)*
- **Status Git:** belum di-commit, belum di-push, belum dibuat PR, belum di-deploy.

---

## 1. Ringkasan Status Temuan (`SR-1` sampai `SR-10`)

| ID | Severity | Status | File Utama | Status Pengujian |
| --- | --- | --- | --- | --- |
| **SR-1** | Medium | **FIXED** | `deploy/check-ci-runs.py`, `.github/workflows/deploy.yml` | **PASS** (24/24 unit test `check-ci-runs.py`, mencakup 125 run 2 halaman, `total_count` mismatch, `total_count` shift, page-2 error, list kosong, missing `total_count`, ambiguitas lintas halaman). |
| **SR-2** | Medium | **FIXED** | `deploy/authorize-deploy.sh` | **PASS (uji scratch)** untuk `grep rc=0` (pelestarian kunci lain), `grep rc=1` (tanpa marker), dan `authorized_keys` berupa direktori; **NOT RUN (Windows)** untuk `chmod 000`, `chmod 500` temp failure, dan cek `/usr/bin/flock` penuh (berjalan di Ubuntu CI Bagian 2C). |
| **SR-3** | Medium | **FIXED** | `deploy/authorize-deploy.sh` | **PASS (uji scratch)**: `nul_byte`, `embedded_lf`, `two_lines`, `cr_byte`, `option_prefix`, `extra_garbage`, `empty_b64`, `raw_lf_b64`, `invalid_b64` seluruhnya ditolak sebelum menyentuh `~/.ssh`; **NOT RUN (Windows)** untuk Bagian 2C penuh dengan `/usr/bin/flock`. |
| **SR-4** | Medium | **NOT RUN (Windows)** | `deploy/test-release.sh` (Bagian 2C & Bagian 3) | Wajib **PASS** di Ubuntu CI (`Tes SakuStok` PHP 8.2 & 8.4). |
| **SR-5** | Low | **FIXED** | `deploy/test-release.sh` (Bagian 3) | **NOT RUN (Windows)** — uji non-inheritance FD + pembuktian `flock -n` gagal (induk tetap memegang lock eksklusif) siap di Ubuntu CI. |
| **SR-6** | Low | **FIXED** | `deploy/test-release.sh` (Bagian 3) | **NOT RUN (Windows)** — uji `arsip berbeda` kini mandiri (`fresh_home berbeda`), tidak bergantung pada `fd-check`. |
| **SR-7** | Low | **FIXED** | `deploy/verify-host-fingerprint.sh`, `.github/workflows/deploy.yml`, `deploy/test-release.sh` | **PASS** (sumber validasi tunggal dipakai langsung oleh `deploy.yml` dan `test-release.sh`). |
| **SR-8** | Low | **FIXED** | `deploy/validate-archive.sh:104-109` | **PASS** (`preg_match("/^[0-7]+$/", $sizeRaw)` kini dijalankan sebelum `octdec($sizeRaw)`; 102/102 kasus validator **PASS**). |
| **SR-9** | Low | **FIXED** | `deploy/verify-host-fingerprint.sh` | **PASS** (`known_hosts` multi-baris dengan kunci tak dipin ditolak). |
| **SR-10** | Low | **FIXED** | `deploy/test-release.sh`, laporan ini | Penomoran bagian diseragamkan: **Bagian 1** (determinisme), **Bagian 2** (validator), **Bagian 2B** (CI gate & fingerprint), **Bagian 2C** (`authorize-deploy.sh`), **Bagian 3** (`release-command.sh`). |

---

## 2. Detail Perbaikan Utama

### SR-1 — Pagination & Verifikasi `total_count` CI API
- `.github/workflows/deploy.yml` memakai `gh api --paginate --slurp` agar seluruh halaman run diambil dan kegagalan halaman mana pun langsung menghentikan deploy (`set -eu`).
- `deploy/check-ci-runs.py` mendukung respons satu halaman maupun daftar halaman hasil `--slurp`, mewajibkan `total_count` valid & konsisten di seluruh halaman, memastikan `len(all_runs) == total_count`, menolak halaman kosong/error/parsial, serta mempertahankan pemeriksaan SHA, branch `main`, event `push`, deteksi ambiguitas `(id, run_attempt)` lintas halaman, dan pemilihan deterministik.

### SR-2 — Integritas `authorized_keys` & Penggantian Atomik
- `deploy/authorize-deploy.sh` menghapus `|| true` pada `grep -v` dan membedakan exit code secara eksplisit: `0` (baris lain dipertahankan), `1` (tidak ada baris tersisa), `>= 2` (error I/O → berhenti tanpa menyentuh `authorized_keys`).
- Memvalidasi `[ -f "$KEYS" ] && [ ! -L "$KEYS" ] && [ -r "$KEYS" ]`, membuat file sementara dengan `mktemp "$HOME_DIR/.ssh/authorized_keys.XXXXXX"` pada direktori/filesystem yang sama, mengatur `chmod 600 "$TEMP"` sebelum `mv -f "$TEMP" "$KEYS"`, serta membersihkan file sementara bila gagal.

### SR-3 — Validasi Byte-Level Kunci Publik SSH (Anti NUL/CR/LF)
- `deploy/authorize-deploy.sh` mengubah `PUBKEY_B64="${1-}"` agar input kosong ditolak konsisten (`Ditolak: Kunci publik base64 kosong`), menolak CR/LF/karakter non-base64 sebelum decode, mendecode ke file sementara (`RAW_KEY`), menolak byte **NUL (`\x00`)** dan **CR (`\r`)** via `tr` + `cmp -s`, menolak >1 baris dan LF tersemat (`od -An -tx1`), serta memvalidasi regex `ssh-ed25519` langsung terhadap file `CLEAN_KEY` **tanpa command substitution** sebelum menyentuh `~/.ssh`.

### SR-5 sampai SR-10
- **SR-5:** Bagian 3 `deploy/test-release.sh` menguji `/proc/self/fd/*` tidak bocor **sekaligus** `flock -n` gagal di dalam fake `backup-database.php` dan `remote-release.sh` (membuktikan induk tetap memegang lock eksklusif).
- **SR-6:** Uji konflik `arsip berbeda` di Bagian 3 menyiapkan `fresh_home berbeda` sendiri sehingga sepenuhnya independen.
- **SR-7 & SR-9:** Menambahkan `deploy/verify-host-fingerprint.sh` sebagai satu sumber kebenaran validasi format `SHA256:`/`MD5:` dan penolakan `known_hosts` multi-baris yang memuat kunci tak dipin.
- **SR-8:** Memindahkan `preg_match("/^[0-7]+$/", $sizeRaw)` sebelum `octdec($sizeRaw)` di `deploy/validate-archive.sh`.
- **SR-10:** Menyeragamkan penomoran bagian di header `deploy/test-release.sh` dan dokumentasi.

---

## 3. Hasil Seluruh Pengujian & Validasi

| Pemeriksaan | Status | Bukti / Catatan |
| --- | --- | --- |
| `bash -n` (7 skrip shell) | **PASS** | `build-release.sh`, `validate-archive.sh`, `release-command.sh`, `authorize-deploy.sh`, `remote-release.sh`, `verify-host-fingerprint.sh`, `test-release.sh`. |
| `python -m py_compile` (`deploy/check-ci-runs.py`) | **PASS** | `PY_COMPILE_OK` (file `.pyc` ditulis di `%TEMP%`, tanpa meninggalkan `__pycache__`). |
| Validasi YAML (`.github/workflows/deploy.yml`, `tests.yml`) | **PASS** | `YAML_OK: 2`. |
| `git diff --check` | **PASS** | Exit `0`. |
| `deploy/test-release.sh` Bagian 1 (determinisme, `SOURCE_DATE_EPOCH`, urutan terbalik, ekstraksi tanpa `-i`, EOF, `0/0`, `artisan 0755`, validasi arsip nyata) | **PASS** | Exit `0` (`Semua uji deploy lolos`). |
| `deploy/test-release.sh` Bagian 2 (`validate-archive.sh`) | **PASS** | **102/102** kasus negatif & envelope/EOF/izin rusak ditolak. |
| `deploy/test-release.sh` Bagian 2B (`check-ci-runs.py` & `verify-host-fingerprint.sh`) | **PASS** | **24/24** kasus CI gate + **5/5** kasus `verify-host-fingerprint.sh` lulus. |
| Uji *scratch* SR-2/SR-3 `deploy/authorize-deploy.sh` | **PASS** | `SR2_SR3_SCRATCH_ALL_PASS` (pelestarian kunci lain, trailing LF, NUL, LF tersemat, 2 baris, CR, opsi, extra garbage, kosong, raw LF base64, invalid base64, `authorized_keys` direktori). |
| `deploy/test-release.sh` Bagian 2C (`authorize-deploy.sh` penuh + `chmod 000`/`500` + symlink L-5) | **NOT RUN (Windows)** | Dilewati karena `/usr/bin/flock` tidak tersedia di Windows MSYS2; berjalan di Ubuntu CI (PHP 8.2 & 8.4). |
| `deploy/test-release.sh` Bagian 3 (`release-command.sh` end-to-end, FD lock + parent `flock` SR-5, konflik mandiri SR-6, L-6) | **NOT RUN (Windows)** | Dilewati karena `install -m` & `flock` POSIX di Windows MSYS2; berjalan di Ubuntu CI (PHP 8.2 & 8.4). |
| `php artisan test` | **PASS** | **`498 passed, 4 skipped (5.025 assertions)`**, durasi `162.74s`. |

---

## 4. Risiko yang Tersisa

1. **Verifikasi Linux CI wajib sebelum merge:** Bagian 2C (`authorize-deploy.sh` penuh termasuk `chmod 000`/`500`, symlink L-5, `/usr/bin/flock`) dan Bagian 3 (`release-command.sh`, FD lock + parent `flock` SR-5, konflik mandiri SR-6, exit assertion L-6) harus **PASS** di GitHub Actions `Tes SakuStok` (PHP 8.2 & 8.4).
2. **Pra-pemasangan file di server produksi:** pastikan `deploy/validate-archive.sh`, `deploy/release-command.sh`, `deploy/remote-release.sh`, `deploy/authorize-deploy.sh`, dan `deploy/verify-host-fingerprint.sh` (bila dipakai di server; saat ini dipakai di CI) sudah tersinkron di server sebelum deploy otomatis pertama memakai `release-command.sh` baru.
3. **Konfigurasi GitHub Environment `production`:** verifikasi *deployment branch policy* hanya mengizinkan `main` (dan *required reviewers* bila tersedia).
4. **Di luar cakupan P0-2 (P1-10):** *atomic deployment* (pembersihan file terhapus), *rollback* otomatis, dan peningkatan `deploy/backup-database.php` (validasi integritas dump, retensi, stderr tersanitasi, cek `$CURRENT = "$SHA"` sebelum dump).
