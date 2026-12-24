# Independent Security Review — SakuStok P0-2 Deployment Hardening

## Verifikasi lokal 22 Desember 2026

Basis integrasi `294b5a023110f1ecd26cd00d89825f65efb608cd`. Final QA berjalan pada HEAD `4639e15b885356a6529b8c3239bb861f87424063`. Remediasi R1–R5 (kebijakan header TAR, regression test dan dokumentasi) diuji pada 22 dan 23 Desember di atas HEAD itu sebelum di-commit. Push, PR, merge dan deploy menunggu persetujuan. Semua hasil berasal dari Windows 11 dan Git Bash. Tidak ada hasil di bawah yang membuktikan perilaku Linux atau Ubuntu.

| Status | Lingkup | Hasil dan bukti |
| --- | --- | --- |
| PASS | Laravel, PHP Laragon 8.4.12, SQLite in-memory, Final QA | Pengulangan: 628 tes, 624 lulus, 4 dilewati, 7.601 assertion. Run pertama: 623 lulus, 1 error timeout Chrome, 4 dilewati, 7.577 assertion. Bukti berada di direktori QA lokal. R1–R5 tidak mengubah kode aplikasi PHP, sehingga suite penuh tidak diulang. |
| PASS | MySQL 8.4.3 InnoDB, PHP 8.4.12, Final QA | Keempat tes yang dilewati SQLite lulus di MySQL. WalletRace 3 tes dan 37 assertion, TripayRace 1 dan 11, SupplierRace 85 dan 987, WebhookRace 16 dan 145, dengan `--fail-on-skipped`. Hanya 105 tes race ini yang berjalan di MySQL. |
| PARTIAL PASS | Lima tes Chrome | Kelimanya lulus pada pengulangan. Tes konfirmasi pembelian di `MemberBrowserTest` gagal sekali karena timeout klik lalu lulus 3 dari 3 pengulangan. Penyebab belum didiagnosis sehingga tes ini dianggap flaky. |
| PASS | `ReleaseRunbookTest` setelah R3 | 1 lulus, 39 assertion. |
| PASS | `deploy/test-release.sh` Bagian 1, 2 dan 2B setelah R1–R2 final | Dua run terisolasi berturut-turut lulus dengan keluaran identik selain baris waktu, masing-masing sekitar 15 menit di Windows. Bagian 1 15 pemeriksaan. Bagian 2 menjalankan 102 kasus lama dan 42 fixture kebijakan header pada pemindai PHP dan Python dengan exit code dan pesan identik, tanpa envelope tersisa, ditambah nama 99 dan 100 byte yang diterima, mode auto tanpa php di PATH untuk 43 paket, dan isolasi `-I` pemindai Python. Bagian 2B 24 kasus gerbang CI dan 5 pemeriksaan fingerprint. |
| PARTIAL PASS | Pengulangan `deploy/test-release.sh` | Pada putaran pertama R1–R2, satu run gagal sekali di jalur Python kasus `storage_gitignore_dir` karena `envelope/SHA256SUMS` hilang di antara dua pemeriksaan berkas. Saat itu validator lain juga berjalan bersamaan. Dua run terisolasi berikutnya lulus, dan 80 percobaan terarah kasus yang sama tidak mereproduksinya; keluaran percobaan itu tidak disimpan. Penyebabnya belum terbukti, dan kegagalan serupa di CI akan menggagalkan job. Pada putaran kedua, dua run gagal karena uji kontrol isolasi Python memilih stub `python3` Windows; setelah kontrol diperbaiki, dua run final lulus. |
| PARTIAL PASS | Determinisme | Dua build `deploy/build-release.sh` atas `public/build` yang sama menghasilkan arsip dan paket identik byte demi byte. Determinisme Vite sendiri belum dibuktikan karena aset hanya dibangun sekali. |
| PASS | Python 3.9.25 | Lima heredoc dan satu helper `deploy/check-ci-runs.py` dikompilasi oleh interpreter 3.9.25. Pemindai Python validator dijalankan pada 3.9.25 terhadap arsip nyata, paket sah, serta fixture field size tidak kanonik, sparse, PAX dan desinkronisasi size. Final QA mencatat 24 kasus gerbang CI pada 3.9 tanpa menyimpan harness. |
| PASS | Validasi statis | `bash -n` pada 7 skrip deploy dan `git diff --check`. |
| PARTIAL PASS | C-1 dan C-2 | Potongan `deploy/authorize-deploy.sh` dijalankan di HOME sintetis Windows untuk dua rotasi dan injeksi kegagalan `mktemp`. Harness tidak disimpan. Skrip utuh belum dijalankan di Linux. |
| NOT RUN | Bagian 2C dan 3 `deploy/test-release.sh` | Dilewati di Windows. flock, izin POSIX, symlink, pewarisan deskriptor dan integrasi penerima rilis belum dieksekusi. |
| NOT RUN | PHP 8.2 | Tidak ada run lokal dengan PHP 8.2. |
| NOT RUN | Ubuntu CI | Tes SakuStok PHP 8.2 dan 8.4 serta Audit saldo MySQL 8.4 belum memiliki run GitHub Actions. Durasi `deploy/test-release.sh` di Linux belum diukur terhadap batas job 12 menit. |

