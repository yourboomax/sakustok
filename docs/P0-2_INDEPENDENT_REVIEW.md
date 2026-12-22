# Independent Security Review — SakuStok P0-2 Deployment Hardening

- **Tanggal:** 2026-12-21
- **Repository:** `D:\sakustok\sakustok`
- **Branch yang direview:** `feat/ariq/p0-2-deployment-hardening`
- **Baseline:** `77af1c42ed920822268ad7641cd3003740ff21b3` (PR #60)
- **Lingkup:** Audit keamanan independen terhadap seluruh perubahan kode, skrip deploy, workflow CI, dan suite pengujian (read-only; tanpa commit/push/PR/deploy).
- **Keputusan:** **`APPROVE WITH CONDITIONS`**

---

## 1. Ringkasan Eksekutif

Implementasi P0-2 Deployment Hardening secara nyata menutup **dua temuan kritis** dari PR #60:
1. Menghilangkan bug `cat build.tar >> $sha.tar` yang sebelumnya memotong `public/build` secara senyap pada pembaca TAR standar (GNU tar, bsdtar, Python `tarfile`, PHP `PharData`).
2. Mengganti regex allow-list yang sebelumnya meloloskan 44/60 kasus berbahaya dengan validator *fail-closed* `deploy/validate-archive.sh` (seluruh 73 kasus negatif ditolak).

**Tidak ditemukan temuan `Critical`.** Namun pengujian adversarial *red-team* dan audit baris-demi-baris menemukan **1 temuan `High` (kondisi workflow pra-merge/ops), 6 temuan `Medium`, dan 6 temuan `Low`**. Selain itu, **Bagian 3 `deploy/test-release.sh` (integrasi `release-command.sh` end-to-end dengan `flock` dan `install -m 600`) belum dapat dijalankan di mesin Windows lokal karena tidak ada WSL/Linux**, sehingga **wajib lulus di GitHub Actions Linux (PHP 8.2 & 8.4) sebelum merge**.

---

## 2. Verifikasi Langsung per Area Audit

| Area | Status | Catatan Verifikasi |
| --- | --- | --- |
| `deploy/build-release.sh` | **Baik** | Rebuild satu arsip GNU tar utuh dari staging; `--format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX'`; `unset _GNU_SOURCE`; mempertahankan `--out` dan `SOURCE_DATE_EPOCH`; cek `! -L public/build`, `manifest.json` non-empty regular file, dan menolak symlink/file khusus di source maupun `public/build`. Tidak ada blok EOF nol di tengah arsip. |
| `deploy/validate-archive.sh` | **Baik dengan catatan** | Menolak traversal, absolute path, `./` awal, `//`, backslash, CR/LF/control chars, symlink, hardlink, FIFO, char/block device, duplicate entries, envelope rusak, >100 MB, dan 73 kasus negatif. Pengujian *red-team* menemukan beberapa celah *defense-in-depth* (lihat Temuan Medium/Low). |
| `deploy/release-command.sh` | **Baik dengan catatan** | `export PATH="/usr/bin:/bin"`, `export LC_ALL=C`, tolak argumen CLI, cek `SSH_ORIGINAL_COMMAND`, delegasi penuh ke `validate-archive.sh`, cek ulang SHA 40-hex & `! -L "$archive"`, `flock -w 30` pada `release-command.lock`, atomic write `mktemp` + `install -m 600` + `mv`, mempertahankan `PHP_BIN` dan pesan `old_sum`/`new_sum`. Belum diuji end-to-end di Linux. |
| `deploy/authorize-deploy.sh` | **Baik dengan catatan** | Mewajibkan `validate-archive.sh`, memverifikasi `/usr/bin/bash`, dan memakai `/usr/bin/bash` pada forced command. Perlu penolakan newline pada `$PUBKEY`. |
| `.github/workflows/deploy.yml` | **Perlu syarat** | Validasi `validate-archive.sh` berjalan sebelum setup kunci & upload SSH dan mencocokkan SHA dengan `HEAD`; fingerprint pinning & `concurrency` terjaga; tidak ada eksposur secret. Namun `workflow_dispatch` melewatkan cek CI/branch `main`, dan filter `jq` memiliki potensi *tie-break* tidak deterministik. |
| `deploy/remote-release.sh` | **Baik** | Perubahan minimal dan kompatibel penuh dengan `release-command.sh`: cek eksistensi `storage/app/deployed-sha.txt` dan cek `public/build/manifest.json` regular file non-kosong pasca-ekstraksi. `flock schedule-run.lock` tidak melemah. |
| `deploy/test-release.sh` | **Baik dengan catatan** | Menguji builder produksi (`deploy/build-release.sh`), ekstraksi tanpa `-i`, tidak ada blok EOF nol di tengah arsip, `SOURCE_DATE_EPOCH`, urutan terbalik, owner `0/0`, `artisan` `0755`, 73 kasus negatif (terverifikasi 63 `bad_cases` + 10 envelope/checksum/oversize), serta kode integrasi `release-command.sh` (skip di Windows MSYS2). |

---

## 3. Daftar Temuan

### Critical
*Tidak ada temuan `Critical`.*

---

### High

#### H-1. `workflow_dispatch` melewati gerbang CI (`Tes SakuStok` + `Audit saldo`) dan tidak membatasi branch `main`
- **File & baris:** `.github/workflows/deploy.yml:23-27`, `.github/workflows/deploy.yml:32-33`, `.github/workflows/deploy.yml:61-64`
- **Bukti teknis:**
  - Kondisi job `if: github.event_name == 'workflow_dispatch' || (...)` mengizinkan pemicu manual dari branch mana pun.
  - Langkah `Pastikan kedua workflow main sudah hijau` memiliki `if: github.event_name == 'workflow_run'`, sehingga dilewati seluruhnya saat `workflow_dispatch`.
- **Dampak:** Operator atau pihak dengan izin trigger workflow dapat memicu deploy kode dari branch non-`main` atau commit yang belum lulus `Tes SakuStok` / `Audit saldo` (kecuali diblokir aturan `environment: production` di pengaturan GitHub, yang tidak dapat diverifikasi dari repository).
- **Rekomendasi perbaikan:** Batasi `workflow_dispatch` agar hanya berjalan jika `github.ref == 'refs/heads/main'` (atau verifikasi status hijau kedua workflow CI untuk `github.sha` pada `workflow_dispatch` juga) dan pastikan GitHub Environment `production` mengaktifkan *deployment branch policy* khusus `main` serta *required reviewers*.

---

### Medium

#### M-1. Integrasi `release-command.sh` end-to-end belum terverifikasi di Linux
- **File & baris:** `deploy/test-release.sh:490-608`, `deploy/release-command.sh:38-55`
- **Bukti teknis:** Di Windows lokal, `deploy/test-release.sh` melewati Bagian 3 (`Msys`) karena keterbatasan `install -m` dan `flock` POSIX. Pemeriksaan WSL lokal menunjukkan WSL tidak terpasang (`wsl -l -v` exit `1`).
- **Dampak:** Jalur produksi kritis (penolakan argumen CLI, `flock -w 30`, `install -m 600` + `mv`, paket sah, rerun identik, serta pesan konflik `old_sum`/`new_sum`) belum pernah dieksekusi oleh skrip baru ini di Linux.
- **Rekomendasi perbaikan:** Jadikan kelulusan penuh Bagian 3 `deploy/test-release.sh` pada GitHub Actions Linux (`Tes SakuStok` PHP 8.2 & 8.4) sebagai **syarat wajib sebelum merge**.

#### M-2. `validate-archive.sh` mengizinkan bit izin `setuid`/`setgid`/`sticky` dan *world-writable* (`0777`)
- **File & baris:** `deploy/validate-archive.sh:56`, `deploy/validate-archive.sh:103`
- **Bukti teknis:** Regex `^[-d][rwxstST-]{9}$` menerima bit `s`, `S`, `t`, `T` serta `o+w`. Pengujian *red-team* langsung mengonfirmasi:
  - `setuid_file` (`04755`) → `ACCEPT`
  - `setgid_file` (`02755`) → `ACCEPT`
  - `world_writable_0777` (`0777`) → `ACCEPT`
- **Dampak:** Risiko terbatas selama arsip dibangun lewat CI (`build-release.sh` menormalisasi dengan `--mode='u=rwX,go=rX'`). Namun jika kunci SSH deploy digunakan mengirim arsip buatan manual, validator gagal menolak izin berbahaya.
- **Rekomendasi perbaikan:** Perketat regex tipe/izin pada `paths_verbose.txt` dan `env_verbose.txt` menjadi `^[-d][rwx-]{2}[rwx-][r-x-]{2}[r-x-]{2}` (tolak `s`, `S`, `t`, `T`, dan `w` untuk group/other — sesuaikan jika perlu izin `g+w` tertentu; dengan output `build-release.sh` `u=rwX,go=rX` hanya `rwx` owner dan `r-x` group/other yang muncul).

#### M-3. `validate-archive.sh` tidak memeriksa data tersembunyi setelah blok EOF nol
- **File & baris:** `deploy/validate-archive.sh:91-94`
- **Bukti teknis:** Pengujian *red-team* mengonfirmasi:
  - `hidden_after_eof_zero_blocks` (arsip `.env` ditempel setelah blok EOF nol) → `ACCEPT`
  - `trailing_garbage_after_eof` (1.024 byte sampah setelah EOF) → `ACCEPT`
  (`tar -tf` standar berhenti pada blok EOF nol pertama.)
- **Dampak:** Saat ini `remote-release.sh` juga memakai `tar -xf` tanpa `-i` sehingga data setelah EOF tidak diekstrak. Namun ini tetap celah *defense-in-depth* bila di masa depan ada extractor yang memakai `--ignore-zeros` atau validator digunakan ulang untuk konteks lain.
- **Rekomendasi perbaikan:** Tambahkan pemeriksaan struktur blok 512-byte (seperti yang sudah dilakukan di `deploy/test-release.sh`) di dalam `validate-archive.sh` untuk menolak data non-nol setelah blok EOF nol pertama.

#### M-4. Pola `.env` di `validate-archive.sh` meloloskan nama seperti `config/prod.env.backup`
- **File & baris:** `deploy/validate-archive.sh:152`
- **Bukti teknis:** Aturan `if (lbase ~ /^\.env/ || lbase ~ /\.env$/)` menolak `.env.bak` dan `prod.env`, tetapi **meloloskan** pola di mana `.env.` berada di tengah nama file. Pengujian *red-team* mengonfirmasi:
  - `config_dot_env_backup` (`config/prod.env.backup`) → `ACCEPT`
- **Dampak:** Berkas cadangan environment dengan pola `<nama>.env.<suffix>` (mis. `prod.env.backup`, `staging.env.old`, `app.env.save`) dapat lolos validator.
- **Rekomendasi perbaikan:** Perluas kondisi menjadi `if (lbase ~ /^\.env/ || lbase ~ /\.env($|\.)/)` (sambil memastikan tidak menimbulkan *false positive* pada file repo valid seperti `.env.example` di root yang sudah di-whitelist pada baris 141).

#### M-5. `deploy/authorize-deploy.sh` tidak menolak karakter newline pada kunci publik hasil decode base64
- **File & baris:** `deploy/authorize-deploy.sh:19-20`, `deploy/authorize-deploy.sh:32`
- **Bukti teknis:** Pemeriksaan `case "$PUBKEY" in ssh-ed25519\ *)` hanya mengecek prefix. Base64 yang memuat newline di dalamnya (`ssh-ed25519 AAAA...\ncommand="/bin/sh" ssh-ed25519 BBBB`) lolos `case` dan dapat menulis baris kedua tanpa opsi forced-command ke `~/.ssh/authorized_keys`.
- **Dampak:** Terbatas karena `authorize-deploy.sh` dijalankan manual oleh operator tepercaya, namun tetap celah injeksi `authorized_keys` jika input tidak sengaja kotor/berbahaya.
- **Rekomendasi perbaikan:** Pastikan `$PUBKEY` tepat satu baris tanpa `\n`/`\r` dan cocok dengan regex `^ssh-ed25519 [A-Za-z0-9+/=]+( [A-Za-z0-9._@:-]+)?$`.

#### M-6. Filter `jq` pada `.github/workflows/deploy.yml` tidak deterministik saat ada lebih dari satu run dengan `run_attempt` sama
- **File & baris:** `.github/workflows/deploy.yml:47`
- **Bukti teknis:** `[.[] | select(.name == $name)] | max_by(.run_attempt).conclusion // "missing"` memilih elemen pertama apabila dua workflow run terpisah untuk SHA yang sama sama-sama memiliki `run_attempt: 1` (mis. satu `failure` dan satu `success` baru), bukan run terbaru.
- **Dampak:** Bisa memicu deploy dari run lama yang sukses atau gagal membaca status run terbaru pada kasus rerun manual di luar `run_attempt`.
- **Rekomendasi perbaikan:** Urutkan berdasarkan `id` (atau `[.run_started_at, .run_attempt]`) sebelum mengambil elemen terakhir (`max_by(.id)` atau `sort_by(.id) | last`).

---

### Low

#### L-1. Beberapa file cadangan/sensitif sekunder tidak diblokir di `validate-archive.sh`
- **File & baris:** `deploy/validate-archive.sh:162-166`
- **Bukti teknis:** Pengujian *red-team* mengonfirmasi lolosnya:
  - `database/database.sqlite-wal` & `database/database.sqlite-shm` → `ACCEPT`
  - `authorized_keys` → `ACCEPT`
  - `config/app.php~` → `ACCEPT`
  - `public/build/shell.php` & `public/build/assets/app.js.map` → `ACCEPT`
  - `config/env.php` → `ACCEPT` *(catatan: ini valid pada aplikasi Laravel, jadi jangan diblokir tanpa cek repo; yang lain layak diblokir).*
- **Dampak:** Risiko kebocoran transaksi SQLite WAL/SHM, file backup editor, atau injeksi file PHP ke `public/build/` jika arsip tidak berasal dari CI.
- **Rekomendasi perbaikan:** Tambahkan ekstensi `-wal`/`-shm` (`.sqlite-wal`, `.sqlite-shm`, `.sqlite3-wal`, `.sqlite3-shm`), `authorized_keys`, serta tolak `.php` di dalam `public/build/`.

#### L-2. `inner_dot_slash` (`app/./index.php`) dan nama file berawalan `-` (`-rf`) lolos validasi
- **File & baris:** `deploy/validate-archive.sh:121`
- **Bukti teknis:** `raw ~ /^\.\// || raw == "."` hanya menolak `./` di awal, sehingga pengujian *red-team* menunjukkan `app/./index.php` → `ACCEPT` dan `-rf` → `ACCEPT`.
- **Dampak:** Rendah (`tar -xf` tidak mengekspansi `-rf` sebagai flag), tetapi path tidak kanonis berpotensi membingungkan pemeriksaan prefix berbasis string.
- **Rekomendasi perbaikan:** Tambahkan `if (("/" raw) ~ /\/\.\// || raw ~ /\/\.$/) reject(...)` untuk menolak segmen `.` di mana pun.

#### L-3. `DEPLOY_HOST_FINGERPRINT` kosong lolos pemeriksaan `grep -Fq`
- **File & baris:** `.github/workflows/deploy.yml:106`
- **Bukti teknis:** `ssh-keygen -lf "$RUNNER_TEMP/known_hosts" | grep -Fq "$DEPLOY_HOST_FINGERPRINT"` selalu berhasil bila variabel `DEPLOY_HOST_FINGERPRINT` kosong karena string kosong cocok di semua baris.
- **Dampak:** Jika variable GitHub terhapus/kosong karena kesalahan konfigurasi, verifikasi pin fingerprint menjadi *no-op* (meski `StrictHostKeyChecking=yes` masih memakai `DEPLOY_HOST_KEY`).
- **Rekomendasi perbaikan:** Tambahkan `[ -n "$DEPLOY_HOST_FINGERPRINT" ] || { echo "DEPLOY_HOST_FINGERPRINT kosong"; exit 1; }` sebelum `grep -Fq`.

#### L-4. File descriptor lock `$deploy_lock_fd` diwariskan ke proses anak
- **File & baris:** `deploy/release-command.sh:39-40`, `deploy/release-command.sh:59-60`
- **Bukti teknis:** `exec {deploy_lock_fd}>...` tetap terbuka ketika memanggil `backup-database.php` dan `remote-release.sh`.
- **Dampak:** Rendah saat ini karena kedua skrip bersifat sinkron dan langsung keluar. Jika kelak ada proses latar yang diluncurkan dari skrip anak, lock akan terus tertahan.
- **Rekomendasi perbaikan:** Catat sebagai praktik baik untuk menutup fd pada proses anak bila suatu saat ada proses latar belakang (mis. `flock` berbasis subshell atau FD close).

#### L-5. `deploy/authorize-deploy.sh` tidak memeriksa `[ ! -L "$file" ]` pada file wajib
- **File & baris:** `deploy/authorize-deploy.sh:13-15`
- **Bukti teknis:** Memakai `[ -f "$file" ]` yang mengikuti symlink.
- **Dampak:** Rendah (direktori `~/sakustok/deploy/` dimiliki user SSH yang sama).
- **Rekomendasi perbaikan:** Tambahkan `&& [ ! -L "$file" ]` agar konsisten dengan `release-command.sh:19`.

#### L-6. Pengujian `paket sah` dan `rerun identik` di `deploy/test-release.sh` menelan exit code dengan `|| true`
- **File & baris:** `deploy/test-release.sh:566`, `deploy/test-release.sh:575`
- **Bukti teknis:** `base64 < "$work/first/release.tar" | ... bash "$command_script" > "$work/good.log" 2>&1 || true` mengabaikan exit code dan hanya memeriksa ketiadaan string `GAGAL`/`Ditolak`.
- **Dampak:** Bila ada kegagalan tak terduga sebelum/sesudah `Paket rilis terverifikasi` dengan pesan berbeda (mis. error `flock` atau `mv`), tes berpotensi tetap hijau sebagian jika pesan cetak verifikasi sudah muncul.
- **Rekomendasi perbaikan:** Pada uji `good.log` dan `rerun.log`, pastikan juga baris error yang diharapkan memang terkait ketiadaan `backup-database.php` (bukan error lock/IO).

*(Catatan observasi tambahan: `docs/P0-2_DEPLOYMENT_HARDENING_REPORT.md` juga mencatat temuan pra-ada di luar cakupan P0-2 seperti belum adanya atomic release switch, file lama tertinggal pada `tar -xf`, tidak ada rollback otomatis, dan peningkatan `deploy/backup-database.php` — seluruhnya konsisten dengan batas cakupan task.)*

---

## 4. Hasil Pengujian Independen

| Pengujian | Status | Hasil |
| --- | --- | --- |
| Audit diff lengkap vs baseline `77af1c4` | **PASS** | Hanya 7 file modified + 2 file baru (`validate-archive.sh`, `P0-2_DEPLOYMENT_HARDENING_REPORT.md`); 4 dokumen lokal untracked utuh. |
| Verifikasi 73 kasus negatif `deploy/test-release.sh` | **PASS** | Dikonfirmasi langsung: 63 `bad_cases` + 10 envelope/checksum/oversize = 73 kasus teruji & ditolak. |
| Pengujian *red-team* tambahan (31 kasus adversarial pada `validate-archive.sh`) | **PASS (dengan temuan)** | Mengonfirmasi blokir untuk `.env.bak`, `.env.swp`, `.env.txt`, ` .env`, `SERVER.PEM`, `DUMP.SQL`, `index.php.bak`, `secrets/master.key`, `foo`+`foo/`, `bootstrap/cache/sub/evil.php`, `storage/app/public/evil.php`, dan `sums_binary_star`; mengungkap temuan M-2, M-3, M-4, L-1, L-2. |
| Pengujian `filename_with_space` & `filename_unicode` | **PASS** | Keduanya `ACCEPT` di lingkungan lokal (tidak menimbulkan *false positive*). |
| Uji Linux end-to-end `release-command.sh` (WSL / Linux) | **NOT RUN** | WSL tidak terpasang di host lokal (`wsl -l -v` exit `1`); wajib lulus di GitHub Actions Ubuntu CI. |

*(Hasil `php artisan test` dari laporan implementasi sebelumnya adalah `498 passed, 4 skipped (5.025 assertions)` — tidak dijalankan ulang pada review read-only ini karena tidak ada perubahan kode sumber PHP.)*

---

## 5. Keputusan Akhir & Syarat

**Keputusan: `APPROVE WITH CONDITIONS`**

Implementasi P0-2 Deployment Hardening **layak diajukan sebagai PR**, dengan syarat:

### Syarat Wajib (Sebelum Merge / Deploy Produksi)
1. **Lulus penuh GitHub Actions Linux CI** (`Tes SakuStok` PHP 8.2 & 8.4 — termasuk **Bagian 3 `deploy/test-release.sh`** yang menguji `release-command.sh`, `flock`, `install -m 600`, CLI arg rejection, paket sah, rerun identik, dan pesan `old_sum`/`new_sum` — serta `Audit saldo`).
2. **Pra-pemasangan validator di server produksi:** pastikan `deploy/validate-archive.sh` (bersama `release-command.sh`, `remote-release.sh`, `authorize-deploy.sh` terbaru) telah terpasang di `~/sakustok/deploy/` sebelum deploy otomatis pertama memakai `release-command.sh` baru, karena skrip bersifat *fail-closed*.
3. **Verifikasi perlindungan GitHub Environment `production`:** pastikan *deployment branch policy* hanya mengizinkan `main` (dan *required reviewers* bila memungkinkan) untuk menutup risiko H-1 (`workflow_dispatch`).

### Perbaikan Disarankan (Sebelum Merge atau PR Follow-Up Kecil)
- Perketat `deploy/validate-archive.sh` (M-2 izin `s`/`S`/`t`/`T`/`o+w`, M-3 deteksi data setelah EOF nol, M-4 pola `.env` tengah nama file, L-1 `-wal`/`-shm`/`authorized_keys`/`.php` di `public/build`, L-2 segmen `/./`).
- Perketat `deploy/authorize-deploy.sh` (M-5 tolak newline di `$PUBKEY`, L-5 cek `! -L`).
- Perketat `.github/workflows/deploy.yml` (H-1 batas branch/CI untuk `workflow_dispatch`, M-6 `max_by(.id)`, L-3 cek non-empty `$DEPLOY_HOST_FINGERPRINT`).
- Perketat assertion exit error `good.log`/`rerun.log` di `deploy/test-release.sh` (L-6).
