# Second Independent Review — SakuStok P0-2 Security Remediation

- **Tanggal:** 2026-12-21
- **Repository:** `D:\sakustok\sakustok`
- **Branch:** `feat/ariq/p0-2-deployment-hardening`
- **Baseline:** `77af1c42ed920822268ad7641cd3003740ff21b3`
- **Lingkup:** Verifikasi independen kedua (READ-ONLY) terhadap seluruh remediasi H-1, M-1..M-6, L-1..L-6, helper CI `deploy/check-ci-runs.py`, kualitas regression test, kesiapan Ubuntu CI, serta integritas Git.
- **Keputusan:** **`APPROVE WITH CONDITIONS`**

> Tidak ditemukan temuan **`Critical`** maupun **`High`**. Seluruh perbaikan H-1, M-2..M-6, dan L-1..L-6 terbukti nyata di kode sumber. Ditemukan **4 temuan `Medium`** (termasuk celah pagination `total_count` yang terbukti `rc=0`, error handling `grep -v || true` di `authorize-deploy.sh`, NUL byte di `authorize-deploy.sh`, serta bagian POSIX Linux yang belum tereksekusi) dan **6 temuan `Low`**.

---

## 1. Status Verifikasi Temuan Review Pertama

| ID | Klaim Sebelumnya | Status Review Kedua | Bukti Langsung |
| --- | --- | --- | --- |
| **H-1** | `workflow_dispatch` bypass CI | **VERIFIED PASS** *(dengan catatan pagination SR-1)* | `.github/workflows/deploy.yml:23-29` membatasi `workflow_dispatch` ke `refs/heads/main`; baris `82-116` menjalankan `deploy/check-ci-runs.py` untuk **keduanya** (`workflow_run` dan `workflow_dispatch`); baris `68-80, 136-146` mengunci SHA checkout = build = validasi = target. Probe tambahan `pull_request_event_arg`, `uppercase_sha`, `queued_status_dispatch`, `skipped_conclusion`, `neutral_conclusion`, `timed_out_conclusion`, `bool_id_true`, `same_id_attempt2_in_progress` seluruhnya **`rc=1`**. |
| **M-1** | Integrasi `release-command.sh` di Linux | **NOT RUN** (Windows) | `deploy/test-release.sh:698-699` melewati Bagian 3 di MSYS2; dikonfirmasi `.github/workflows/tests.yml:63-64` akan menjalankannya di Ubuntu CI pada PHP 8.2 dan 8.4. |
| **M-2** | Izin TAR `setuid`/`setgid`/`sticky`/`o+w` | **VERIFIED PASS** | `deploy/validate-archive.sh:224` (`^-[r-][w-]-[r-]--[r-]--$`, 10 char) & baris `268` (`^[-d][r-][w-][x-][r-]-[x-][r-]-[x-]$`, 10 char). Teruji menolak `04755`, `02755`, `01755`, `0777`, `0666`, `0664`, `0775`, serta envelope `0755`/`04644`/`0666`, sambil tetap menerima `artisan 0755` dan `0644`. |
| **M-3** | Data tersembunyi setelah EOF TAR | **VERIFIED PASS** | `deploy/validate-archive.sh:31-189, 208, 259` memindai seluruh blok 512-byte pada envelope & inner, menolak byte non-nol setelah blok EOF nol pertama dan menolak EOF < 2 blok nol. Konsisten pada GNU tar, Python `tarfile`, dan PHP `PharData`. *(Minor SR-8: urutan `octdec` vs `preg_match`.)* |
| **M-4** | Varian nama `.env` | **VERIFIED PASS** | `deploy/validate-archive.sh:312` (`lbase ~ /^\.env/ || lbase ~ /\.env($|\.)/`) menolak `.env`, `.env_backup`, `.env.production.bak`, `.env.old`, `prod.env`, `backup.env`, `config/prod.env.backup`, `staging.env.save`; root `.env.example` (`baris 301`) dan `config/env.php` tetap diterima. |
| **M-5** | Injeksi newline/opsi pada base64 SSH key | **VERIFIED PASS** *(uji scratch; penuh **NOT RUN** di Windows)* | `deploy/authorize-deploy.sh:23-53` menolak CR/LF/karakter non-base64, menolak >1 baris, menolak LF tersemat (`od -An -tx1`), dan memvalidasi regex `^ssh-ed25519 [A-Za-z0-9+/]{60,128}={0,2}( [A-Za-z0-9._@:-]+)?$` sebelum menyentuh `~/.ssh`. *(Ditemukan edge case NUL byte SR-3 dan `grep -v || true` SR-2.)* |
| **M-6** | Pemilihan run non-deterministik | **VERIFIED PASS** | `deploy/check-ci-runs.py:70-81` mendeteksi ambiguitas `(id, run_attempt)` konflik dan memilih secara deterministik via `sort(key=lambda r: (r["id"], r["run_attempt"]))[-1]`. Probe `same_id_attempt2_in_progress` menghasilkan `rc=1`. |
| **L-1** | `.sqlite-wal`/`.sqlite-shm`, `authorized_keys`, `*~`, `.php`/`.map` di `public/build/` | **VERIFIED PASS** | `deploy/validate-archive.sh:338, 343-346` dan kasus uji di `deploy/test-release.sh` telah terverifikasi. |
| **L-2** | Segmen `/./` dan awalan `-` | **VERIFIED PASS** | `deploy/validate-archive.sh:282, 286`. Tidak menimbulkan *false positive* pada 462 file tracked `origin/main`. |
| **L-3** | `DEPLOY_HOST_FINGERPRINT` kosong/format | **VERIFIED PASS** | `.github/workflows/deploy.yml:158-167` menolak nilai kosong, memvalidasi format `SHA256:`/`MD5:`, dan mencocokkan kolom `$2` eksak via `awk`. *(Minor SR-7 & SR-9.)* |
| **L-4** | Non-inheritance FD lock | **VERIFIED PASS** (kode) / **NOT RUN** (uji Linux) | `deploy/release-command.sh:61-62` menutup `${deploy_lock_fd}` di subshell sebelum `exec`. *(Minor SR-5: tes belum menguji sisi sebaliknya bahwa induk tetap memegang lock.)* |
| **L-5** | Cek `[ ! -L ]` pada file wajib `authorize-deploy.sh` | **VERIFIED PASS** (kode) / **NOT RUN** (uji symlink Linux) | `deploy/authorize-deploy.sh:15-17`. |
| **L-6** | `|| true` buta pada `deploy/test-release.sh` | **VERIFIED PASS** (kode) / **NOT RUN** (uji Linux) | `deploy/test-release.sh:772-795` menangkap `good_rc`/`rerun_rc` aktual dan memverifikasi pesan `backup-database.php` tanpa `GAGAL`/`Ditolak`. |