## Catatan review 21 Desember 2026

Keputusan historis `APPROVE WITH CONDITIONS` berlaku pada snapshot sebelum integrasi. Bukti dan rekomendasi di bawah merekam perilaku saat review. Rujukan baris menunjuk ke perbaikan terkini. Lihat [status remediasi](P0-2_SECURITY_REMEDIATION_REPORT.md) untuk tindak lanjut. Hasil lokal di atas berasal dari pengujian integrasi dan tidak menyatakan adanya review independen baru.

## Ringkasan review pertama

Implementasi P0-2 Deployment Hardening secara nyata menutup **dua temuan kritis** dari PR #60:
1. Menghilangkan bug `cat build.tar >> $sha.tar` yang sebelumnya memotong `public/build` secara senyap pada pembaca TAR standar (GNU tar, bsdtar, Python `tarfile`, PHP `PharData`).
2. Mengganti regex allow-list yang sebelumnya meloloskan 44/60 kasus berbahaya dengan validator *fail-closed* `deploy/validate-archive.sh` (73 kasus saat review dan 102 setelah integrasi, seluruhnya ditolak).

**Tidak ditemukan temuan `Critical`.** Namun pengujian adversarial *red-team* dan audit baris-demi-baris menemukan **1 temuan `High` (kondisi workflow pra-merge/ops), 6 temuan `Medium`, dan 6 temuan `Low`**. Selain itu, **Bagian 3 `deploy/test-release.sh` (integrasi `release-command.sh` end-to-end dengan `flock` dan `install -m 600`) belum dapat dijalankan di mesin Windows lokal karena tidak ada WSL/Linux**, sehingga **wajib lulus di GitHub Actions Linux (PHP 8.2 & 8.4) sebelum merge**.

---

## Temuan saat review

### Critical
*Tidak ada temuan `Critical`.*

---

### High

#### H-1. `workflow_dispatch` melewati gerbang CI (`Tes SakuStok` + `Audit saldo`) dan tidak membatasi branch `main`
- Lokasi perbaikan saat ini di `.github/workflows/deploy.yml:23-115`.
- **Bukti teknis:**
  - Kondisi job `if: github.event_name == 'workflow_dispatch' || (...)` mengizinkan pemicu manual dari branch mana pun.
  - Langkah `Pastikan kedua workflow main sudah hijau` memiliki `if: github.event_name == 'workflow_run'`, sehingga dilewati seluruhnya saat `workflow_dispatch`.
- **Dampak:** Operator atau pihak dengan izin trigger workflow dapat memicu deploy kode dari branch non-`main` atau commit yang belum lulus `Tes SakuStok` / `Audit saldo` (kecuali diblokir aturan `environment: production` di pengaturan GitHub, yang tidak dapat diverifikasi dari repository).
- **Rekomendasi perbaikan:** Batasi `workflow_dispatch` agar hanya berjalan jika `github.ref == 'refs/heads/main'` (atau verifikasi status hijau kedua workflow CI untuk `github.sha` pada `workflow_dispatch` juga) dan pastikan GitHub Environment `production` mengaktifkan *deployment branch policy* khusus `main` serta *required reviewers*.

---

### Medium

#### M-1. Integrasi `release-command.sh` end-to-end belum terverifikasi di Linux
- Lokasi perbaikan saat ini di `deploy/test-release.sh:1217-1407`.
- **Bukti teknis:** Di Windows lokal, `deploy/test-release.sh` melewati Bagian 3 (`Msys`) karena keterbatasan `install -m` dan `flock` POSIX. Pemeriksaan WSL lokal menunjukkan WSL tidak terpasang (`wsl -l -v` exit `1`).
- **Dampak:** Jalur produksi kritis (penolakan argumen CLI, `flock -w 30`, `install -m 600` + `mv`, paket sah, rerun identik, serta pesan konflik `old_sum`/`new_sum`) belum pernah dieksekusi oleh skrip baru ini di Linux.
- **Rekomendasi perbaikan:** Jadikan kelulusan penuh Bagian 3 `deploy/test-release.sh` pada GitHub Actions Linux (`Tes SakuStok` PHP 8.2 & 8.4) sebagai **syarat wajib sebelum merge**.

