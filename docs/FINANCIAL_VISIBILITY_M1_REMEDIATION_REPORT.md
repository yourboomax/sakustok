# SakuStok — Remediasi Financial Visibility M1

26 Desember 2026 · Implementasi dan pengujian lokal. **Belum dikomit, belum di-push, bukan persetujuan produksi.**

## Ringkasan status

| Area | Status |
|---|---|
| Temuan P0/P1 (M1-01, 02, 03, 04, 06) | PASS |
| M1-05 ApprovalGrant dan evidence upaya sebelumnya (opsi A) | PASS, dengan satu konsekuensi operasional terbuka (lihat M1-05) |
| M1-08 penanganan defensif | PASS |
| Paritas angka finansial | PASS |
| Suite SQLite dan MySQL 8.0.30 | PASS |
| Performa | PARTIAL (KPI 30 hari lebih lambat 14–33%, skala besar tetap belum layak) |
| Tes browser | PARTIAL (10 lulus di Edge, 1 NOT RUN) |
| PHP 8.2, MySQL 8.4, MariaDB, PostgreSQL, CI, staging | NOT RUN |
| Kesiapan push branch feature | Siap, menunggu instruksi |

## 1. Baseline Git dan integritas repository

- Root `D:/sakustok/sakustok`, branch `feat/ariq/financial-visibility-m1`.
- HEAD `43dacddbca3187bb449001d2073c708a7b031471` (tidak berubah), base `0e29f3bf5b470c8a011113c6f66373fd10ae5e5b`.
- `main` lokal `14853978…` dan `origin/main` `0e29f3bf…` tidak berubah. URL origin tidak diubah.
- Tidak ada file staged, commit, push, PR, merge, atau deploy.
- Sembilan dokumen untracked terlindungi: SHA-256 identik dengan catatan sebelumnya.
- **Perbedaan dari brief:** `FINANCIAL_VISIBILITY_M1_INDEPENDENT_AUDIT.md` tidak ada di `docs/`. Berkasnya ditemukan di `%APPDATA%\orca\chat-scratch\b0046a2585fb08c79675c4e8d7fcb5fb\`, dan mengaudit HEAD yang sama. Versi itulah yang dipakai.

## 2 dan 4. Temuan yang diperbaiki

### M1-01 — callback duplikat tanpa harga (P0) · PASS
- Bukti sukses terverifikasi dengan harga sama dengan `cost` tetap berlaku sesudah callback susulan tanpa harga.
- Harga non-null yang berbeda → `disputed`.
- Nilai harga yang ada tetapi tidak terbaca (misalnya `"18.800"`) → tetap `unknown`, seperti sebelumnya.
- Callback tanpa harga tidak pernah menjadi bukti harga.
- Untuk transkripsi, trust diperiksa sebelum cabang harga kosong.
- Baris `conflict`, `buyer_mismatch`, atau `expired` diperiksa lebih dulu, juga bila rantai rusak → `disputed`.

### M1-02 — transkripsi legacy `send_state = null` (P1) · PASS
- `null` diterima hanya untuk attempt `operator_transcription`. Jalur verified tetap wajib `started`.
- **Tambahan pengetatan:** status `transcription` kini mensyaratkan baris `dual_control` dari persetujuan `transaction.evidence` yang sah dan sudah dijalankan, terikat ke order, attempt, dan hasil yang sama. Sebelumnya nilai `trust` pada attempt saja sudah cukup.
- `TransactionProcessor` tidak diubah.

### M1-03 — sukses tanpa `finalized_at` (P1) · PASS
- `unfinalizedSuccessCount` dihitung untuk environment aktif dan mode production, di luar periode.
- Dashboard menampilkan alert dan maksimal 5 tautan ke detail admin.
- Tidak ada tanggal buatan dan tidak masuk omzet.

### M1-04 — ledger dan identitas (P1) · PASS

Kontrak ledger dibuktikan lebih dulu dari source dan histori:
- `WalletService::purchase` menulis `-price` dalam transaksi DB yang sama dengan pembuatan pesanan production, sejak commit awal `9d87732`.
- Indeks unik `(reference_type, reference_id, type)` ada sejak awal.
- Semua jalur refund hanya untuk pesanan `failed`.

| Kondisi pada pesanan sukses | Hasil |
|---|---|
| Ada refund | `disputed` |
| Debit beda nominal atau beda akun | `disputed` |
| Debit tidak ada | `unknown` |
| Harga jual ≤ 0 | `unknown` |
| `live` tanpa `buyer_hash` | tidak verified |
| Seller bukan milik produk, supplier `sandbox`, atau SKU berbeda dari request | tidak verified (`unknown`, atau tetap `estimated` bila sudah bertanda estimasi) |
| `evidence_count = 0` dengan baris konflik | `disputed` |
| `evidence_count = 0` tanpa bukti | `unknown` |

Ledger, seller, dan persetujuan dibaca per batch. Jumlah kueri sama untuk 1 dan 8 pesanan berbukti.

**Batas:** pemeriksaan ledger hanya berlaku untuk pesanan yang memang diperiksa (punya bukti atau penanda). Pesanan tanpa bukti sudah `unknown` dan tidak masuk laba, tetapi refund anomali padanya tidak menaikkan statusnya menjadi `disputed`.

### M1-05 — ApprovalGrant dan evidence upaya sebelumnya (P2) · PASS (keputusan: opsi A)
- `executed_at > expires_at` ditolak.
- Grant excess mensyaratkan audit `transaction.excess_cost_reconciled` dengan `approval_id` yang sama. Secara operasional keduanya ditulis dalam satu transaksi.
- **Keputusan opsi A:** evidence `buyer_mismatch` atau `expired` pada upaya mana pun milik pesanan yang sama, termasuk upaya yang sudah gagal, menolak rekonsiliasi excess-cost.
- `TransactionProcessor::excessCost()` memeriksa klasifikasi itu sebelum menyaring upaya pemenang. `reconcileExcessCost()` menghitung ulang di bawah kunci, sehingga grant yang sudah disetujui tidak bisa melewatinya. Tidak ada bypass atau override.
- Query evidence tetap dibatasi ke upaya milik pesanan tersebut. Evidence pesanan lain tidak berpengaruh.
- `FinancialReport` diselaraskan: pesanan pending di atas `max_cost` dengan evidence ditolak tampil **Sengketa** di antrean, dengan alasan "Bukti pemasok ditolak, biaya tidak dapat direkonsiliasi". Di ringkasan tetap dihitung `held`, sehingga rumus uang tidak berubah. Pesanan sukses dengan evidence tersebut pada upaya mana pun tetap `disputed`.
- Dual-control, approval, MAC, HMAC, hash chain, dan binding tidak diubah.

**Konsekuensi yang harus diputuskan sebelum produksi:** pesanan pending yang rekonsiliasinya ditolak oleh aturan ini **tidak punya jalur penyelesaian di aplikasi**. Refund mensyaratkan status `failed`, bukti alternatif mensyaratkan attempt non-sukses, dan `transaction.resolve` mensyaratkan status non-pending. Dana member tetap terdebit dan pesanan tetap pending tanpa batas waktu. Ini perlu alur resolusi operator (dengan dual-control) sebagai pekerjaan terpisah.

### M1-06 — throttle dan paginasi (P1) · PASS
- `throttle:30,1,admin-finance` pada `admin.index` dan `admin.reconciliation` (kuota bersama).
- `cost_page` maksimal 200. Nilai di luar batas ditolak validasi sebelum kueri laporan.
- Halaman 200 tidak menawarkan halaman berikutnya dan meminta rentang tanggal dipersempit.
- Middleware admin, 2FA, dan no-store tidak berubah.

### M1-08 — kueri defensif (P2) · PASS
- Baris yang hilang di antara kueri dilewati.
- Seluruh log `transaction.review_required` diperiksa.
- Catatan: di bawah READ COMMITTED kueri tetap bisa melihat keadaan yang berbeda. Penanganannya fail-closed, bukan snapshot tunggal. PostgreSQL perlu validasi tersendiri.

## 3. File yang berubah

| File | + / − |
|---|---|
| `app/Actions/AdminPanel.php` | 1 / 1 |
| `app/Services/ApprovalGrant.php` | 38 / 7 |
| `app/Services/FinancialReport.php` | 165 / 39 |
| `app/Services/TransactionProcessor.php` | 3 / 4 |
| `resources/views/admin/index.blade.php` | 11 / 0 |
| `resources/views/admin/reconciliation.blade.php` | 4 / 1 |
| `routes/admin.php` | 2 / 2 |
| `tests/Feature/AdminAnnouncementsAndFinanceTest.php` | 34 / 0 |
| `tests/Feature/ExcessCostTest.php` | 102 / 0 |
| `tests/Feature/FinancialReportTest.php` | 339 / 1 |
| `tests/Feature/PerformanceRegressionTest.php` | 3 / 2 |

Dua perubahan pada tes lama perlu dilihat reviewer:
- Fixture yang membuat pesanan sukses lewat insert manual kini diberi debit dompet dan SKU seller yang benar. Angka ekspektasi tidak diubah.
- Batas kueri dashboard naik dari 10 menjadi 11 karena satu `COUNT` anomali.

## 5. Regression test

28 kasus baru (21 remediasi awal dan 7 untuk M1-05 opsi A). Seluruhnya lulus di SQLite dan MySQL.

Kasus M1-05 di `ExcessCostTest`: evidence `buyer_mismatch` dan `expired` pada upaya sebelumnya ditolak; grant yang sudah ada tidak bisa melewati penolakan (kasus `expired` ditolak karena TTL persetujuan sudah habis saat evidence menjadi kedaluwarsa); upaya sebelumnya yang bersih mengikuti kebijakan normal dan evidence pesanan lain tidak berpengaruh; laporan tetap menampilkan sengketa. Sebelum perbaikan, 3 dari kasus ini gagal.

- Pada **kode lama** (salinan scratch), `FinancialReportTest` dan `AdminAnnouncementsAndFinanceTest` menghasilkan 14 gagal dari 40. Tes baru yang lulus di kode lama adalah tes penjaga untuk perilaku fail-closed yang sudah benar.
- Satu pemeriksaan (audit rekonsiliasi yang hilang) hanya berjalan di SQLite karena memerlukan DDL trigger.

## 6. Paritas finansial

Pengukuran diulang pada kode final sesudah M1-05 (100k dengan 10% dan 80%): seluruh hash kembali identik.

Pada data benchmark yang sah, hash seluruh hasil (`summary` dan isi antrean) **identik** antara kode lama dan kode final, pada 4 dataset × 4 skenario. Satu-satunya beda yang disengaja: halaman 200 tidak lagi menandai "ada halaman berikutnya".

Pada data anomali, hasil memang berubah sesuai temuan.

**Perhatian sebelum deploy:** pesanan historis yang melanggar invarian (tanpa debit, SKU seller berubah langsung di DB, dan sebagainya) akan pindah dari verified ke `unknown`/`disputed`. Jalankan pemeriksaan ledger pada data nyata lebih dulu.

## 7. Hasil suite

PHP 8.4.12, PHPUnit 11.5.58.

| Suite | Tes | Assertion | Gagal | Dilewati |
|---|---:|---:|---:|---:|
| SQLite penuh | 1.313 | 12.289 | 0 | 53 |
| MySQL 8.0.30 disposable penuh | 1.313 | 13.290 | 0 | 12 |

| Kelompok | Hasil |
|---|---|
| FinancialReport 29, AdminAnnouncementsAndFinance 11, ExcessCost 57, DualControl 35, EvidenceIntegrity 13, RefundAuthorization 25, PerformanceRegression 4 | PASS di kedua database |
| TransactionConcurrency 34, WalletRace 6, TripayRace 2 | PASS di MySQL |
| Tes browser (filter 21 tes, termasuk 11 yang dilewati suite penuh) | 20 PASS di Edge headless lewat shim; 1 NOT RUN, `MemberBrowserTest::test_cancel_keeps_balance_and_confirm_submits_only_once` (Playwright tidak dapat meluncurkan shim `.bat`; halaman konfirmasi pembelian tidak diubah). Chrome tidak terpasang |
| `php -l`, Pint, `composer validate --strict`, build Vite, `git diff --check` | PASS |

Pint pada `routes/admin.php` gagal karena gaya yang sudah ada di HEAD, sehingga tidak diubah.

## 8. Benchmark

MySQL 8.0.30 disposable (buffer pool 256 MiB, tanpa binlog), PHP 8.4.12, Windows. 200.000 `audit_logs`, pending 1%, debit dompet untuk semua pesanan. "Hari ini" seluruhnya terverifikasi. Tabel ini diukur sebelum perubahan M1-05. Satu kali ukur per sel; derau mesin ini besar (antrean 500k/80% pernah terukur 8,7 dan 14,7 detik).

Format: detik wall, **lama → final**.

| Skenario | 100k, 10% | 100k, 80% | 500k, 10% | 500k, 80% |
|---|---|---|---|---|
| KPI 30 hari | 9,5 → 11,5 | 48,5 → 57,3 | 44,7 → 57,5 | 361,8 → 412,6 |
| KPI hari ini | 2,3 → 2,8 | 2,8 → 3,2 | 13,9 → 15,1 | 19,1 → 24,8 |
| Antrean 30 hari, hal. 1 | 1,5 → 1,8 | 2,2 → 1,5 | 12,1 → 14,3 | 15,7 → 14,7 |
| Antrean kosong hari ini | 2,5 → 2,6 | 2,7 → 2,9 | 16,9 → 16,5 | 21,2 → 21,9 |

| Metrik (500k) | Lama | Final |
|---|---:|---:|
| Kueri KPI 30 hari | 2.501 | 3.502 |
| Kueri KPI hari ini | 86 | 121 |
| Kueri antrean kosong | 837 | 247 |
| SQL / CPU PHP, KPI 30 hari, 80% | 78,6 / 285,6 d | 93,8 / 322,2 d |
| Peak memory PHP, KPI 30 hari | 80 MiB | 80 MiB |

**Regresi yang perlu diketahui:** KPI 30 hari lebih lambat 14–33%. Penyebabnya pemeriksaan baru M1-04: kueri ledger dan seller per batch, pencarian bukti yatim, dan klasifikasi tambahan. Menghilangkannya berarti menghilangkan pemeriksaan.

Ulangan pada kode final (100k, KPI 30 hari): 10% → 10,2 → 12,7 detik; 80% → 50,6 → 67,3 detik (+33%). Jumlah kueri sama dengan sebelum M1-05, sehingga selisih dengan tabel di atas kemungkinan derau mesin, tetapi belum dibuktikan.

Keputusan optimasi berdasarkan pengukuran:

| Usulan | Keputusan |
|---|---|
| `CASE WHEN evidence_count = 0` membungkus subkueri penanda dan bukti yatim | **Dipakai.** `EXPLAIN ANALYZE`: 500.000 → 100.000 pencarian pada data 80%; antrean 30 hari sempat 20,8 d tanpa ini |
| `EXISTS review_required` untuk pending di antrean | **Dipakai** |
| Chunk antrean 100 lalu 500 | **Dipakai.** Median 7 kali: 3,97 → 3,45 d, 240 → 58 kueri (100k), +4 MiB |
| Menghapus re-fetch PK transaksi | **Ditolak.** Tidak ada keuntungan waktu, memory +4–6 MiB |
| Penanda audit lewat kueri batch | **Ditolak.** +4,1 d dan +90 kueri pada 100k |
| Unbuffered PDO | **Tidak dipakai.** Klasifikasi menjalankan kueri lain selagi cursor terbuka |

Peak memory adalah angka PHP (`memory_get_peak_usage`), bukan RSS proses. Halaman `/admin` pada volume ratusan ribu transaksi per 30 hari **tetap akan timeout**, sebelum maupun sesudah perubahan ini.

## 9. Migrasi

32 berkas migrasi sebelum dan sesudah. Tidak ada schema, cache finansial, atau workflow deployment yang berubah.

## 10. Keamanan dan read-only

- Verifikasi MAC, HMAC, enkripsi, hash chain, evidence binding, dan approval tidak dikurangi.
- Laporan hanya membaca. Tidak ada penulisan saldo, status, audit, atau konsumsi persetujuan.
- Tautan anomali mengarah ke route admin yang sudah dilindungi.
- Tidak ada akses produksi atau panggilan Digiflazz/TriPay nyata.
- Tes dan benchmark memakai SQLite memory, serta MySQL sekali pakai di loopback yang datanya sudah dihapus.

## 11. Belum terselesaikan

1. Pesanan pending dengan evidence ditolak di atas `max_cost` tidak punya jalur penyelesaian (M1-05).
2. Latensi skala besar.
3. Pesanan bertanda `estimated` dengan pemetaan seller tidak cocok tetap masuk laba sementara.
4. Refund anomali pada pesanan tanpa bukti tetap berlabel `unknown`.
5. PHP 8.2, MySQL 8.4, MariaDB, PostgreSQL, CI GitHub, dan staging belum diuji.

## 12. Rekomendasi M2

Diukur lebih dulu, dengan desain dan persetujuan terpisah:
1. Indeks `(environment, mode, status, finalized_at)`. `EXPLAIN` masih membaca seluruh baris berstatus sukses.
2. Paginasi keyset untuk antrean.
3. Proyeksi kepastian biaya bersegel HMAC atau rollup harian tersegel, dengan verifikasi latar belakang. Ini satu-satunya jalan menghindari verifikasi ulang ratusan ribu bukti per request.

## 13. Kelayakan review manusia

**Layak diajukan untuk independent human code review.** P0/P1 sudah diperbaiki, regression test lulus, angka pada data sah tidak berubah, dan verifikasi kriptografi tidak dilemahkan.

**Belum layak produksi**, terutama untuk volume besar. Reviewer sebaiknya menilai pengetatan jalur transkripsi, perpindahan pesanan anomali ke `unknown`/`disputed`, dan konsekuensi operasional M1-05.

## 14. Audit akhir repository

- Tidak ada migrasi baru dan tidak ada perubahan di `database/`, `.github/`, `deploy/`, `config/`, atau berkas composer/npm.
- `origin/main` di GitHub tetap `0e29f3bf…`. Branch `feat/ariq/financial-visibility-m1` belum ada di remote.
- Sembilan dokumen terlindungi utuh (SHA-256 cocok).
- Pemindaian diff tidak menemukan kredensial atau data sensitif.
- GET dashboard tetap read-only.
- Push ke `feat/**` hanya memicu workflow `wallet.yml`. `deploy.yml` mensyaratkan push ke `main`.

## 15. Commit yang direkomendasikan (belum dibuat)

1. `fix: harden financial report verification, bounds, and anomaly reporting`: `FinancialReport.php`, `ApprovalGrant.php`, `AdminPanel.php`, `routes/admin.php`, dua view admin, `FinancialReportTest.php`, `AdminAnnouncementsAndFinanceTest.php`, `PerformanceRegressionTest.php`.
2. `fix: block excess cost reconciliation on rejected evidence from any attempt`: `TransactionProcessor.php`, `ExcessCostTest.php`. Bagian laporan untuk pending Sengketa ada di commit 1 karena hunk-nya saling terkait, sehingga tes commit 2 membutuhkan commit 1.
3. `docs: record M1 remediation and validation`: berkas ini.