---

## 2. Audit Regresi & False Positive

- **Fitur PR #60 yang tetap utuh:** `SOURCE_DATE_EPOCH`, `--out DIR`, `unset _GNU_SOURCE`, `PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"`, pesan `old_sum`/`new_sum`, arsip GNU tar deterministik, `public/build` + `manifest.json`, idempotency, `flock` (`schedule-run.lock` & `release-command.lock`), atomic write (`mktemp` + `install -m 600` + `mv`), SSH fingerprint pinning, `environment: production`, dan `concurrency: deploy-production`.
- **Audit *false positive* terhadap seluruh repository:** pemeriksaan simulasi terhadap **462 file tracked** pada `origin/main` menghasilkan **`FALSE_POSITIVES=[]` (0 file valid tertolak)**.

---

## 3. Audit Kualitas Helper CI & Pengujian

- **Perhitungan uji aktual di `deploy/test-release.sh`:**
  - `bad_cases`: **84** kasus
  - `expect_reject(...)` langsung (envelope, checksum, EOF, izin, oversize): **18** kasus
  - Total kasus negatif validator: **`102`** (**VERIFIED PASS**)
  - Unit test `deploy/check-ci-runs.py`: **`16`** panggilan `run(...)` (**VERIFIED PASS**)
- **Probe adversarial tambahan pada `deploy/check-ci-runs.py` (9 kasus):**
  - 8/9 ditolak fail-closed (`rc=1`).
  - **1/9 lolos (`rc=0`)**: `total_count=150` dengan hanya 2 run di `workflow_runs` (**SR-1**).