#### M-2. `validate-archive.sh` mengizinkan bit izin `setuid`/`setgid`/`sticky` dan *world-writable* (`0777`)
- Lokasi perbaikan saat ini di `deploy/validate-archive.sh:42-304,336-342,391-399`.
- **Bukti teknis:** Regex `^[-d][rwxstST-]{9}$` menerima bit `s`, `S`, `t`, `T` serta `o+w`. Pengujian *red-team* langsung mengonfirmasi:
  - `setuid_file` (`04755`) → `ACCEPT`
  - `setgid_file` (`02755`) → `ACCEPT`
  - `world_writable_0777` (`0777`) → `ACCEPT`
- **Dampak:** Risiko terbatas selama arsip dibangun lewat CI (`build-release.sh` menormalisasi dengan `--mode='u=rwX,go=rX'`). Namun jika kunci SSH deploy digunakan mengirim arsip buatan manual, validator gagal menolak izin berbahaya.
- **Rekomendasi perbaikan:** Perketat regex tipe/izin pada `paths_verbose.txt` dan `env_verbose.txt` menjadi `^[-d][rwx-]{2}[rwx-][r-x-]{2}[r-x-]{2}` (tolak `s`, `S`, `t`, `T`, dan `w` untuk group/other — sesuaikan jika perlu izin `g+w` tertentu; dengan output `build-release.sh` `u=rwX,go=rX` hanya `rwx` owner dan `r-x` group/other yang muncul).

#### M-3. `validate-archive.sh` tidak memeriksa data tersembunyi setelah blok EOF nol
- Catatan 22 Desember 2026: perbaikan awal masih dapat dilewati dengan header PAX `size` yang membuat GNU tar dan pemindai membaca batas entri berbeda. R1 menolak header PAX dan sparse. Review lanjutan menemukan bahwa field size berawalan NUL dan gname berspasi masih dapat membuat pemindai dan GNU tar membaca batas entri berbeda. R1 kini mewajibkan field header kanonik dan uname/gname kosong, sehingga keduanya membaca header ustar yang sama.
- Lokasi perbaikan saat ini di `deploy/validate-archive.sh:42-304,321-334,376-389`.
- **Bukti teknis:** Pengujian *red-team* mengonfirmasi:
  - `hidden_after_eof_zero_blocks` (arsip `.env` ditempel setelah blok EOF nol) → `ACCEPT`
  - `trailing_garbage_after_eof` (1.024 byte sampah setelah EOF) → `ACCEPT`
  (`tar -tf` standar berhenti pada blok EOF nol pertama.)
- **Dampak:** Saat ini `remote-release.sh` juga memakai `tar -xf` tanpa `-i` sehingga data setelah EOF tidak diekstrak. Namun ini tetap celah *defense-in-depth* bila di masa depan ada extractor yang memakai `--ignore-zeros` atau validator digunakan ulang untuk konteks lain.
- **Rekomendasi perbaikan:** Tambahkan pemeriksaan struktur blok 512-byte (seperti yang sudah dilakukan di `deploy/test-release.sh`) di dalam `validate-archive.sh` untuk menolak data non-nol setelah blok EOF nol pertama.

#### M-4. Pola `.env` di `validate-archive.sh` meloloskan nama seperti `config/prod.env.backup`
- Lokasi perbaikan saat ini di `deploy/validate-archive.sh:434-449`.
- **Bukti teknis:** Aturan `if (lbase ~ /^\.env/ || lbase ~ /\.env$/)` menolak `.env.bak` dan `prod.env`, tetapi **meloloskan** pola di mana `.env.` berada di tengah nama file. Pengujian *red-team* mengonfirmasi:
  - `config_dot_env_backup` (`config/prod.env.backup`) → `ACCEPT`
- **Dampak:** Berkas cadangan environment dengan pola `<nama>.env.<suffix>` (mis. `prod.env.backup`, `staging.env.old`, `app.env.save`) dapat lolos validator.
- **Rekomendasi perbaikan:** Perluas kondisi menjadi `if (lbase ~ /^\.env/ || lbase ~ /\.env($|\.)/)` (sambil memastikan tidak menimbulkan *false positive* pada file repo valid seperti `.env.example` di root yang sudah di-whitelist pada baris 141).

