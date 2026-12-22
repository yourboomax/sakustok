# Second Independent Review — SakuStok P0-2 Security Remediation

## Verifikasi lokal 22 Desember 2026

Basis integrasi `294b5a023110f1ecd26cd00d89825f65efb608cd`. Perubahan hanya di branch lokal. Push, PR, merge dan deploy menunggu persetujuan.

| Status | Lingkup | Hasil |
| --- | --- | --- |
| PASS | PHP Laragon 8.4.12 dan SQLite in-memory | 619 lulus, 7.480 assertion, termasuk `ReleaseRunbookTest` |
| PASS | Git Bash, `deploy/test-release.sh:75-724` | Rebuild, ekstraksi dan manifest, 102 kasus negatif validator, 24 kasus gerbang CI, 5 pemeriksaan fingerprint |
| PASS | Salinan scratch dari `deploy/test-release.sh:731-846` | 20 pemeriksaan dengan HOME sementara, tanpa flock, izin POSIX dan symlink |
| PASS | Validasi statis | 7 skrip Bash, 3 YAML, 1 helper dan 5 blok Python, git diff --check |
| FAIL | Tidak ada | 0 kegagalan |
| NOT RUN | 9 tes PHP | 5 memerlukan Chrome, 4 memerlukan MySQL InnoDB |
| NOT RUN | Ubuntu CI | Bagian 2C dan 3 lengkap di `deploy/test-release.sh:726-884,886-1076`, matriks PHP 8.2 dan 8.4 serta Audit saldo |

## Catatan review 21 Desember 2026

Keputusan historis `APPROVE WITH CONDITIONS` berlaku pada snapshot sebelum integrasi. Bukti dan rekomendasi di bawah merekam perilaku saat review. Rujukan baris menunjuk ke perbaikan terkini. Lihat [status remediasi](P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md) untuk tindak lanjut. Hasil lokal di atas berasal dari pengujian integrasi dan tidak menyatakan adanya review independen baru.

## Cakupan audit sebelum integrasi

- **Fitur PR #60 yang tetap utuh:** `SOURCE_DATE_EPOCH`, `--out DIR`, `unset _GNU_SOURCE`, `PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"`, pesan `old_sum`/`new_sum`, arsip GNU tar deterministik, `public/build` + `manifest.json`, idempotency, `flock` (`schedule-run.lock` & `release-command.lock`), atomic write (`mktemp` + `install -m 600` + `mv`), SSH fingerprint pinning, `environment: production`, dan `concurrency: deploy-production`.
- **Audit *false positive* terhadap seluruh repository:** pemeriksaan simulasi terhadap **462 file tracked** pada baseline `77af1c4` menghasilkan **`FALSE_POSITIVES=[]` (0 file valid tertolak)**.

---

## Hasil historis dan cakupan terkini

- **Perbandingan jumlah uji di `deploy/test-release.sh`:**
  - `bad_cases`: **84** kasus
  - `expect_reject(...)` langsung (envelope, checksum, EOF, izin, oversize): **18** kasus
  - Total kasus negatif validator: **`102`** (**VERIFIED PASS**)
  - Unit test `deploy/check-ci-runs.py`: 16 panggilan saat review, 24 setelah integrasi (PASS)
- **Probe adversarial tambahan pada `deploy/check-ci-runs.py` (9 kasus):**
  - 8/9 ditolak fail-closed (`rc=1`).
  - **1/9 lolos (`rc=0`)**: `total_count=150` dengan hanya 2 run di `workflow_runs` (**SR-1**).

## Temuan saat review kedua

### Critical / High
*Tidak ada temuan `Critical` atau `High`.*

---

### Medium

#### SR-1. Tidak ada pagination API maupun pemeriksaan `total_count` pada pemeriksaan CI
- Lokasi perbaikan saat ini di `deploy/check-ci-runs.py:30-73`.
- **Bukti teknis:** Workflow hanya meminta halaman pertama (`per_page=100`). Probe langsung membuktikan `deploy/check-ci-runs.py` mengembalikan **`rc=0`** untuk payload `{"total_count": 150, "workflow_runs": [ok1, ok2]}` tanpa menolak data yang terpotong.
- **Dampak:** Secara praktis kecil untuk satu SHA, tetapi bila suatu SHA memiliki >100 workflow run, run terbaru dapat terpotong sehingga melanggar prinsip *fail-closed*.
- **Rekomendasi:** Di `deploy/check-ci-runs.py`, tolak jika `total_count` bertipe int dan `total_count > len(runs)` (atau gunakan `gh api --paginate --slurp` dan gabungkan `workflow_runs`).