- **Cakupan Ubuntu CI (`.github/workflows/tests.yml:19-64`):**
  - Matrix `php: ['8.2', '8.4']` pada `ubuntu-latest`.
  - Langkah `63-64` menjalankan `bash deploy/test-release.sh` secara penuh (`uname -o` = `GNU/Linux`), sehingga **Bagian 2C (`authorize-deploy.sh` + L-5 symlink)** dan **Bagian 3 (`release-command.sh` end-to-end, L-4 FD lock, L-6 exit assertions, `old_sum`/`new_sum`)** keduanya **akan tereksekusi di Linux CI**.

---

## 4. Temuan Baru Review Kedua

### Critical / High
*Tidak ada temuan `Critical` atau `High`.*

---

### Medium

#### SR-1. Tidak ada pagination API maupun pemeriksaan `total_count` pada pemeriksaan CI
- **File & baris:** `.github/workflows/deploy.yml:99`, `deploy/check-ci-runs.py:36-40`
- **Bukti teknis:** Workflow hanya meminta halaman pertama (`per_page=100`). Probe langsung membuktikan `deploy/check-ci-runs.py` mengembalikan **`rc=0`** untuk payload `{"total_count": 150, "workflow_runs": [ok1, ok2]}` tanpa menolak data yang terpotong.
- **Dampak:** Secara praktis kecil untuk satu SHA, tetapi bila suatu SHA memiliki >100 workflow run, run terbaru dapat terpotong sehingga melanggar prinsip *fail-closed*.
- **Rekomendasi:** Di `deploy/check-ci-runs.py`, tolak jika `total_count` bertipe int dan `total_count > len(runs)` (atau gunakan `gh api --paginate --slurp` dan gabungkan `workflow_runs`).

#### SR-2. `grep -v "$MARKER" "$KEYS" > "$TEMP" || true` menelan error IO/permission
- **File & baris:** `deploy/authorize-deploy.sh:64`
- **Bukti teknis:** `grep -v` mengembalikan exit code `1` bila tidak ada baris yang cocok, namun `>= 2` bila gagal membaca `$KEYS` (error IO/permission). Penggunaan `|| true` menelan exit code `>= 2` sehingga `$TEMP` menjadi kosong dan `mv "$TEMP" "$KEYS"` dapat menimpa kunci SSH lain yang sudah ada di `~/.ssh/authorized_keys`.
- **Dampak:** Risiko kehilangan akses SSH lain saat rotasi kunci bila terjadi error baca file.
- **Rekomendasi:** Tangkap exit code eksplisit: `rc=0; /usr/bin/grep -v "$MARKER" "$KEYS" > "$TEMP" || rc=$?; [ "$rc" -le 1 ] || fail "Gagal membaca authorized_keys"`.

#### SR-3. `deploy/authorize-deploy.sh` tidak menolak byte NUL (`\x00`) pada kunci publik hasil decode
- **File & baris:** `deploy/authorize-deploy.sh:37-49`
- **Bukti teknis:** Validasi memeriksa `\r`, `wc -l`, dan byte terakhir `0a`, namun tidak memeriksa byte `\x00`. Saat `PUBKEY="$(/usr/bin/tr -d '\n' < "$RAW_KEY")"` dieksekusi, Bash diam-diam menghapus byte NUL sehingga kunci korup/berisi `\x00` dapat terubah sebelum regex dijalankan.
- **Dampak:** Rendah-menengah karena operator menjalankan skrip secara manual dan regex akhir tetap membatasi format `ssh-ed25519`.
- **Rekomendasi:** Tambahkan pemeriksaan byte NUL pada `$RAW_KEY` (mis. `LC_ALL=C /usr/bin/tr -d '\000' < "$RAW_KEY" | cmp -s - "$RAW_KEY" || fail "Kunci publik memuat byte NUL"`).