#### M-5. `deploy/authorize-deploy.sh` tidak menolak karakter newline pada kunci publik hasil decode base64
- Lokasi perbaikan saat ini di `deploy/authorize-deploy.sh:25-69`.
- **Bukti teknis:** Pemeriksaan `case "$PUBKEY" in ssh-ed25519\ *)` hanya mengecek prefix. Base64 yang memuat newline di dalamnya (`ssh-ed25519 AAAA...\ncommand="/bin/sh" ssh-ed25519 BBBB`) lolos `case` dan dapat menulis baris kedua tanpa opsi forced-command ke `~/.ssh/authorized_keys`.
- **Dampak:** Terbatas karena `authorize-deploy.sh` dijalankan manual oleh operator tepercaya, namun tetap celah injeksi `authorized_keys` jika input tidak sengaja kotor/berbahaya.
- **Rekomendasi perbaikan:** Pastikan `$PUBKEY` tepat satu baris tanpa `\n`/`\r` dan cocok dengan regex `^ssh-ed25519 [A-Za-z0-9+/=]+( [A-Za-z0-9._@:-]+)?$`.

#### M-6. Filter `jq` pada `.github/workflows/deploy.yml` tidak deterministik saat ada lebih dari satu run dengan `run_attempt` sama
- Lokasi perbaikan saat ini di `deploy/check-ci-runs.py:76-155`.
- **Bukti teknis:** `[.[] | select(.name == $name)] | max_by(.run_attempt).conclusion // "missing"` memilih elemen pertama apabila dua workflow run terpisah untuk SHA yang sama sama-sama memiliki `run_attempt: 1` (mis. satu `failure` dan satu `success` baru), bukan run terbaru.
- **Dampak:** Bisa memicu deploy dari run lama yang sukses atau gagal membaca status run terbaru pada kasus rerun manual di luar `run_attempt`.
- **Rekomendasi perbaikan:** Urutkan berdasarkan `id` (atau `[.run_started_at, .run_attempt]`) sebelum mengambil elemen terakhir (`max_by(.id)` atau `sort_by(.id) | last`).

---

### Low

#### L-1. Beberapa file cadangan/sensitif sekunder tidak diblokir di `validate-archive.sh`
- Lokasi perbaikan saat ini di `deploy/validate-archive.sh:451-465`.
- **Bukti teknis:** Pengujian *red-team* mengonfirmasi lolosnya:
  - `database/database.sqlite-wal` & `database/database.sqlite-shm` → `ACCEPT`
  - `authorized_keys` → `ACCEPT`
  - `config/app.php~` → `ACCEPT`
  - `public/build/shell.php` & `public/build/assets/app.js.map` → `ACCEPT`
  - `config/env.php` → `ACCEPT` *(catatan: ini valid pada aplikasi Laravel, jadi jangan diblokir tanpa cek repo; yang lain layak diblokir).*
- **Dampak:** Risiko kebocoran transaksi SQLite WAL/SHM, file backup editor, atau injeksi file PHP ke `public/build/` jika arsip tidak berasal dari CI.
- **Rekomendasi perbaikan:** Tambahkan ekstensi `-wal`/`-shm` (`.sqlite-wal`, `.sqlite-shm`, `.sqlite3-wal`, `.sqlite3-shm`), `authorized_keys`, serta tolak `.php` di dalam `public/build/`.

#### L-2. `inner_dot_slash` (`app/./index.php`) dan nama file berawalan `-` (`-rf`) lolos validasi
- Lokasi perbaikan saat ini di `deploy/validate-archive.sh:410-419`.
- **Bukti teknis:** `raw ~ /^\.\// || raw == "."` hanya menolak `./` di awal, sehingga pengujian *red-team* menunjukkan `app/./index.php` → `ACCEPT` dan `-rf` → `ACCEPT`.
- **Dampak:** Rendah (`tar -xf` tidak mengekspansi `-rf` sebagai flag), tetapi path tidak kanonis berpotensi membingungkan pemeriksaan prefix berbasis string.
- **Rekomendasi perbaikan:** Tambahkan `if (("/" raw) ~ /\/\.\// || raw ~ /\/\.$/) reject(...)` untuk menolak segmen `.` di mana pun.