#### SR-2. `grep -v "$MARKER" "$KEYS" > "$TEMP" || true` menelan error IO/permission
- Lokasi perbaikan saat ini di `deploy/authorize-deploy.sh:71-107`.
- **Bukti teknis:** `grep -v` mengembalikan exit code `1` bila tidak ada baris yang cocok, namun `>= 2` bila gagal membaca `$KEYS` (error IO/permission). Penggunaan `|| true` menelan exit code `>= 2` sehingga `$TEMP` menjadi kosong dan `mv "$TEMP" "$KEYS"` dapat menimpa kunci SSH lain yang sudah ada di `~/.ssh/authorized_keys`.
- **Dampak:** Risiko kehilangan akses SSH lain saat rotasi kunci bila terjadi error baca file.
- **Rekomendasi:** Tangkap exit code eksplisit: `rc=0; /usr/bin/grep -v "$MARKER" "$KEYS" > "$TEMP" || rc=$?; [ "$rc" -le 1 ] || fail "Gagal membaca authorized_keys"`.

#### SR-3. `deploy/authorize-deploy.sh` tidak menolak byte NUL (`\x00`) pada kunci publik hasil decode
- Lokasi perbaikan saat ini di `deploy/authorize-deploy.sh:32-69`.
- **Bukti teknis:** Validasi memeriksa `\r`, `wc -l`, dan byte terakhir `0a`, namun tidak memeriksa byte `\x00`. Saat `PUBKEY="$(/usr/bin/tr -d '\n' < "$RAW_KEY")"` dieksekusi, Bash diam-diam menghapus byte NUL sehingga kunci korup/berisi `\x00` dapat terubah sebelum regex dijalankan.
- **Dampak:** Rendah-menengah karena operator menjalankan skrip secara manual dan regex akhir tetap membatasi format `ssh-ed25519`.
- **Rekomendasi:** Tambahkan pemeriksaan byte NUL pada `$RAW_KEY` (mis. `LC_ALL=C /usr/bin/tr -d '\000' < "$RAW_KEY" | cmp -s - "$RAW_KEY" || fail "Kunci publik memuat byte NUL"`).

#### SR-4. Bagian POSIX/Linux `deploy/test-release.sh` masih `NOT RUN`
- Lokasi perbaikan saat ini di `deploy/test-release.sh:23-29,726-884,886-1076`.
- **Bukti teknis:** Keduanya dilewati di host Windows MSYS2 (tidak ada `/usr/bin/flock` dan tidak ada WSL).
- **Dampak:** Belum ada bukti eksekusi aktual untuk `authorize-deploy.sh` penuh, symlink L-5, `release-command.sh`, `flock`, `install -m 600`, L-4 FD lock, L-6 exit assertions, dan `old_sum`/`new_sum`.
- **Rekomendasi:** Jadikan kelulusan penuh GitHub Actions `Tes SakuStok` (PHP 8.2 & 8.4) sebagai syarat mutlak sebelum merge.

---

### Low

#### SR-5. Uji L-4 hanya memeriksa non-inheritance FD, belum memeriksa induk tetap memegang `flock`
- Lokasi perbaikan saat ini di `deploy/test-release.sh:987-1038`.
- **Bukti teknis:** Fake `backup-database.php` dan `remote-release.sh` memeriksa `/proc/self/fd/*`, namun tidak menguji apakah `flock -n "$lock" true` gagal selama anak berjalan (bukti bahwa induk masih memegang kunci eksklusif).
- **Dampak:** Regresi yang melepas lock di induk terlalu cepat tidak akan tertangkap tes ini.
- **Rekomendasi:** Tambahkan pemeriksaan `flock -n` gagal di dalam fake child script (pada Linux CI).

