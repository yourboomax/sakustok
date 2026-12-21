# PRD SakuStok v4: Pengembangan Lanjutan

Versi 4.0, 21 Desember 2026.
Meneruskan `docs/PRD-v3-flow.md` (v3.0). Riwayat v1 (`docs/PRD.md`) dan v2 (`docs/PRD-v2.md`) tetap disimpan sebagai arsip.
Basis: `main` @ `b8da731` (20 Desember 2026). Dokumen ini disusun dari pembacaan langsung kode, rute, migrasi, tes, dokumentasi `docs/`, serta riwayat PR dan CI di GitHub. Setiap klaim diberi bukti berkas atau nomor PR.

---

## 1. Ringkasan produk dan kondisi saat ini

SakuStok adalah platform reseller produk digital H2H (pulsa, data, top-up game, voucher, PPOB) untuk member terdaftar. Member memakai panel web atau API H2H dengan saldo deposit; admin mengelola katalog, seller pemasok, harga, member, deposit, rekonsiliasi, dan audit. Uang selalu integer rupiah dan `balance_mutations` adalah sumber kebenaran saldo.

### 1.1 Kondisi teknis pada `main` @ `b8da731`

| Area | Kondisi | Bukti |
| --- | --- | --- |
| Tes otomatis | 490 lulus, 3 dilewati (PHP 8.2 dan 8.4 di CI) | Run "Tes SakuStok" `50684286207` |
| Konkurensi MySQL 8.4 InnoDB | Hijau di `main` | Run "Audit saldo" 20 Des 2026 21:47 |
| Backlog v3 A1 (bulk produk) | Selesai | PR #48 (merge) |
| Backlog v3 A8 (optimasi sync/FraudMonitor) | Selesai | PR #51 (merge) |
| Backlog v3 A6 (kuota invoice + aktivasi deposit) | Sedang ditinjau | PR #58 terbuka |
| Backlog v3 A2, A3, A4, A5, A7 | Belum dikerjakan | Tidak ada PR terkait |
| Deploy otomatis ke sakustok.id | Tidak andal | Deploy `main` gagal berulang setelah PR #52–#57; rilis sukses terakhir untuk `eb177b8` (20 Des 21:03) |
| CI pada PR | Tertahan faktor eksternal | PR #58: job tidak berjalan karena batas belanja/billing GitHub Actions akun organisasi, bukan kegagalan kode |

### 1.2 Yang sudah matang (jangan dikerjakan ulang)

- Engine transaksi: ledger atomik, idempotensi `(user_id, ref_id)`, refund sekali, state machine, kunci kirim Digiflazz, klaim webhook reseller (`docs/pemulihan-pengiriman.md`, `docs/webhook-reseller.md`).
- Deposit TriPay: callback terverifikasi HMAC, rekonsiliasi terjadwal opsional, bayar ulang tagihan tertunda (`docs/deposit.md`, `docs/rekonsiliasi-tripay.md`).
- Admin: KPI omzet/modal/laba, filter tanggal dan ekspor CSV transaksi, bulk markup/status produk dengan filter kategori, simulasi harga, pembanding pemasok, monitoring 11 sumber log, anti-fraud 11 aturan, rekonsiliasi harian, audit.
- Member: 2FA TOTP + kode pemulihan, revoke API key, polling riwayat, detail transaksi, favorit dan beli lagi, playground H2H, monitor webhook, sinkron katalog klien.
- Operasional: notifikasi Telegram opsional (`docs/TELEGRAM_OPS.md`), pintu admin rahasia (`docs/akses-admin.md`), deploy SSH ber-forced-command (`deploy/`).

---

## 2. Tujuan dan batasan

### Tujuan v4

1. Menutup sisa backlog v3 yang terbukti belum dikerjakan: retensi log, dokumentasi API/OpenAPI, detail produk, arsip produk, tambah/edit member admin.
2. Memulihkan keandalan rilis: deploy otomatis harus berhasil dan dapat diulang untuk SHA yang sama.
3. Menghilangkan drift dokumentasi dan konfigurasi yang sudah terbukti menyesatkan.
4. Merapikan alur member/admin yang masih kasar, dengan tes untuk setiap perilaku baru.
5. Menaikkan cakupan tes pada area yang belum punya tes sama sekali.

### Batasan (wajib dipatuhi semua item)