#### SR-4. Bagian POSIX/Linux `deploy/test-release.sh` masih `NOT RUN`
- **File & baris:** `deploy/test-release.sh:638-694` (Bagian 2C), `deploy/test-release.sh:698-863` (Bagian 3)
- **Bukti teknis:** Keduanya dilewati di host Windows MSYS2 (tidak ada `/usr/bin/flock` dan tidak ada WSL).
- **Dampak:** Belum ada bukti eksekusi aktual untuk `authorize-deploy.sh` penuh, symlink L-5, `release-command.sh`, `flock`, `install -m 600`, L-4 FD lock, L-6 exit assertions, dan `old_sum`/`new_sum`.
- **Rekomendasi:** Jadikan kelulusan penuh GitHub Actions `Tes SakuStok` (PHP 8.2 & 8.4) sebagai syarat mutlak sebelum merge.

---

### Low

#### SR-5. Uji L-4 hanya memeriksa non-inheritance FD, belum memeriksa induk tetap memegang `flock`
- **File & baris:** `deploy/test-release.sh:798-834`
- **Bukti teknis:** Fake `backup-database.php` dan `remote-release.sh` memeriksa `/proc/self/fd/*`, namun tidak menguji apakah `flock -n "$lock" true` gagal selama anak berjalan (bukti bahwa induk masih memegang kunci eksklusif).
- **Dampak:** Regresi yang melepas lock di induk terlalu cepat tidak akan tertangkap tes ini.
- **Rekomendasi:** Tambahkan pemeriksaan `flock -n` gagal di dalam fake child script (pada Linux CI).

#### SR-6. Uji `arsip berbeda` bergantung implisit pada keberhasilan `fd-check` sebelumnya
- **File & baris:** `deploy/test-release.sh:798, 853`
- **Bukti teknis:** Baris `853` memakai ulang `$fresh_home_dir` dari `fd-check`. Bila `php` tidak tersedia di `PATH`, `fd-check` dilewati dan `arsip berbeda` tidak menemukan `$old_sum`.
- **Dampak:** Tidak berdampak pada Ubuntu CI (PHP selalu terpasang), hanya kerapuhan minor pada lingkungan minimal tanpa PHP.
- **Rekomendasi:** Pastikan `arsip berbeda` selalu menyiapkan `$fresh_home_dir` sendiri atau berada di dalam blok `if [ -n "$php" ]`.

#### SR-7. Regex fingerprint L-3 diuji secara duplikat di `deploy/test-release.sh`
- **File & baris:** `deploy/test-release.sh:628-634`, `.github/workflows/deploy.yml:159`
- **Bukti teknis:** Regex ditulis ulang di `test-release.sh` alih-alih diekstrak dari `deploy.yml`.
- **Dampak:** Bila regex di `deploy.yml` berubah di masa depan, tes tidak otomatis mendeteksi penyimpangan.
- **Rekomendasi:** Ekstrak pola regex langsung dari helper bersama atau dari `deploy.yml`.

#### SR-8. Urutan `octdec()` sebelum validasi regex oktal di `validate-archive.sh`
- **File & baris:** `deploy/validate-archive.sh:105-106`
- **Bukti teknis:** `$size = octdec($sizeRaw)` dipanggil satu baris sebelum `preg_match("/^[0-7]+$/", $sizeRaw)`.
- **Dampak:** Tidak berbahaya pada PHP 8.x karena baris `106` tetap menolak string tidak valid.
- **Rekomendasi:** Pindahkan `preg_match` ke sebelum `octdec` agar lebih bersih.

