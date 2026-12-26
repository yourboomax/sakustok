# P0-A: Financial Visibility Performance Optimization

Tanggal: 26 Desember 2026. Lingkup: implementasi dan validasi lokal. Tidak ada commit, push, PR, merge, atau deploy.

## 1. Ringkasan eksekutif

- P0-A diimplementasikan: kueri jurnal audit per batch (disebut Q3 dalam audit performa) di `FinancialReport` kini memberi petunjuk indeks `audit_subject_action` pada MySQL, MariaDB, dan SQLite. PostgreSQL dan SQL Server tidak diberi petunjuk.
- Hasil laporan finansial identik sebelum dan sesudah pada semua skenario yang diukur.
- Di MySQL 8.0.30, tanpa petunjuk optimizer memilih antara pemindaian penuh dan indeks secara tidak stabil, tergantung sampel statistik. Dengan petunjuk, semua batch yang diukur memakai indeks.
- Penghematan hanya terasa ketika tanpa petunjuk optimizer memilih pemindaian penuh. Contoh pada 250 ribu pesanan: baris dibaca laporan 30 hari turun dari 63,0 juta menjadi 1,69 juta, waktu 254 s menjadi 187 s. Ketika optimizer sudah memilih indeks sendiri, tidak ada perbedaan.
- Waktu total laporan 30 hari tetap dalam hitungan menit pada volume besar. P0-A tidak menyelesaikan itu (lihat bagian 11).
- Angka di bawah berasal dari data sintetis di mesin lokal. Bukan jaminan hasil produksi.

## 2. Keadaan repositori sebelum perubahan

| Hal | Nilai |
|---|---|
| Branch awal | `feat/ariq/financial-visibility-m1` (HEAD `d0856ea`) |
| Perubahan pada berkas terlacak | Tidak ada |
| Stash / staged | Tidak ada |
| Berkas untracked | Sembilan dokumen di `docs/` |
| `origin` | `https://github.com/omnisaku/sakustok.git`, tidak diubah |
| `git fetch origin` | `origin/main` maju dari `0e29f3b` ke `d9453dc` |
| PR #105 | Termasuk di `origin/main`; isinya sama dengan branch M1 |

`main` lokal masih di `1485397` (tertinggal). Tidak disentuh.

## 3. Branch dan base SHA

- Branch: `feat/ariq/financial-visibility-p0-audit-index`, dibuat dari `origin/main` tanpa upstream.
- Base dan HEAD: `d9453dc41cbd07c3a5d1b9a85cf71bb04511b74c`.
- Branch ini sebelumnya tidak ada, baik lokal maupun di remote.

## 4. Akar masalah Q3

`FinancialReport::classifications()` membaca jurnal audit per batch sampai 1.000 pesanan:

```
WHERE subject_type = 'transaction' AND subject_id IN (...) AND action IN (4 nilai)
```

Indeks `audit_subject_action (subject_type, subject_id, action)` cocok dan sudah ada (migrasi `2026_12_27_000002`). Optimizer MySQL dapat menaksir biaya rentang gabungan `IN x IN` jauh di atas kenyataan, lalu memindai seluruh `audit_logs` untuk setiap batch. Karena diulang per batch, biayanya tumbuh sebanding jumlah batch dikali ukuran tabel.

Pilihan itu tidak stabil. Dengan `ANALYZE TABLE` diulang 10 kali pada data yang sama, tanpa petunjuk:

| Dataset | 100 ID | 500 ID | 1.000 ID |
|---|---|---|---|
| 10 ribu | 10/10 pindai penuh | 10/10 | 10/10 |
| 100 ribu | 5/10 | 10/10 | 10/10 |
| 250 ribu | 4/10 | 10/10 | 10/10 |
| 500 ribu | 0/10 | 0/10 | 5/10 |

## 5. Perubahan implementasi

Satu metode privat baru, `FinancialReport::batchAuditLogs()`, menggantikan penyusunan kueri sebaris di `classifications()`:

```php
$query = DB::table('audit_logs');
if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
    $query->forceIndex('audit_subject_action');
}
```

Filter, kolom, pengelompokan, dan pemakaian hasilnya tidak berubah.

Tidak diubah: rumus finansial, verifikasi bukti pemasok, kepastian modal, definisi KPI, ledger dan `balance_mutations`, finalisasi transaksi, otorisasi, perilaku M1, kueri audit lain (subkueri berkorelasi di `rows()` dan kueri `ApprovalGrant`), skema, migrasi, konfigurasi, dan workflow CI.

## 6. Berkas yang berubah

| Berkas | Perubahan |
|---|---|
| `app/Services/FinancialReport.php` | +18 / -3 baris |
| `tests/Feature/FinancialReportTest.php` | +19 baris: satu uji urutan tinjauan sukses |
| `tests/Feature/FinancialReportAuditIndexTest.php` | Baru: 8 kasus uji |
| `docs/P0_A_IMPLEMENTATION_REPORT.md` | Baru: laporan ini |

Semuanya belum di-commit.