#### SR-6. Uji `arsip berbeda` bergantung implisit pada keberhasilan `fd-check` sebelumnya
- Lokasi perbaikan saat ini di `deploy/test-release.sh:1040-1069`.
- **Bukti teknis:** Baris `853` memakai ulang `$fresh_home_dir` dari `fd-check`. Bila `php` tidak tersedia di `PATH`, `fd-check` dilewati dan `arsip berbeda` tidak menemukan `$old_sum`.
- **Dampak:** Tidak berdampak pada Ubuntu CI (PHP selalu terpasang), hanya kerapuhan minor pada lingkungan minimal tanpa PHP.
- **Rekomendasi:** Pastikan `arsip berbeda` selalu menyiapkan `$fresh_home_dir` sendiri atau berada di dalam blok `if [ -n "$php" ]`.

#### SR-7. Regex fingerprint L-3 diuji secara duplikat di `deploy/test-release.sh`
- Lokasi perbaikan saat ini di `deploy/test-release.sh:696-724`.
- **Bukti teknis:** Regex ditulis ulang di `test-release.sh` alih-alih diekstrak dari `deploy.yml`.
- **Dampak:** Bila regex di `deploy.yml` berubah di masa depan, tes tidak otomatis mendeteksi penyimpangan.
- **Rekomendasi:** Ekstrak pola regex langsung dari helper bersama atau dari `deploy.yml`.

#### SR-8. Urutan `octdec()` sebelum validasi regex oktal di `validate-archive.sh`
- Lokasi perbaikan saat ini di `deploy/validate-archive.sh:104-109`.
- **Bukti teknis:** `$size = octdec($sizeRaw)` dipanggil satu baris sebelum `preg_match("/^[0-7]+$/", $sizeRaw)`.
- **Dampak:** Tidak berbahaya pada PHP 8.x karena pemeriksaan format tetap menolak string tidak valid.
- **Rekomendasi:** Pindahkan `preg_match` ke sebelum `octdec` agar lebih bersih.

#### SR-9. Pencocokan `known_hosts` menerima jika salah satu baris cocok
- Lokasi perbaikan saat ini di `deploy/verify-host-fingerprint.sh:22-37`.
- **Bukti teknis:** `awk -v fp="$DEPLOY_HOST_FINGERPRINT" '$2 == fp { found=1 } END { exit !found }'` mengembalikan `0` bila minimal satu baris cocok, walau `DEPLOY_HOST_KEY` secara tidak sengaja memuat baris kunci lain.
- **Dampak:** Rendah karena `DEPLOY_HOST_KEY` dikelola admin di GitHub Variables.
- **Rekomendasi:** Pastikan `DEPLOY_HOST_KEY` hanya berisi satu kunci host atau verifikasi semua baris valid.

#### SR-10. Ketidaksesuaian penomoran komentar Bagian 3 vs "Bagian 4" di laporan
- Lokasi perbaikan saat ini di `deploy/test-release.sh:726-884,886-1076`.
- **Bukti teknis:** Komentar skrip menyebut `# --- 3. Integrasi release-command.sh`, sedangkan laporan menyebut `Bagian 4`.
- **Dampak:** Administratif/dokumentasi saja.
- **Rekomendasi:** Seragamkan istilah saat pembaruan laporan berikutnya.

---

### Syarat Wajib (Sebelum Merge / Deploy Produksi)
1. **Lulus penuh GitHub Actions Linux CI** (`Tes SakuStok` PHP 8.2 & 8.4 — termasuk **Bagian 2C** `authorize-deploy.sh` + L-5 dan **Bagian 3** `release-command.sh` + L-4/L-6/`old_sum`/`new_sum` — serta `Audit saldo`).
2. **Pra-pemasangan di server produksi:** pastikan `deploy/validate-archive.sh`, `deploy/release-command.sh`, `deploy/remote-release.sh`, dan `deploy/authorize-deploy.sh` terbaru terpasang di `~/sakustok/deploy/` sebelum deploy otomatis pertama memakai skrip baru.
3. **Verifikasi GitHub Environment `production`:** *deployment branch policy* hanya mengizinkan `main` (dan *required reviewers* bila tersedia).