#### L-3. `DEPLOY_HOST_FINGERPRINT` kosong lolos pemeriksaan `grep -Fq`
- Lokasi perbaikan saat ini di `deploy/verify-host-fingerprint.sh:8-39`.
- **Bukti teknis:** `ssh-keygen -lf "$RUNNER_TEMP/known_hosts" | grep -Fq "$DEPLOY_HOST_FINGERPRINT"` selalu berhasil bila variabel `DEPLOY_HOST_FINGERPRINT` kosong karena string kosong cocok di semua baris.
- **Dampak:** Jika variable GitHub terhapus/kosong karena kesalahan konfigurasi, verifikasi pin fingerprint menjadi *no-op* (meski `StrictHostKeyChecking=yes` masih memakai `DEPLOY_HOST_KEY`).
- **Rekomendasi perbaikan:** Tambahkan `[ -n "$DEPLOY_HOST_FINGERPRINT" ] || { echo "DEPLOY_HOST_FINGERPRINT kosong"; exit 1; }` sebelum `grep -Fq`.

#### L-4. File descriptor lock `$deploy_lock_fd` diwariskan ke proses anak
- Lokasi perbaikan saat ini di `deploy/release-command.sh:36-40,59-62`.
- **Bukti teknis:** `exec {deploy_lock_fd}>...` tetap terbuka ketika memanggil `backup-database.php` dan `remote-release.sh`.
- **Dampak:** Rendah saat ini karena kedua skrip bersifat sinkron dan langsung keluar. Jika kelak ada proses latar yang diluncurkan dari skrip anak, lock akan terus tertahan.
- **Rekomendasi perbaikan:** Catat sebagai praktik baik untuk menutup fd pada proses anak bila suatu saat ada proses latar belakang (mis. `flock` berbasis subshell atau FD close).

#### L-5. `deploy/authorize-deploy.sh` tidak memeriksa `[ ! -L "$file" ]` pada file wajib
- Lokasi perbaikan saat ini di `deploy/authorize-deploy.sh:15-17,71-82`.
- **Bukti teknis:** Memakai `[ -f "$file" ]` yang mengikuti symlink.
- **Dampak:** Rendah (direktori `~/sakustok/deploy/` dimiliki user SSH yang sama).
- **Rekomendasi perbaikan:** Tambahkan `&& [ ! -L "$file" ]` agar konsisten dengan `release-command.sh:19`.

#### L-6. Pengujian `paket sah` dan `rerun identik` di `deploy/test-release.sh` menelan exit code dengan `|| true`
- Lokasi perbaikan saat ini di `deploy/test-release.sh:1289-1317`.
- **Bukti teknis:** `base64 < "$work/first/release.tar" | ... bash "$command_script" > "$work/good.log" 2>&1 || true` mengabaikan exit code dan hanya memeriksa ketiadaan string `GAGAL`/`Ditolak`.
- **Dampak:** Bila ada kegagalan tak terduga sebelum/sesudah `Paket rilis terverifikasi` dengan pesan berbeda (mis. error `flock` atau `mv`), tes berpotensi tetap hijau sebagian jika pesan cetak verifikasi sudah muncul.
- **Rekomendasi perbaikan:** Pada uji `good.log` dan `rerun.log`, pastikan juga baris error yang diharapkan memang terkait ketiadaan `backup-database.php` (bukan error lock/IO).

*(Catatan observasi tambahan: `docs/P0-2_DEPLOYMENT_HARDENING_REPORT.md` juga mencatat temuan pra-ada di luar cakupan P0-2 seperti belum adanya atomic release switch, file lama tertinggal pada `tar -xf`, tidak ada rollback otomatis, dan peningkatan `deploy/backup-database.php` — seluruhnya konsisten dengan batas cakupan task.)*

---

### Syarat Wajib (Sebelum Merge / Deploy Produksi)
1. **Lulus penuh GitHub Actions Linux CI** (`Tes SakuStok` PHP 8.2 & 8.4 — termasuk **Bagian 3 `deploy/test-release.sh`** yang menguji `release-command.sh`, `flock`, `install -m 600`, CLI arg rejection, paket sah, rerun identik, dan pesan `old_sum`/`new_sum` — serta `Audit saldo`).
2. **Pra-pemasangan validator di server produksi:** pastikan `deploy/validate-archive.sh` (bersama `release-command.sh`, `remote-release.sh`, `authorize-deploy.sh` terbaru) telah terpasang di `~/sakustok/deploy/` sebelum deploy otomatis pertama memakai `release-command.sh` baru, karena skrip bersifat *fail-closed*.
3. **Verifikasi perlindungan GitHub Environment `production`:** pastikan *deployment branch policy* hanya mengizinkan `main` (dan *required reviewers* bila memungkinkan) untuk menutup risiko H-1 (`workflow_dispatch`).