## 7. Kompatibilitas driver

| Driver | SQL yang dihasilkan | Dijalankan pada server nyata |
|---|---|---|
| MySQL | `force index (audit_subject_action)` | Ya, 8.0.30 |
| MariaDB | `force index (audit_subject_action)` | **Tidak** (hanya penyusunan SQL) |
| SQLite | `indexed by audit_subject_action` | Ya, `:memory:` |
| PostgreSQL | tanpa petunjuk, tanpa `BadMethodCallException` | **Tidak** (hanya penyusunan SQL) |
| SQL Server | tanpa petunjuk | **Tidak** (hanya penyusunan SQL) |

## 8. Hasil uji otomatis

| Pemeriksaan | Hasil |
|---|---|
| Suite penuh, SQLite, PHP 8.4.12 | **PASS**: 1.322 uji, 12.308 assertion, 0 gagal, 0 error, 54 dilewati |
| Suite penuh, MySQL 8.0.30, PHP 8.4.12 | **PASS**: 1.322 uji, 13.311 assertion, 0 gagal, 0 error, 12 dilewati |
| Uji Financial Visibility dan regresi performa, PHP 8.4.12 (SQLite) | **PASS**: 42 uji, 316 assertion, 1 dilewati (uji rencana MySQL) |
| Sama, PHP 8.3.25 (SQLite) | **PASS**: 42 uji, 316 assertion, 1 dilewati |
| PHP 8.2 | **NOT RUN** (tidak tersedia; dipakai CI) |
| MySQL 8.4, MariaDB, PostgreSQL | **NOT RUN** (tidak tersedia) |
| `php -l` pada tiga berkas PHP | **PASS** |
| Laravel Pint pada tiga berkas PHP | **PASS** |
| `git diff --check` | **PASS** |
| CI GitHub Actions | **NOT RUN** (tidak ada push) |

Uji keamanan, dompet, dan transaksi termasuk dalam suite penuh.

Uji baru dijalankan juga pada kode asli (`origin/main`): tujuh dari delapan kasus di berkas baru gagal seperti seharusnya (metode dan petunjuknya belum ada), uji rencana dilewati di SQLite, dan uji urutan finansial lulus. Uji terakhir itu menunjukkan perilaku urutan tersebut sama dengan sebelumnya.

Uji rencana MySQL benar-benar bergantung pada petunjuk: pada data uji yang sama, kueri tanpa petunjuk memilih pemindaian penuh 5 dari 5 kali, dan uji dengan petunjuk lulus 5 dari 5 kali. Karena pilihan optimizer bergantung pada statistik, versi MySQL lain bisa saja memilih indeks sendiri; uji tetap lulus, hanya daya jaganya berkurang.

Tidak ada migrasi yang dibuat. Migrasi yang sudah ada hanya dijalankan oleh test runner dan skrip benchmark pada basis data sekali pakai, tidak pada basis data aplikasi atau produksi.

Catatan CI: job MySQL 8.4 di `wallet.yml` hanya menjalankan daftar berkas tertentu, sehingga uji rencana MySQL akan dilewati di CI. Workflow tidak diubah.

## 9. EXPLAIN dan benchmark

Lingkungan: MySQL 8.0.30, InnoDB, buffer pool 256 MB, server sekali pakai di `127.0.0.1:33314`, Windows 11, PHP 8.4.12 tanpa OPcache. "Sebelum" adalah `FinancialReport` dari `origin/main` pada data yang sama. Data sintetis, rentang 30 hari; "80%" atau "10%" adalah porsi pesanan yang punya bukti pemasok.

### Rencana per batch (EXPLAIN ANALYZE, satu batch tengah)

| Dataset | Sebelum | Sesudah |
|---|---|---|
| 10 ribu (10%) | pindai penuh, 10.338 baris, 14,2 ms | rentang indeks, 2,3 ms |
| 100 ribu (80%) | pindai penuh, 103.484 baris, 153,5 ms | rentang indeks, 14,6 ms |
| 250 ribu (80%), statistik B | pindai penuh, 258.740 baris, 267,0 ms | rentang indeks, 22,7 ms |
| 250 ribu (80%), statistik A | rentang indeks, 15,1 ms | rentang indeks, 15,1 ms |
| 500 ribu (10%) | rentang indeks, 3,0 ms | rentang indeks, 3,0 ms |

Sesudah: `type=range`, `key=audit_subject_action`, `key_len=2052`, `Extra=Using index condition`.

"Statistik A" adalah sesaat setelah pengisian data. "Statistik B" adalah data yang sama setelah `ANALYZE TABLE` diulang.

### Seluruh batch Q3 satu laporan 30 hari (median 3 kali)

| Dataset | Batch | Pindai penuh sebelum | Baris dibaca sebelum → sesudah | Waktu sebelum → sesudah |
|---|---|---|---|---|
| 10 ribu | 10 | 9 | 93.075 → 338 | 0,13 → 0,05 s |
| 100 ribu | 95 | 93 | 9.624.203 → 3.484 | 14,35 → 2,52 s |
| 250 ribu (B) | 238 | 237 | 61.321.439 → 8.740 | 81,95 → 7,23 s |
| 250 ribu (A) | 238 | 0 | 8.740 → 8.740 | 7,20 → 6,52 s |
| 500 ribu | 476 | 0 | 17.249 → 17.249 | 2,73 → 3,07 s |