#### SR-9. Pencocokan `known_hosts` menerima jika salah satu baris cocok
- **File & baris:** `.github/workflows/deploy.yml:166`
- **Bukti teknis:** `awk -v fp="$DEPLOY_HOST_FINGERPRINT" '$2 == fp { found=1 } END { exit !found }'` mengembalikan `0` bila minimal satu baris cocok, walau `DEPLOY_HOST_KEY` secara tidak sengaja memuat baris kunci lain.
- **Dampak:** Rendah karena `DEPLOY_HOST_KEY` dikelola admin di GitHub Variables.
- **Rekomendasi:** Pastikan `DEPLOY_HOST_KEY` hanya berisi satu kunci host atau verifikasi semua baris valid.

#### SR-10. Ketidaksesuaian penomoran komentar Bagian 3 vs "Bagian 4" di laporan
- **File & baris:** `deploy/test-release.sh:696` vs `docs/P0-2_SECURITY_REMEDIATION_REPORT.md`
- **Bukti teknis:** Komentar skrip menyebut `# --- 3. Integrasi release-command.sh`, sedangkan laporan menyebut `Bagian 4`.
- **Dampak:** Administratif/dokumentasi saja.
- **Rekomendasi:** Seragamkan istilah saat pembaruan laporan berikutnya.

---

## 5. Verifikasi Keamanan Git & File

| Pemeriksaan | Status | Bukti |
| --- | --- | --- |
| Branch aktif | **VERIFIED PASS** | `feat/ariq/p0-2-deployment-hardening` |
| `HEAD` = baseline `origin/main` | **VERIFIED PASS** | `77af1c42ed920822268ad7641cd3003740ff21b3` |
| Staging kosong / tidak ada commit baru | **VERIFIED PASS** | `git diff --cached --name-only` kosong |
| 4 dokumen lokal lama utuh (SHA-256) | **VERIFIED PASS** | Identik dengan baseline sebelum audit |
| `docs/P0-2_INDEPENDENT_REVIEW.md` tidak diubah | **VERIFIED PASS** | SHA-256: `2D57E4D3E06F07C51E1D424514C08676ADC28E5A1E7D1181D572469E6AA279F1` |

---

## 6. Keputusan Akhir

**Keputusan: `APPROVE WITH CONDITIONS`**

Remediasi P0-2 **layak diajukan sebagai Pull Request** tanpa memblokir dengan perubahan besar, dengan ketentuan:

### Syarat Wajib (Sebelum Merge / Deploy Produksi)
1. **Lulus penuh GitHub Actions Linux CI** (`Tes SakuStok` PHP 8.2 & 8.4 — termasuk **Bagian 2C** `authorize-deploy.sh` + L-5 dan **Bagian 3** `release-command.sh` + L-4/L-6/`old_sum`/`new_sum` — serta `Audit saldo`).
2. **Pra-pemasangan di server produksi:** pastikan `deploy/validate-archive.sh`, `deploy/release-command.sh`, `deploy/remote-release.sh`, dan `deploy/authorize-deploy.sh` terbaru terpasang di `~/sakustok/deploy/` sebelum deploy otomatis pertama memakai skrip baru.
3. **Verifikasi GitHub Environment `production`:** *deployment branch policy* hanya mengizinkan `main` (dan *required reviewers* bila tersedia).

### Perbaikan Minor Disarankan (Bisa Sebelum Merge atau PR Follow-Up)
- **SR-1:** cek `total_count <= len(runs)` di `deploy/check-ci-runs.py` (atau `--paginate`).
- **SR-2 & SR-3:** tangani exit code `grep -v` (`<= 1`) dan tolak byte NUL di `deploy/authorize-deploy.sh`.
- **SR-5..SR-10:** perkuat assertion induk `flock -n` di `deploy/test-release.sh`, isolasi `fresh_home_dir` pada `arsip berbeda`, rapikan urutan `octdec`, dan seragamkan label Bagian 3.