- **Tanpa pembayaran live.** Deposit dan pembelian tetap memakai driver mock/sandbox pada pengujian; tidak ada transaksi nyata ke Digiflazz/TriPay dalam pekerjaan ini.
- **Harga produksi tidak diubah.** Tidak ada perubahan harga, margin, atau status SKU di lingkungan `live` sebagai bagian dari implementasi.
- **Tanpa akses cPanel/hosting.** Pekerjaan hanya lewat repo, GitHub, CI, dan dokumentasi. Deploy diperbaiki di berkas repo (`deploy/`, `.github/workflows/`), bukan di server.
- Pekerjaan dibatasi pada hal yang bisa dikerjakan bertahap tanpa data produksi nyata. Semua yang butuh akun, kredensial, atau keputusan bisnis dipisah ke Bagian 6.
- Aturan bisnis kritis PRD Bagian 5 tidak boleh dilanggar: saldo atomik, ledger sumber kebenaran, idempotensi, refund sekali, timeout bukan gagal.
- Setiap PR wajib menyertakan tes fitur dan lulus CI PHP 8.2 serta 8.4.

---

## 3. Temuan berbasis bukti

| # | Temuan | Bukti | Dampak |
| --- | --- | --- | --- |
| T1 | Tidak ada retensi/pemangkasan log | Tidak ada perintah `prune` di `routes/console.php`; tabel `api_logs`, `security_events`, `catalog_syncs` hanya bertambah (`database/migrations/2026_12_18_000004_create_h2h_operations.php`, `2026_12_19_000001_create_monitoring_tables.php`) | Basis data membengkak, pemindaian FraudMonitor dan panel monitoring makin lambat |
| T2 | Deploy otomatis gagal untuk SHA yang sudah pernah dicoba | Run deploy `b8da731` 21:47/21:48/21:50: `Ditolak: SHA yang sama sudah memiliki arsip berbeda` (`deploy/release-command.sh`). Rilis sukses terakhir `eb177b8` (20 Des 21:03), sebelum PR #55–#57. Arsip berisi `git archive` ditambah `public/build` hasil build, sehingga isinya berbeda antar build untuk commit yang sama (dugaan awal; wajib dibuktikan di PR) | Rilis tertahan; tidak ada rilis `main` terbaru di server |
| T3 | Dokumentasi API masih tipis | `resources/views/api/docs.blade.php` (83 baris) hanya memuat satu contoh PHP, paragraf kode error, tanpa contoh JSON respons per endpoint, tanpa cURL/Node/Python, tanpa OpenAPI | Integrator lambat dan bergantung CS; PRD v2 F-11 masih terbuka |
| T4 | Produk tidak punya detail publik | Tidak ada kolom deskripsi/estimasi proses di `products`; `/beli` dan `/daftar-harga` hanya menampilkan nama, merek, harga | Member tidak tahu durasi proses atau catatan produk |
| T5 | Tidak ada arsip produk | `products` hanya punya `status`; tidak ada `deleted_at`/soft delete (`app/Models/Product.php`) | Katalog lama tidak bisa dibersihkan tanpa menyentuh data transaksi |
| T6 | Admin tidak bisa membuat/mengubah member | `resources/views/admin/member.blade.php` hanya koreksi saldo dan bekukan/aktifkan | Onboarding member harus lewat pendaftaran publik |
| T7 | Detail webhook di transaksi admin sangat ringkas | `resources/views/admin/transaction.blade.php:16` hanya menampilkan percobaan dan HTTP; `event_id`, `outcome`, `delivered_at`, `next_retry_at` sudah tersimpan (`webhook_deliveries`) | Troubleshooting webhook member lambat |
| T8 | Filter deposit admin tidak berfungsi untuk tanggal | `MemberIndexRequest` menerima `from`/`until`, tetapi `AdminPanel::deposits()` (`app/Actions/AdminPanel.php`) mengabaikannya; tidak ada ekspor CSV deposit | Audit deposit manual dan tidak bisa diekspor |
| T9 | Teks polling di detail transaksi menyesatkan | `resources/views/member/order.blade.php` menulis "diperbarui otomatis setiap 15 detik", tetapi halaman detail tidak memuat `x-data="orderStatus"` (hanya baris riwayat yang punya `data-order`) | Member menunggu tanpa pembaruan |
| T10 | README menyatakan fitur yang sudah ada sebagai belum ada | `README.md` "Batas pengujian": "Skor otomatis seller, pascabayar, 2FA ... belum diimplementasikan", padahal 2FA (#27) dan skor seller (#28) sudah merge | Dokumentasi menyesatkan developer baru dan pemilik |
| T11 | `.env.example` tidak memuat variabel baru | Tidak ada `TELEGRAM_OPS_*`, `ADMIN_ENTRY_ROTATION`, `TRIPAY_RECONCILE`, `DEPOSIT_MAX_ACTIVE_INVOICES` (dicek dengan pencarian pada `.env.example`) | Operator baru tidak tahu konfigurasi tersedia |
| T12 | Masa berlaku deposit tetap 1 jam | `app/Services/Deposits/DepositService.php`: `'expired_at' => now()->addHour()` | Tidak bisa disesuaikan dengan kanal pembayaran |
| T13 | Konfirmasi pembelian hanya checkbox | `resources/views/member/buy.blade.php:100` | Debit tak sengaja tetap mungkin |
| T14 | Area tanpa tes | `CompanyService`, `WebhookMonitor`, `AdminBulkCatalog` tidak dirujuk langsung oleh tes mana pun (pencarian di `tests/`) | Regresi tidak terdeteksi |
| T15 | Uji browser responsif hanya satu halaman | `tests/Feature/SellerComparisonTest.php::test_responsive_admin_views_in_chrome` melewati tes bila Chrome/build tidak ada | UI lain tidak pernah diuji pada lebar 390 px |

---

## 4. Item prioritas

Format setiap item: masalah, ruang lingkup, kriteria selesai yang teruji, perkiraan ukuran (S ≤ 1 hari, M 1–3 hari, L > 3 hari kerja satu worker), dependensi.

### P0: penghambat rilis atau kehilangan data

#### P0-1 Retensi log otomatis (backlog v3 A7)

- **Masalah:** T1. Log operasional tumbuh tanpa batas dan tidak ada kebijakan retensi yang bisa diatur.
- **Ruang lingkup:**
  - Perintah Artisan `h2h:prune-logs` dengan opsi `--dry-run` dan batas per tabel.
  - Retensi dari `settings` dengan bawaan aman: `api_logs` 90 hari, `security_events` 180 hari, `catalog_syncs` 180 hari, `webhook_deliveries` yang sudah terkirim 90 hari (baris tertunda tidak pernah dihapus), `failed_jobs` 30 hari.
  - **`audit_logs` dan `balance_mutations` tidak pernah dipangkas.**
  - Jadwal harian di `routes/console.php` memakai `withoutOverlapping`.
  - Halaman admin pengaturan untuk mengubah angka retensi dengan audit log.
- **Kriteria selesai teruji:**
  - Tes memverifikasi baris lebih tua terhapus dan baris lebih muda tetap ada untuk tiap tabel.
  - Tes memverifikasi `audit_logs`, `balance_mutations`, dan webhook tertunda tidak terhapus walau sangat tua.
  - Tes `--dry-run` tidak mengubah apa pun.
  - Tes batas minimum (mis. tidak boleh < 7 hari) dan otorisasi admin.
- **Ukuran:** M. **Dependensi:** keputusan masa retensi dari pemilik; bisa memakai bawaan di atas sebagai default yang aman.

#### P0-2 Deploy otomatis yang andal dan dapat diulang

- **Masalah:** T2. Rilis `main` gagal berulang karena arsip untuk SHA yang sama berbeda byte-nya setiap build.
- **Ruang lingkup:**
  - Buat arsip rilis deterministik: `git archive` dengan `tar --mtime`/`--sort=name`/`--owner=0` tetap, dan `public/build` dimasukkan dengan urutan serta timestamp tetap (atau `SOURCE_DATE_EPOCH`).
  - Bila arsip untuk SHA yang sama sudah ada dan isinya berbeda, paket baru ditolak secara eksplisit dengan pesan yang menjelaskan sebabnya; rerun dengan isi identik harus lolos (verifikasi sha256 sama).
  - Uji lokal/CI: dua build berturut-turut dari commit yang sama menghasilkan sha256 yang sama.
  - Dokumentasikan prosedur rerun dan rollback di `docs/` atau `deploy/`.
- **Kriteria selesai teruji:**
  - Tes/CI yang membangun arsip dua kali dan membandingkan sha256.
  - Deploy untuk SHA `main` berikutnya berhasil tanpa intervensi server.
  - Pemeriksaan keamanan `release-command.sh` (path traversal, symlink, checksum) tetap utuh.
- **Ukuran:** M. **Dependensi:** akses ke workflow deploy; tidak butuh akses server.

##### Progres P0-2A (21 Desember 2026 — lokal, menunggu CI Ubuntu & review)

P0-2 **belum selesai**. P0-2A hanya mencakup determinisme pembuatan arsip dan validasi konten/path arsip pada branch `feat/ariq/p0-2a-deterministic-archive` (basis `6dc2d09`):

- **Masalah diperbaiki:**
  1. `tar -rf "$sha.tar" public/build` di `.github/workflows/deploy.yml` sebelumnya menyisipkan `mtime`, urutan, owner, dan mode non-deterministik; diganti `deploy/build-release.sh` (GNU tar `--format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX'`, `SHA256SUMS` dua spasi konsisten, wrapper `release.tar` deterministik).
  2. Filter dua tahap di `deploy/release-command.sh:59-63` memicu *false-positive* (22 entri valid seperti `.env.example`, `bootstrap/cache/.gitignore`, `storage/**/.gitignore` terdeteksi lalu `grep -Ev` menyaring seluruh 530 entri → menolak 527 entri valid); diganti `deploy/validate-archive.sh` eksplisit & *fail-closed* (validasi envelope tepat 2 berkas, batas 100 MB, checksum, blok karakter khusus/baris baru lewat `quoting-style`, blok non-`[-d]`, dan aturan `awk` per path).
- **Bukti lokal (GNU tar 1.34 / GNU bash 5.1.16 via `tests/deploy-archive-test.sh`):**
  - Dua build dari commit `6dc2d09` dengan `mtime` dan izin `public/build` berbeda menghasilkan SHA-256 identik: inner `6dc2d09...tar` = `fb408d67dc37a9dba63bcd570a419bf14ecf5d91a0f54719c82c2bcbbe5bd4d3`, wrapper `release.tar` = `c295a36d9ee3ef50d87bfc4bedafd2fa44c20326cf74221f662ecd69c25850ad`; seluruh entri owner `0/0`, timestamp commit `2026-12-21 02:32 UTC`, tanpa awalan `./`.
  - Arsip nyata `git archive HEAD` diterima (`6dc2d09154e0a17cb2d2c774349bcaddbdb5496f`) dan seluruh path valid (`.env.example`, `bootstrap/cache/.gitignore`, `storage/**/.gitignore`, `.htaccess`, `public/build/manifest.json`, `artisan`) diterima.
  - **61/61** kasus berbahaya & envelope rusak ditolak (absolute path, `..`, `./`, `//`, backslash, newline, symlink, hardlink, FIFO, char/block device, `.env*`, `config/.env.example`, kunci privat/SSH, kredensial, dump SQL/SQLite/DB, log, cache/storage runtime, `public/hot`, `public/storage`, `.git`, `vendor`, `node_modules`, backup, arsip kosong, envelope 1/3 berkas/dir/symlink, SHA salah, checksum 2 baris/salah hash/salah nama, >100 MB).
- **Keterbatasan & sisa risiko (P0-2B / P0-2C masih terbuka):**
  - Verifikasi final GNU tar di runner **Ubuntu** GitHub Actions dan `ReleaseArchiveTest` (dilewati di Windows) belum berjalan karena branch belum di-push.
  - Catatan transisi server: sebelum rilis pertama pasca-P0-2A, server hosting perlu memiliki `deploy/validate-archive.sh` bersama `deploy/release-command.sh` (saat ini `release-command.sh` masih dieksekusi dari disk `$APP/deploy/`).
  - **P0-2B (terbuka):** `flock` tingkat `release-command.sh`, cek `CURRENT = SHA` sebelum `backup-database.php`, mencegah `remote-release.sh` menimpa dirinya sendiri saat berjalan, TOCTOU `ps` worker vs `flock`, guard `deployed-sha.txt` kosong, dan gate branch `main` pada `workflow_dispatch`.
  - **P0-2C (terbuka):** skrip `rollback.sh` / swap rilis atomik, retensi/log stderr/verifikasi trailer/off-site `backup-database.php`, dan retensi arsip `~/deploy-releases-sakustok/*.tar`.

#### P0-3 Dokumentasi API lengkap + OpenAPI 3 (backlog v3 A2)

- **Masalah:** T3. Integrator tidak bisa menyelesaikan integrasi hanya dari `/docs`.
- **Ruang lingkup:**
  - Tabel kode error lengkap (`00`, `10`–`13`, `20`–`25`, `29`, `30`, `99`) dengan HTTP status dan arti.
  - Contoh JSON request dan respons untuk kelima endpoint (`balance`, `products`, `check-id`, `transactions`, `transactions/{ref_id}`) serta payload webhook.
  - Contoh cURL, Node.js, dan Python di samping contoh PHP.
  - Jadwal retry webhook (1, 5, 15, 60, 360, 360, 360 menit) dan header `X-SakuStok-Event-Id`.
  - Berkas `docs/openapi.yaml` (OpenAPI 3.0) untuk kelima endpoint, ditambah route unduhan dari `/docs`.
  - Catatan `ref_id` unik lintas mode dan perilaku `ETag`.
- **Kriteria selesai teruji:**
  - Tes memastikan `/docs` menampilkan tabel kode error, kelima endpoint, dan contoh tiap bahasa.
  - Tes memvalidasi `openapi.yaml` dapat di-parse (YAML) dan memuat kelima path dengan skema respons.
  - Tidak ada contoh yang memuat kunci atau data produksi.
- **Ukuran:** M. **Dependensi:** P0-3 hanya butuh driver sandbox; tidak butuh kredensial.

#### P0-4 Sinkronisasi dokumentasi dan konfigurasi rilis

- **Masalah:** T10, T11. README dan `.env.example` tidak mencerminkan kode.
- **Ruang lingkup:**
  - Perbarui `README.md` "Batas pengujian" agar sesuai kondisi: 2FA, skor seller, polling, revoke, dsb. sudah ada; yang benar-benar belum (pascabayar, multi-provider, penarikan saldo, tier harga) dipisah tegas.
  - Tambahkan ke `.env.example`: `TELEGRAM_OPS_ENABLED`, `TELEGRAM_OPS_TOKEN`, `TELEGRAM_OPS_CHAT`, `TELEGRAM_OPS_MINIMUM_RP`, `TELEGRAM_OPS_FRESH_MINUTES`, `TELEGRAM_OPS_ORDER_MINUTES`, `TELEGRAM_OPS_DEPOSIT_MINUTES`, `TELEGRAM_OPS_COOLDOWN_MINUTES`, `ADMIN_ENTRY_ROTATION`, `TRIPAY_RECONCILE`, dan `DEPOSIT_MAX_ACTIVE_INVOICES` (setelah A6 merge) dengan komentar singkat.
  - Perbarui `docs/PRD-v3-flow.md` bagian status (P0-05 sudah hijau, A1/A8 selesai).
- **Kriteria selesai teruji:**
  - Tes/CI yang memeriksa setiap `env()` di `config/` punya entri di `.env.example` (kecuali yang memang internal Laravel), atau skrip pemeriksa sederhana di CI.
  - Peninjauan manual: tidak ada klaim README yang bertentangan dengan rute atau tes.
- **Ukuran:** S. **Dependensi:** P0-4 butuh PR #58 di-merge untuk `DEPOSIT_MAX_ACTIVE_INVOICES`; selebihnya mandiri.

### P1: penting

#### P1-1 Detail produk publik (backlog v3 A3)

- **Masalah:** T4.
- **Ruang lingkup:** kolom `description`, `process_estimate` (menit), dan `notes` di `products` (migrasi aditif, nullable); editor di admin produk; tampil di `/beli`, `/daftar-harga`, halaman katalog publik, dan detail transaksi member. Field baru di API katalog bersifat aditif dan didokumentasikan.
- **Kriteria selesai teruji:** tes CRUD admin, tes tampilan member/publik, tes API katalog tetap kompatibel dengan klien lama, tes panjang teks dan sanitasi HTML (teks polos).
- **Ukuran:** M. **Dependensi:** P0-3 (dokumentasi field baru).

#### P1-2 Arsip produk (backlog v3 A4)

- **Masalah:** T5.
- **Ruang lingkup:** soft delete pada `products` dengan alasan wajib dan audit log; produk terarsip hilang dari katalog/API/pembelian tetapi tetap tampil di riwayat transaksi lama; opsi pulihkan untuk admin; seller dan harga terkait tidak dihapus.
- **Kriteria selesai teruji:** tes produk terarsip tidak bisa dibeli dan tidak muncul di katalog publik/API; tes detail transaksi lama tetap menampilkan nama produk; tes pulihkan; tes audit.
- **Ukuran:** M. **Dependensi:** P1-1 (migrasi produk).

#### P1-3 Tambah/edit member oleh admin (backlog v3 A5)

- **Masalah:** T6.
- **Ruang lingkup:** form buat member (nama, email, WhatsApp, status) dengan email verifikasi dikirim lewat alur normal, tanpa menampilkan atau menyalin kata sandi; edit metadata (nama, WhatsApp, status) dengan audit dan konfirmasi kata sandi admin. Promosi menjadi admin tetap lewat CLI.
- **Kriteria selesai teruji:** tes otorisasi admin, tes email unik dan format, tes audit, tes member baru tidak punya saldo awal kecuali dikoreksi terpisah, tes tidak ada rahasia di respons.
- **Ukuran:** M. **Dependensi:** tidak ada.

#### P1-4 Detail webhook lengkap di transaksi admin

- **Masalah:** T7.
- **Ruang lingkup:** tampilkan per percobaan: `event_id`, `attempt`, `http_status`, `outcome`, `delivered_at`, `next_retry_at`, `post_started_at`, dan `claim_token` (potongan) di `resources/views/admin/transaction.blade.php`; filter "perlu kirim ulang".
- **Kriteria selesai teruji:** tes tampilan memuat kolom baru; tes tidak menampilkan secret/URL penuh bila tidak perlu; tes filter.
- **Ukuran:** S. **Dependensi:** tidak ada.

#### P1-5 Filter tanggal dan ekspor CSV deposit admin

- **Masalah:** T8.
- **Ruang lingkup:** terapkan `from`/`until` (WIB) di `AdminPanel::deposits()`, tambah ekspor CSV deposit dengan perlindungan formula injection seperti ekspor transaksi, dan tombol unduh membawa filter aktif.
- **Kriteria selesai teruji:** tes filter tanggal batas hari, tes isi CSV, tes otorisasi dan throttle, tes anti formula injection.
- **Ukuran:** S. **Dependensi:** tidak ada.

#### P1-6 Polling nyata di detail transaksi member

- **Masalah:** T9.
- **Ruang lingkup:** tambahkan `x-data="orderStatus"` dan `data-order` pada halaman detail (atau ubah teks sesuai perilaku), perbarui status, SN, dan pesan tanpa reload; hentikan polling saat status final atau tab tidak aktif.
- **Kriteria selesai teruji:** tes halaman memuat atribut polling hanya untuk pesanan pending; tes endpoint status tetap hanya mengembalikan milik pemilik; tes teks tidak menjanjikan polling saat tidak ada.
- **Ukuran:** S. **Dependensi:** tidak ada.

#### P1-7 Konfirmasi pembelian sebelum debit

- **Masalah:** T13.
- **Ruang lingkup:** modal ringkasan (produk, tujuan, zona, harga, saldo sebelum/sesudah) sebelum submit; checkbox persetujuan tetap ada; tanpa perubahan kontrak `POST /order`.
- **Kriteria selesai teruji:** tes bahwa submit tanpa konfirmasi tidak membuat transaksi, tes bahwa konfirmasi mengirim satu transaksi, tes saldo tidak berubah saat modal ditutup.
- **Ukuran:** S. **Dependensi:** tidak ada.

#### P1-8 Masa berlaku deposit dapat diatur

- **Masalah:** T12.
- **Ruang lingkup:** konfigurasi `DEPOSIT_EXPIRY_MINUTES` (bawaan 60, batas 10–1440) dipakai `DepositService`, ditampilkan sebagai hitung mundur di halaman deposit dan riwayat; perubahan tercatat di audit bila lewat admin.
- **Kriteria selesai teruji:** tes nilai bawaan, tes batas, tes tagihan kedaluwarsa sesuai nilai konfigurasi, tes rekonsiliasi tetap menutup tagihan lewat tenggat.
- **Ukuran:** S. **Dependensi:** P1-5 (halaman admin deposit).

#### P1-9 Cakupan tes untuk area tanpa tes

- **Masalah:** T14, T15.
- **Ruang lingkup:** tes fitur untuk `CompanyService` (kontak, newsletter, moderasi testimoni), `WebhookMonitor` (filter dan kepemilikan), dan jalur tepi `AdminBulkCatalog` (batas 500 SKU, markup persen, penolakan produk di bawah margin). Perluas uji Chrome responsif ke minimal `/admin`, `/admin/transaksi`, `/riwayat`, dan `/beli` bila Chrome tersedia; jika tidak, tes HTML semantik tetap berjalan.
- **Kriteria selesai teruji:** tes baru lulus; jumlah tes bertambah dan tidak ada tes lama yang dilonggarkan.
- **Ukuran:** M. **Dependensi:** tidak ada.

#### P1-10 Runbook rilis dan pemulihan operasional

- **Masalah:** Prosedur rilis/pemulihan tersebar di banyak dokumen; deploy sempat macet.
- **Ruang lingkup:** satu `docs/runbook-rilis.md`: prasyarat, urutan deploy, rerun SHA yang sama, rollback kode, cek pasca-rilis (kesiapan layanan, rekonsiliasi saldo, monitoring), dan daftar perintah diagnostik.
- **Kriteria selesai teruji:** peninjauan dokumen; setiap perintah yang ditulis sudah ada di repo (`deploy/`, `routes/console.php`, `app/Console/Commands`).
- **Ukuran:** S. **Dependensi:** P0-2.

### P2: peningkatan

#### P2-1 Halaman status publik ringan

- **Masalah:** Pengguna dan reseller tidak punya halaman status tanpa login; `/up` hanya health bawaan.
- **Ruang lingkup:** halaman publik yang menampilkan kesiapan Pembelian/Deposit dari `ServiceReadiness` (tanpa detail sensitif), di-cache singkat, dan tidak pernah memicu pemindaian.
- **Kriteria selesai teruji:** tes halaman publik tidak membocorkan detail internal; tes cache; tes mode.
- **Ukuran:** S. **Dependensi:** P0-4.

#### P2-2 Drill-down dari alert anti-fraud ke log terkait

- **Masalah:** Kasus anti-fraud perlu dicocokkan manual dengan log.
- **Ruang lingkup:** dari `/admin/monitoring/anti-fraud/{alert}` tampilkan tautan ke log sumber terkait (IP, jendela waktu, ID subjek) dengan filter terisi.
- **Kriteria selesai teruji:** tes parameter filter, tes otorisasi, tes data dibatasi kolom aman.
- **Ukuran:** S. **Dependensi:** tidak ada.

#### P2-3 Pratinjau dashboard admin pada data sintetis besar

- **Masalah:** KPI dan ringkasan diuji fungsional, belum diuji pada volume.
- **Ruang lingkup:** perluas `PerformanceRegressionTest` untuk dashboard admin dan halaman transaksi (jumlah query tetap, waktu wajar pada 100 ribu transaksi sintetis).
- **Kriteria selesai teruji:** tes menghitung jumlah query tidak tumbuh linear dan mencatat durasi.
- **Ukuran:** S. **Dependensi:** A8 (selesai).

#### P2-4 Uji browser responsif untuk halaman member

- **Masalah:** T15.
- **Ruang lingkup:** perluas pola `SellerComparisonTest` ke `/beli`, `/riwayat`, dan `/dashboard` pada lebar 390 dan 1440 px, dengan skip eksplisit bila Chrome/build tidak ada.
- **Kriteria selesai teruji:** tes lulus saat Chrome tersedia dan dilewati dengan alasan jelas saat tidak.
- **Ukuran:** S. **Dependensi:** tidak ada.

#### P2-5 Akun beku: perilaku sesi web yang tegas

- **Masalah:** `User::isFrozen()` memblokir transaksi, deposit, dan API, tetapi sesi web member beku masih bisa membuka panel (`app/Services/TransactionService.php`, `AuthenticateH2h`).
- **Ruang lingkup:** setelah keputusan pemilik: blokir penuh dengan logout paksa, atau mode baca-saja dengan banner dan tanpa aksi saldo/transaksi; banner wajib menyebut alasan menghubungi dukungan.
- **Kriteria selesai teruji:** tes member beku tidak bisa transaksi/deposit, tes tampilan sesuai pilihan, tes kebalikan dari login admin beku.
- **Ukuran:** S. **Dependensi:** keputusan pemilik (Bagian 6).

#### P2-6 Konfigurasi metode deposit dari pengaturan admin

- **Masalah:** Kanal TriPay terkunci di `config/h2h.php`.
- **Ruang lingkup:** tampilkan kanal aktif dari konfigurasi di halaman deposit member; admin hanya bisa menonaktifkan kanal yang sudah terkonfigurasi (tanpa menambah kanal baru ke kode).
- **Kriteria selesai teruji:** tes kanal nonaktif ditolak server, tes callback kanal tetap valid.
- **Ukuran:** S. **Dependensi:** keputusan pemilik untuk penambahan kanal.

---

## 5. Urutan pengerjaan yang direkomendasikan

Satu item satu PR, berurutan karena tiap item memengaruhi rilis berikutnya:

1. **P0-2 Deploy andal** dulu: tanpa rilis yang bisa diulang, pekerjaan lain tidak bisa sampai ke produksi.
2. **P0-4 Sinkronisasi dokumentasi dan konfigurasi** (kecil, membuka jalan untuk item docs berikutnya). Tunggu PR #58 bila menyentuh `DEPOSIT_MAX_ACTIVE_INVOICES`.
3. **P0-1 Retensi log** (default aman sudah ditentukan; angka final bisa diubah admin).
4. **P0-3 Dokumentasi API + OpenAPI**.
5. **P1-9 Cakupan tes** (melindungi item berikutnya).
6. **P1-1 Detail produk**, lalu **P1-2 Arsip produk** (migrasi produk berurutan).
7. **P1-5 Filter dan CSV deposit**, lalu **P1-8 Masa berlaku deposit**.
8. **P1-4 Detail webhook admin**, **P1-6 Polling detail**, **P1-7 Konfirmasi beli**, **P1-10 Runbook**.
9. **P1-3 Tambah/edit member admin**.
10. **P2-1** sampai **P2-6** sesuai kapasitas, setelah keputusan pemilik untuk P2-5 dan P2-6.

Aturan paralelisasi tetap seperti v3: maksimal 4 stream, tidak ada dua proses tes berat sekaligus pada satu repo, dan pekerjaan yang macet diambil alih koordinator tanpa task/PR duplikat.

---

## 6. Di luar lingkup dan butuh keputusan pemilik

### Di luar lingkup v4

- Pembayaran live, transaksi nyata ke Digiflazz/TriPay, dan pengaturan harga produksi.
- Akses cPanel/hosting atau perubahan konfigurasi server.
- Pascabayar, multi-provider, tier harga reseller, deposit manual bank, penarikan saldo, dan aplikasi mobile.
- Pengembangan ulang engine transaksi, ledger, atau webhook yang sudah terbukti.
- Migrasi ke PostgreSQL/Redis/Horizon/Octane (lingkungan produksi saat ini tetap MySQL/LiteSpeed).

### Butuh keputusan atau akses pemilik (Needs you)

| Blok | Yang dibutuhkan | Item terkait |
| --- | --- | --- |
| Kredensial TriPay | Akun merchant sandbox untuk cek status tagihan dan preview biaya | PRD v2 F-03 |
| Vendor cek nickname | API/vendor cek ID game produksi dan biayanya | PRD v2 F-04 |
| Kanal deposit tambahan | Akun merchant dengan kanal aktif (e-wallet/VA lain/retail) | PRD v2 F-10 |
| Ambang notifikasi | Nilai `TELEGRAM_OPS_*` yang disetujui dan penerima percakapan | P0-1, docs/TELEGRAM_OPS.md |
| Masa retensi final | Angka retensi log yang disetujui (bawaan aman di P0-1) | P0-1 |
| Akun beku | Blokir penuh atau baca-saja untuk sesi web member beku | P2-5 |
| Bisnis lanjutan | Tier harga, pascabayar, penarikan saldo, kanal pembayaran | di luar lingkup |

### Faktor eksternal yang tidak bisa diperbaiki dari repo

- **Batas belanja GitHub Actions:** CI pada PR gagal dimulai karena batas belanja/billing organisasi (`gh run view`: "The job was not started because recent account payments have failed or your spending limit needs to be increased"). Pemilik/organisasi harus memperbaikinya di GitHub Billing; sampai itu, PR tidak bisa hijau.

---

## 7. Risiko dan mitigasi

| Risiko | Dampak | Mitigasi |
| --- | --- | --- |
| Perintah retensi salah menghapus bukti | Kehilangan jejak audit/keuangan | Daftar tabel yang boleh dipangkas eksplisit; `audit_logs` dan `balance_mutations` dikecualikan dan diuji; `--dry-run` wajib |
| Migrasi produk mengganggu katalog/API | Pembelian gagal atau katalog kosong | Migrasi aditif nullable; tes kompatibilitas respons API lama; urutan rilis di runbook |
| Arsip produk menyembunyikan data transaksi lama | Riwayat member rusak | Relasi transaksi tetap; tes detail transaksi lama |
| Perbaikan deploy melemahkan verifikasi | Paket berbahaya diterima | Perubahan hanya pada determinisme arsip; pemeriksaan checksum, path, dan forced command tetap diuji |
| Dokumentasi API tidak cocok dengan kode | Integrator salah implementasi | Tes yang mencocokkan contoh dengan respons nyata dari suite sandbox |
| Tes lambat/berat pada mesin worker | Waktu tunggu panjang | Tes performa memakai dataset sintetis terukur dan dijalankan serial |
| CI tidak bisa berjalan karena billing | PR menumpuk | Catat sebagai faktor eksternal; verifikasi lokal tetap wajib sebelum merge |
| Lebar UI rusak pada perangkat kecil | Pengalaman member buruk | Uji 390/1440 px diperluas (P2-4) |

---

## 8. Definisi selesai (sama seperti v3, ditambah)

- Tes baru untuk setiap perilaku yang ditambahkan atau diubah; tidak ada asersi lama yang dilonggarkan.
- Suite penuh lulus lokal dan CI PHP 8.2 serta 8.4 hijau (atau dicatat jelas bila CI tertahan billing).
- Tidak ada perubahan kontrak API/webhook tanpa tes kompatibilitas.
- Tidak ada rahasia di repo; `.env.example` hanya memuat nama variabel.
- Deskripsi PR memuat ringkasan, bukti tes, dan daftar keputusan terbuka.
- Dokumentasi terkait diperbarui dalam PR yang sama.
