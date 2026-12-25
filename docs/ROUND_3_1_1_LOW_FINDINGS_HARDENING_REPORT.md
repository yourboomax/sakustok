# SakuStok | Ronde 3.1.1, penutupan tiga temuan LOW

**Status: PASS** untuk R31-L1, R31-L2 dan R31-L3 dalam lingkup brief, berdasarkan bukti lokal. Ini bukan persetujuan staging, soft launch atau produksi. MySQL 8.4, PHP 8.2, browser dan CI belum dijalankan (bagian 8).

## 1. Baseline dan keamanan Git

- Repository `sakustok`, branch `feat/ariq/round-3-1-production-hardening`.
- HEAD awal `d823a92fdfc9f5f75b9049db82a97b613f90d36c`, base `14853978d70b033e2ddf8cdc859e4140bee5f0ff`. Keduanya sesuai brief.
- Awal pekerjaan: tanpa perubahan tracked atau staged, `git diff --check` bersih, 9 berkas untracked lokal. SHA-256 kesembilannya dicatat di luar repository dan dicocokkan lagi pada akhir pekerjaan.
- Staging selalu per berkas. Tidak ada push, PR, merge, deploy, perubahan remote, identitas Git, `.env` atau migrasi. Commit lama tidak ditulis ulang.

## 2. R31-L1, deteksi kontak pada SN

Berkas: `app/Services/Suppliers/SerialNumber.php`.

| Celah | Perbaikan |
|---|---|
| Host dan port tanpa `/`, `?`, `#` (`toko.example:8080`) | `HOST_PATH` menerima port 1 sampai 5 digit yang tidak diikuti huruf atau angka. TLD tetap wajib huruf, sehingga jam dan referensi angka bukan host. |
| Domain bertingkat berlabel satu huruf (`a.b.com`) | `DOMAIN` menerima dua label atau lebih di depan TLD umum. `DOMAIN` diperiksa pada salinan utuh, sebelum `withoutCustomerInitials()` menyamarkan segmen nama. |
| Label kontak pada posisi nama PLN (`/ADMIN/`, `/CP/`, `/CS TOKO/`) | `plnToken()` menolak segmen nama yang diawali CS, WA, CP, ADMIN, TELP, TLP, TELEPON atau DM sebagai kata utuh. |

SN asli tidak diubah. Tes: `tests/Unit/SerialNumberTest.php`, dua penyedia data baru (kontak dan sah), masing-masing pada game, voucher, pulsa, data dan ppob. Sebelum perbaikan, 20 kasus kontak gagal dan seluruh fixture sah lulus. Sesudahnya 209 tes, 654 assertion, lulus. Assertion lama tidak diubah.

**Batas yang diketahui (diuji langsung, bukan ditutup):**

- Positif palsu baru: teks berbentuk `huruf.huruf:angka` dengan 1 sampai 5 digit kini ditahan sebagai `contact`, misalnya `No.Ref:12345` atau `Ref.ID:98765`. Status ini dapat dilepas dua admin. Pantau antrean tinjauan untuk SN pemasok berbentuk ini.
- Masih lolos: `a.b.co` dan domain bertingkat ber-TLD dua huruf lain dengan label pendek (tidak dapat dibedakan dari inisial), `x.ai` (satu label satu huruf), domain ber-TLD tak umum tanpa port atau path (`toko.example`).
- Pada segmen nama PLN, `IG` dan `HP` sengaja tidak dianggap label karena dapat berupa inisial nama. Label yang bukan di awal segmen (`TOKO CS`, `BUDI ADMIN`) juga lolos.
- Sebaliknya, nama yang diawali `DM` sebagai kata utuh (`DM SURYA`) kini ditahan bila token PLN memuat kelompok berbentuk nomor ponsel.

## 3. R31-L2, batas atas harga pemasok

Berkas: `app/Services/TransactionProcessor.php`, `providerPrice()`. Integer dan string kini sama-sama dibatasi 999999999999999. Aturan parsing string tidak berubah.

**Perubahan perilaku yang perlu diketahui reviewer:** sebelumnya integer di atas batas dianggap harga sah yang melebihi `max_cost`, sehingga pesanan ditahan `pending`. Sekarang nilainya tidak terverifikasi, sama dengan perlakuan bentuk string selama ini: pesanan `success`, `cost` tetap estimasi, `needs_review` aktif, alasan `price: unverified`. Akibatnya SN dan webhook sukses diteruskan sesuai kebijakan sukses biasa, dan rekonsiliasi biaya lebih tidak tersedia untuk pesanan tersebut. Debit reseller, refund dan arti `max_cost` tidak berubah.

Tes:

- `tests/Feature/ExcessCostTest.php`: tabel nilai batas (maksimum, maksimum + 1, `PHP_INT_MAX`, nol, negatif, float, string kosong, format tidak sah, angka sangat besar) dan callback dengan harga JSON berbentuk angka serta string.
- `tests/Feature/TransactionHardeningTest.php`: tambahan kasus ujung ke ujung pada jalur kirim.
- Sebelum perbaikan, 6 kasus gagal. Sesudahnya ExcessCostTest 50 tes (241 assertion) dan TransactionHardeningTest 81 tes (703 assertion) lulus.

## 4. R31-L3, kegagalan 2FA pada sesi dengan peran usang

Berkas: `app/Services/TwoFactorGate.php`, `accountChange()`. Peran sesi tidak lagi memilih jalur. Di dalam transaksi, sesudah baris akun dikunci, peran pada baris itu menentukan pemeriksaan batas, sandi dan TOTP. Sesudah transaksi dibatalkan:

- `TwoFactorFailed` dicatat satu kali lewat `failed()` (pembatas akun dan IP serta `auth.two_factor_failed.account`).
- Penolakan karena batas dicatat sebagai `auth.two_factor_limited`.
- Kesalahan sandi dan validasi lain tidak dihitung.

Member tidak terkena pembatas 2FA. Perubahan ini berlaku juga untuk pembaruan profil karena memakai `accountChange()` yang sama. Jalur profil tidak mendapat tes peran usang tersendiri.

Tes: `tests/Feature/Auth/PasswordUpdateTest.php` (sesi member usang tanpa OTP, OTP salah dan benar, batas tercapai untuk sesi usang dan sesi admin, hitungan tepat satu, sandi salah, member saat batas IP penuh) dan `tests/Feature/TransactionConcurrencyTest.php` (promosi dan perubahan sandi dari proses terpisah, dengan aktor baru di `tests/transaction-actor.php`). Sebelum perbaikan, 5 kasus PasswordUpdateTest dan kasus konkurensi tanpa OTP gagal. Sesudahnya lulus.

Pembatas tetap bersifat periksa lalu catat, sama seperti sebelum ronde ini: pencatatan terjadi sesudah kunci baris dilepas. Permintaan yang datang bersamaan di sekitar ambang dapat melampauinya sedikit.

## 5. Ringkasan commit

| Commit | Isi |
|---|---|
| `00d8696` | `fix: close remaining serial number contact bypasses` |
| `8c72826` | `fix: enforce consistent provider price integer ceiling` |
| `e455ddc` | `security: account for stale-role admin 2FA failures` |
| berikutnya | Laporan ini |

## 6. Bukti pengujian

| Pemeriksaan | Tes | Assertion | Skip | Hasil |
|---|---:|---:|---:|---|
| SQLite lengkap, `--fail-on-incomplete --fail-on-warning` | 1.274 | 11.968 | 53 | PASS, 0 gagal, 0 error |
| InnoDB TransactionConcurrencyTest | 34 | 678 | 0 | PASS |
| InnoDB WalletRaceTest | 6 | 197 | 0 | PASS |
| InnoDB TripayRaceTest dan WebhookRaceTest | 19 | 214 | 0 | PASS |
| InnoDB ExcessCostTest | 50 | 241 | 0 | PASS |
| InnoDB TransactionHardeningTest | 81 | 703 | 0 | PASS |
| InnoDB PasswordUpdateTest | 14 | 113 | 0 | PASS |
| InnoDB PasswordResetTest | 5 | 12 | 0 | PASS |
| InnoDB AdminTwoFactorTest | 16 | 390 | 0 | PASS |
| InnoDB AdminCredentialTest | 4 | 22 | 0 | PASS |

Total InnoDB 229 tes, 2.570 assertion. SerialNumberTest termasuk dalam SQLite lengkap.

53 skip SQLite: TransactionConcurrencyTest 34, WalletRaceTest 6 dan TripayRaceTest 2 (ketiganya lulus di InnoDB), MemberBrowserTest 9, OperationalPagesTest 1 dan SellerComparisonTest 1 (browser, NOT RUN).

Pemeriksaan lain: `php -l` pada 9 berkas PHP yang berubah, Pint `--test` pada berkas yang sama, `composer validate --strict`, `npm run build` (63 modul) dan `git diff --check`, semuanya lulus.

## 7. Versi lingkungan

Windows 11, PHP 8.4.12, Laravel 12.77.0, PHPUnit 11.5.58, Composer 2.8.9, Node 24.21.0, npm 11.19.0. SQLite `:memory:`. MySQL **8.0.30** InnoDB, REPEATABLE-READ, binary log aktif, `log_bin_trust_function_creators=1`, instance disposable pada loopback dengan data di luar repository, dimatikan sesudah tes. Provider dan endpoint palsu.

## 8. NOT RUN

- MySQL 8.4. Ronde 3.1 memakai 8.4.3, tetapi binary server itu tidak lagi tersedia di mesin ini. Hasil 8.0.30 tidak menggantikannya.
- PHP 8.2, MariaDB, PostgreSQL.
- Tes browser (11 kasus).
- GitHub Actions. Tidak ada push.
- `composer audit`.
- Suite InnoDB di luar tabel bagian 6.

## 9. Jaminan Ronde 3.1 yang dipertahankan

Kode `transaction.reconcile_excess_cost`, maker/checker, konsumsi TOTP, MAC dan grant persetujuan, verifikasi bukti pemasok, debit reseller, otorisasi refund, integritas ledger, pelepasan SN, deduplikasi webhook, isolasi H2H admin, pencabutan sesi admin dan migrasi tidak disunting. Satu-satunya dampak perilaku pada jalur keuangan adalah batas harga di bagian 3.

## 10. Integritas Git akhir

Tiga commit implementasi ditambah commit laporan di atas `d823a92`. Sembilan berkas untracked awal tetap ada dengan SHA-256 yang sama. Tidak ada migrasi, `.env`, rahasia, dump atau berkas QA yang ikut commit. Hash commit laporan dan keluaran Git akhir disampaikan pada serah terima karena tidak dapat dimuat dalam berkas yang di-commit.

## 11. Rekomendasi audit ulang

Fokuskan pemeriksaan independen pada:

1. Keputusan produk atas perubahan perilaku harga di atas 15 digit (bagian 3).
2. Positif palsu `huruf.huruf:angka` dibandingkan contoh SN pemasok nyata.
3. Celah SN yang masih tercatat di bagian 2.
4. Pemindahan pemeriksaan batas 2FA ke dalam transaksi pada `accountChange()`.
5. Menjalankan CI PHP 8.2 dan 8.4 dengan MySQL 8.4 sebelum merge.