Sesudah, semua batch memakai indeks dan baris yang dibaca sama dengan baris yang dikembalikan.

### Laporan KPI 30 hari utuh

| Dataset | Waktu total sebelum → sesudah | Waktu SQL | Baris dibaca |
|---|---|---|---|
| 10 ribu | 1,46 → 1,42 s | 0,53 → 0,44 s | 130.256 → 37.519 |
| 100 ribu | 85,7 → 81,1 s | 21,8 → 12,3 s | 10.308.775 → 688.056 |
| 250 ribu (B) | 254,2 → 186,6 s | 101,3 → 29,4 s | 63.003.704 → 1.691.005 |
| 250 ribu (A) | 195,8 → 195,6 s | 30,4 → 30,1 s | 1.691.005 → 1.691.005 |
| 500 ribu, putaran 1 | 80,1 → 92,1 s | 27,8 → 30,9 s | 1.404.050 → 1.404.050 |
| 500 ribu, putaran 2 dan 3 (berselang-seling) | 80,1 dan 81,5 → 83,6 dan 78,8 s | 26,8 dan 28,6 → 31,1 dan 26,7 s | 1.404.050 → 1.404.050 |

Laporan 100 ribu ke atas diukur 1 sampai 2 kali, jadi selisih beberapa detik adalah noise.

### Antrean

Antrean memakai batch kecil dan tidak berubah secara berarti. Pada 500 ribu, antrean bulanan beberapa kali tercatat sekitar 1 s lebih lambat sesudah optimasi. Pengukuran per kueri berselang-seling (6 pasang) menunjukkan seluruh waktunya ada di kueri union yang tidak diubah (sebelum 11,1–12,8 s, sesudah 10,6–11,6 s), sedangkan Q3 hanya 1–5 ms. Itu noise, bukan regresi.

## 10. Paritas hasil finansial

Keluaran KPI (hitungan status, total, pesanan belum difinalisasi) dan isi halaman antrean di-hash sebelum dan sesudah. Skenario: empat dataset, KPI hari ini dan 30 hari, antrean hari ini serta 30 hari halaman 1 dan 2. **Semua hash identik**, termasuk ketika rencana kueri berubah dari pindai penuh ke indeks. Jumlah kueri juga sama.

Satu hal bergantung pada urutan: tinjauan sukses pertama menentukan status `unknown` atau `disputed`. Indeks mengembalikan baris per `(subject_id, action)` menurut `id`, sama dengan pemindaian tabel. Ini dijaga dua uji. Ketergantungan urutan itu sudah ada sebelumnya.

## 11. Risiko tersisa

1. **Petunjuk gagal keras bila indeks hilang atau berganti nama** (galat MySQL 1176, SQLite `no such index`). Migrasi `2026_12_27_000002` harus sudah diterapkan sebelum kode ini berjalan. Uji `Schema::hasIndex` menjaga nama indeks.
2. **MariaDB belum diuji.** MariaDB 10.3 ke atas secara bawaan mengubah daftar `IN` berisi 1.000 elemen atau lebih menjadi subkueri (`in_predicate_conversion_threshold`), sehingga rencananya bisa berbeda dari MySQL. `AGENTS.md` menyebut MariaDB 10.4 untuk lokal. Jalankan EXPLAIN di sana.
3. **Versi basis data produksi belum diketahui.** Jalankan EXPLAIN pada staging dengan versi yang sama sebelum menyimpulkan manfaatnya.
4. **Petunjuk mengunci rencana.** Pada tabel audit kecil atau sebaran data lain, pemindaian penuh bisa saja lebih murah. Audit sebelumnya pernah mengukur ini; pada pengukuran kali ini tidak muncul.
5. **PostgreSQL dan SQL Server hanya diuji penyusunan SQL-nya.**
6. **Waktu laporan 30 hari tetap panjang** (81–196 s pada 100–250 ribu pesanan di mesin ini). Biaya utamanya verifikasi bukti di PHP; pada 500 ribu juga kueri union antrean. Di luar lingkup P0-A.
7. **Masalah M1 yang masih terbuka, di luar lingkup:** pesanan pending yang ditolak aturan M1-05 belum punya jalur penyelesaian.

## 12. Rekomendasi tahap berikutnya

1. Code review perubahan ini, lalu commit dan PR setelah disetujui.
2. Sebelum deploy: pastikan indeks ada di basis data tujuan dan jalankan EXPLAIN Q3 di staging.
3. Tahap terpisah untuk waktu laporan: pindahkan perhitungan KPI rentang panjang ke pekerjaan latar atau rangkuman yang diverifikasi, tanpa melemahkan verifikasi bukti.
4. Profil kueri union antrean pada volume besar.
