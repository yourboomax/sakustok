# SakuStok | Remediasi keamanan Ronde 3

**READY WITH CONDITIONS** untuk pemeriksaan independen berikutnya. Ketujuh perbaikan High memiliki bukti regresi lokal. Belum ada persetujuan staging operasional, produksi atau soft launch. Persyaratan yang masih terbuka meliputi CI di Ubuntu, PHP 8.2, browser, advisory terkini, pemulihan data lama, uji integrasi reseller dan kesiapan operator.

## 1. Identitas dan ruang lingkup

- Repository `D:\sakustok\sakustok` pada cabang `feat/ariq/ci-transaction-hardening`. HEAD tetap `c00dfd74493ccb3c37329b2e080adeca9a501189`. Remote `origin` hanya diperiksa secara lokal.
- Awal pekerjaan memiliki 72 tracked modified, 42 untracked, staging kosong. Manifest `freeze-1.sha256` memuat 576 berkas dengan SHA-256 `0638a6081b5bd8154770d4e9833c39fc6e5dd7f271205ea64d0c646ad12f87f3`. Laporan Ronde 2 terpisah memiliki SHA-256 `30dd3114ce27a7833b826b4295801f5ccb7961708b4385add23f7e682378b7aa`.
- Dibanding keadaan awal tersebut, Ronde 3 menyunting 54 berkas yang sudah ada dan menambah dua migrasi serta laporan ini. Setelah laporan dibuat ada 84 tracked modified dan 45 untracked. Berkas lama yang belum dilacak tetap belum dilacak. Tidak ada staging, commit, push, PR, merge, deploy, pemanggilan provider nyata atau koneksi produksi.
- Manifest `round3-final.sha256` memuat 579 berkas sebelum laporan ini. SHA-256 `58c3723ff20cd63d4d9b5fd33b8846d51f8fa926cd8129c19d745cafe85f2bef`. Daftar dibentuk dari `git ls-files -co --exclude-standard`, diurutkan per path dengan format SHA-256, spasi, bintang, path dan LF. Laporan ini dikecualikan untuk menghindari referensi ke hash diri sendiri. Vendor, hasil build dan berkas ignored berada di luar cakupan manifest.
- Setiap entri sumber dicocokkan lagi terhadap salinan `work` dan `mysql-work` sesudah tes. Tidak ada perbedaan. Semua laporan lama dan runbook dalam manifest tetap identik. Satu-satunya dokumen lama yang disunting adalah kontrak `docs/openapi.yaml`.
- Artefak lokal ada di `C:\Users\ASUS\AppData\Roaming\orca\chat-scratch\072d9ab475812503fed74682eae24972\r3-local-qa`. Log dan XML memakai nama yang sama. Gunakan `s6sq0` sampai `s6sq6` serta `r6*` untuk matriks akhir. Log percobaan lebih awal tidak dihitung ke hasil akhir.

### SHA-256 dokumen terlindungi

| Berkas | Sebelum | Sesudah |
|---|---|---|
| docs/M1_PRODUCTION_DEPLOYMENT_READINESS.md | e3c806d6b7de5f7791ed51a276f5831c8e00d48737601e5583c2fee3689b5a37 | e3c806d6b7de5f7791ed51a276f5831c8e00d48737601e5583c2fee3689b5a37 |
| docs/M1_PRODUCTION_DEPLOYMENT_RUNBOOK.md | 7ec30a986fe7dd4af8084418bfe4364c8d145fef875964b2c6c8e653e5f42236 | 7ec30a986fe7dd4af8084418bfe4364c8d145fef875964b2c6c8e653e5f42236 |
| docs/M2_1_IMPLEMENTATION_READINESS.md | be484e3d45dd6052be7f75f788b5bf3f8b7611e803f1c7140c5321881f94a5e3 | be484e3d45dd6052be7f75f788b5bf3f8b7611e803f1c7140c5321881f94a5e3 |
| docs/PRODUCTION_LAUNCH_READINESS_AUDIT.md | decacdbb74db48cafa143d3e94774498f4c33aaabb7caf080f3eb6d5a3894363 | decacdbb74db48cafa143d3e94774498f4c33aaabb7caf080f3eb6d5a3894363 |
| docs/SAKUSTOK_FULL_PRODUCTION_READINESS_AUDIT.md | 7c36b699989e141c8c1f54a8a9b011d0d351f1f128eec6ddd13b9b056eda109e | 7c36b699989e141c8c1f54a8a9b011d0d351f1f128eec6ddd13b9b056eda109e |
| docs/PHASE_1_2_CI_TRANSACTION_HARDENING_REPORT.md | 054ef337b2eb9f60699767aea3ca8d45b775f3401eab101761c7ab2e2083becc | 054ef337b2eb9f60699767aea3ca8d45b775f3401eab101761c7ab2e2083becc |
| docs/CODEX_REVIEW_REMEDIATION_H1_H4_REPORT.md | 8ffe8b006b2e322646480056775460c2286f8f46a5e2d34480ef47834ac868dd | 8ffe8b006b2e322646480056775460c2286f8f46a5e2d34480ef47834ac868dd |
| docs/GEMINI_NEON_ADVERSARIAL_REVIEW.md | ae141bab02f7772bd990163a7fb270cfcd143a698d19e4fb906a4121ac416f3a | ae141bab02f7772bd990163a7fb270cfcd143a698d19e4fb906a4121ac416f3a |

## 2. Matriks temuan

PASS di tabel ini berarti skenario yang dirujuk lulus pada mesin lokal. Penunjuk kelas service relatif terhadap `app/Services/`, kelas tes relatif terhadap `tests/Feature/`. Daftar path lengkap ada di bagian terakhir. Nomor baris merujuk ke snapshot manifest akhir.

| ID | Kondisi awal dan penyebab | Kontrol sekarang dan lokasi | Bukti regresi lokal | Hasil |
|---|---|---|---|---|
| Codex C-H1 | FAIL. Ringkasan gagal cukup untuk seleksi penjual walau jurnal berbeda. | `Suppliers/AttemptEvidence.php:91,106,165,207` memeriksa rantai, identitas, isi respons dan grant. `TransactionProcessor.php:162,390,501` memeriksa lagi sebelum seleksi, finalisasi dan refund. `WalletService.php:36,59,77` memakai pemeriksaan yang sama. | `DualControlTest:107`, `RefundAuthorizationTest:92,144`, `TransactionConcurrencyTest:262,305`. Uji pembanding langsung atas allFailed juga mendeteksi perbedaan. | PASS |
| Codex C-H2 | FAIL. Batas ID historis dan ringkasan unsent bisa menggantikan bukti. | `AttemptEvidence::pristineReservation` di baris 72 memeriksa reservasi dan riwayat sebelum klaim. `provenUnsent` di 196 mensyaratkan tepat satu transisi lokal, referensi sesuai dan tanpa respons. `provenFailed` di 207 tidak memakai pengecualian ID. `TransactionProcessor:131,795` melakukan klaim bersyarat berlawanan. | `EvidenceIntegrityTest:74,90,106`, `ConsolidatedRemediationTest:545`. Data unsigned tertahan dan riwayat pengakuan mencegah kirim maupun refund. | PASS |
| Codex C-H3 | FAIL. MAC proposal dapat disalahartikan sebagai otorisasi SN. | `app/Models/Transaction.php:41,70`, `ApprovalGrant.php:87,93` dan `TransactionProcessor:640,665` memisahkan tujuan MAC. Pelepasan terikat transaksi, attempt, SN asli, ID persetujuan, checker dan waktu eksekusi. Referensi pelepasan yang rusak menyembunyikan SN. | `DualControlTest:39,63,165` dan `WebhookEventTest:92`. Pending tidak membuka SN. Approval sah menghasilkan satu pembaruan. | PASS |
| Gemini R2-H1 | FAIL. Callback sesudah transkripsi melewati pemeriksaan buyer dan umur. | `TransactionProcessor::receive` di 242 menahan buyer berbeda dan umur minimal 89 hari, mencatat konflik status atau SN. `applySuccess` di 433 dan `holdExcessPrice` di 465 menahan harga berlebih. Transkripsi tetap berlabel operator. | `DualControlTest:74,93,165`, `ConsolidatedRemediationTest:330,401,414`, `TransactionHardeningTest:223,251`. Harga berlebih tetap di bukti, order awal tetap pending, tanpa event sukses. | PASS |
| Gemini R2-H2 | FAIL. Worker mati sesudah I/O dapat meninggalkan token yang menghalangi rekonsiliasi. | `routes/console.php:49`, `TransactionProcessor:548,701,724,758`. Pemeriksaan operator, OTP, kunci sesi dan baris, token, batas waktu, debit dan riwayat mendahului pelepasan lease. Status started tidak dibalik. | `TransactionHardeningTest:584,599,620,640`, `TransactionConcurrencyTest:431,456,480`. Balapan poller, recovery kedua, callback dan approval. Satu POST pada skenario worker mati sesudah kirim. | PASS |
| Gemini R2-H3 | FAIL. Pola kontak berkelompok dan tersamar lolos, label produk sah terlalu mudah tertahan. | `Suppliers/SerialNumber.php:109,154` memakai salinan deteksi dan konteks produk dari `app/Models/Transaction.php:60`. SN asli tidak dinormalisasi untuk keluaran. | `tests/Unit/SerialNumberTest.php:195` memuat 16 input risiko literal dari brief, tujuh positif dan pembanding ADMIN pada pulsa. Seluruh 143 kasus kelas lulus. | PASS |
| Gemini R2-H4 | FAIL. Pembatasan hanya pada route admin, bukti sesi berbasis waktu dan flash kode pemulihan. | `bootstrap/app.php:39,45`, `app/Http/Middleware/RequireAdminTwoFactor.php:20,45`, `TwoFactorGate:57`, `app/Http/Controllers/TwoFactorController.php:38,83`, `app/Models/User.php:61`. Gate web lintas route, sandi dan TOTP saat perubahan sensitif, proof terkait secret, respons sekali tampil dan no-store, pencabutan sesi database serta remember token. | `AdminTwoFactorTest:76,100,122,135,167,293` dan `TransactionConcurrencyTest:794`. Enrollment pada detik yang sama, reuse OTP, pemulihan dan perubahan email diuji. | PASS |
| Gemini R2-M1 dan Codex | FAIL. Audit dan ledger dapat diperbarui atau dihapus melalui DML. | Migrasi `2026_12_27_000002_seal_financial_journals.php:10,28` menolak UPDATE dan DELETE pada kedua jurnal. INSERT normal tetap berlaku. | `EvidenceIntegrityTest:106` pada SQLite dan MySQL. `LedgerInspectionTest:75` memakai fixture anomali khusus pengujian. | PASS untuk akun tanpa hak DDL |
| Gemini R2-M2 | FAIL. Perubahan dari pending terlalu longgar. | Migrasi kedua menambah guard lifecycle bersama trigger immutable sebelumnya. Status terminal memerlukan bentuk keputusan yang sesuai. Eksekusi hanya melalui transisi approved satu kali. | `EvidenceIntegrityTest:106`, penolakan, expiry, replay dan rollback pada `DualControlTest`. | PASS |
| Gemini R2-M3 | FAIL. Pembandingan longgar menyamakan string numerik berbeda. | `ApprovalService:174` dan `IntegrityKey:51` memeriksa MAC payload dan keputusan serta kesamaan JSON kanonik. Urutan key objek boleh berbeda. | `DualControlTest:306` membedakan 0123, 123 dan integer, menerima pertukaran urutan key. | PASS |
| Gemini R2-M4 dan Codex | FAIL. Pemeriksaan kelengkapan sebelumnya fokus ke terminal. | `Suppliers/SupplierEvidence.php:39,92,124` memeriksa HMAC, rantai, anchor, hitungan transaksi dan cakupan attempt. Hanya sentinel lokal network atau invalid_response pada started yang tidak memerlukan badan provider. | `EvidenceIntegrityTest:74,106` mencakup penghapusan jurnal dan anchor pending, termasuk rc 03. | PASS dalam batas kepercayaan DB |
| Gemini R2-M5 dan Codex | FAIL. Header event tidak ikut ditandatangani dan snapshot rusak dicoba berulang. | `WebhookService:22,150,210,274` menerapkan ID stabil, urutan, HMAC v2 dan karantina snapshot_invalid. `resources/views/api/docs.blade.php:72` dan `docs/openapi.yaml:10` menjelaskan kontrak. | `WebhookEventTest:32,92,201`, `TransactionConcurrencyTest:542` dan `WebhookRaceTest:158`. | PASS lokal, kompatibilitas reseller PARTIAL |
| Gemini R2-M6 dan Codex | PARTIAL. Durasi pemasok dan cakupan 8.4 belum memadai. | `.github/workflows/tests.yml` dan `wallet.yml` mencakup PHP 8.2 dan 8.4. Empat shard pemasok, empat suite MySQL lain, pemeriksaan engine, isolation, 13 trigger dan JUnit. | Pemetaan dari YAML dan filter PHP aktual lulus di MySQL lokal. Rincian di bagian 3. | PARTIAL sampai CI |
| Gemini R2-M7 | FAIL. Waktu input admin dianggap UTC dan tautan pengumuman tidak tersedia. | `AnnouncementService:15` membaca Asia/Jakarta dan menyimpan UTC. Tampilan admin dan sidebar menampilkan WIB dan rute pengumuman. | `AdminAnnouncementsAndFinanceTest:55` melintasi batas hari dan batas tepat kedaluwarsa. | PASS |
| Gemini R2-L1 | FAIL. Retensi satu baris meninggalkan percobaan gagal. | `LogRetention:71,104` memproses ID transaksi dalam kelompok 200, mengunci baris dan mengevaluasi tiap event. Baris legacy mengikuti event pertama. Retry, klaim aktif, karantina dan event tanpa keberhasilan dipertahankan. | `LogRetentionTest:19,105`, `WebhookEventTest:77` dan `TransactionConcurrencyTest:515`. Skenario 201 transaksi dan 402 baris serta persaingan dengan pengiriman lulus. | PASS |
| Gemini R2-L2 | PARTIAL. Pembacaan JSON berulang saat menahan refund. | Indeks `audit_subject_action` membatasi pencarian `TransactionProcessor::holdRefund` di 527 ke tipe, subjek, aksi sebelum memeriksa alasan JSON. `WalletService::adjust` di 95 memeriksa grant dan ID, menulis JSON audit tanpa pencarian JSON global. | Migrasi dan regresi refund/adjustment lulus, tiga kolom indeks terlihat di MySQL. Belum ada pengukuran EXPLAIN pada ukuran produksi. | PARTIAL untuk kinerja |
| Gemini R2-L3 | FAIL. Identitas operator dan transaksi OTP tidak seragam. | `app/Console/Commands/CreateAdminCommand.php:20` mengunci provisioning, `RecoverWebhookCommand.php:16` meminta OTP tersembunyi dan `WebhookService:322` memeriksanya dalam transaksi. `TransactionProcessor:724` menyatukan OTP dan recovery. | `AdminTwoFactorTest:100`, `TransactionHardeningTest:599`, `ConsolidatedRemediationTest:811`, `WebhookRaceTest:158`. | PASS untuk mutasi, PARTIAL untuk atribusi OS dan semua kegagalan awal |
| Codex Medium, otorisasi lintas pemanggil | FAIL. Helper publik mengandalkan pengecekan pemanggil. | `ApprovalService:354` mendelegasikan konsumsi ke titik mutasi. `ApprovalGrant:54` memeriksa transaksi, target, jenis, pelaku, masa berlaku dan konsumsi tunggal. `TransactionProcessor:606,665`, `FraudMonitor:256` dan `WalletService:59,95` memeriksa grant. `EvidenceArtifact:60,81` memverifikasi catatan pembukaan bukti. | `DualControlTest:63`, `RefundAuthorizationTest:55,119`, dua checker dan rollback audit. | PASS lokal |
| Codex Low, rotasi kunci | FAIL. Replay proposal membandingkan MAC baru langsung dengan MAC lama. | `ApprovalService:54,110,174` memverifikasi MAC tersimpan dengan `IntegrityKey::verify`. Proposal dan rilis SN memakai domain berbeda. | `DualControlTest:39` menguji A ke B, A sebagai previous key, replay identik, alasan berbeda, approval dan penghapusan A. | PASS untuk verifikasi MAC, rotasi infrastruktur NOT RUN |

## 3. Bukti eksekusi

PHP Laragon 8.4.12 pada Windows, PHPUnit 11.5.58, lingkungan testing tanpa .env produksi. Pengujian menggunakan provider dan endpoint palsu. SQLite memakai :memory:. MySQL berjalan pada loopback dengan datadir scratch, port sementara dan basis data terpisah per suite. Akun tes diberi hak pada schema tes sendiri. Hasil ini tidak mengukur latensi jaringan, performa server produksi, durabilitas listrik padam atau kompatibilitas layanan luar.

| Pemeriksaan | Hasil | Bukti |
|---|---|---|
| SQLite lengkap | PASS untuk 1.079 kasus yang berjalan | `sqlite-single-r6.log` dan XML, 1.128 terdaftar, 11.096 assertion, 49 skip, 0 kegagalan/error. Satu proses sekitar 273 detik. Pembagian tujuh proses menghasilkan angka identik dan tidak ditambahkan lagi. |
| MySQL 8.4.3 InnoDB, REPEATABLE-READ | PASS | 383 tes, 4.114 assertion, 0 skip/error/failure. Opsi fail-on-skipped, fail-on-warning, fail-on-incomplete dan fail-on-empty-test-suite. |
| Konkurensi | PASS | 30 TransactionConcurrencyTest dengan proses PHP terpisah, 611 assertion. Termasuk kode pemulihan dan TOTP yang sama, checker, callback, lease, poller, worker, pengiriman dan retensi. |
| Migrasi | PASS | `upgrade-r6.log`. Pada DB kosong, migrate menghasilkan 40 tabel InnoDB dan 13 trigger. Rollback dua langkah menyisakan 8 trigger dan migrate ulang mengembalikan 13. Binary log dan log_bin_trust_function_creators aktif. Bukti historis, rollback dengan event ganda dan penolakan perubahan jurnal diuji tersendiri oleh EvidenceIntegrityTest. |
| PHP 8.4, lint, Pint | PASS | 47 berkas PHP Ronde 3 di luar template Blade, `lint-r6.log` dan `style-r6.log`. Tampilan diuji melalui Laravel. |
| Composer | PASS untuk validate, BLOCKED untuk audit | `validate-r6.log` mencatat validate --strict berhasil. `audit-r6.log` mencatat audit --locked keluar 100 akibat COMPOSER_DISABLE_NETWORK=1. Tidak ada kesimpulan keamanan dependency terbaru. |
| Validasi statis CI | PASS untuk YAML dan pemetaan | PyYAML membaca dua workflow serta OpenAPI 3.0.3. Permissions contents read, suite, keberadaan path dan filter ReflectionClass diperiksa. Tidak menjalankan actionlint maupun validasi schema OpenAPI menyeluruh. |
| PHP 8.2 | NOT RUN | Runtime tidak tersedia di lingkungan uji. |
| Chrome | NOT RUN | MemberBrowserTest 9, OperationalPagesTest 1, SellerComparisonTest 1. Chrome tidak tersedia pada PATH. |
| GitHub Actions dan Ubuntu | NOT RUN | Perlu verifikasi aktual dua versi PHP, durasi termasuk setup, browser, audit online, build, tes arsip dan unggahan JUnit. |

### Pemetaan MySQL

| Log dan JUnit | Tes | Assertion | Waktu proses lokal |
|---|---:|---:|---:|
| r6wallettripaywebhook | 24 | 384 | 377 dtk |
| r6transactionconcurrency | 30 | 611 | 474 dtk |
| r6hardeningqueue | 164 | 1.328 | 568 dtk |
| r6transactionhardening | 74 | 642 | 765 dtk |
| r6supplier0 | 35 | 394 | 456 dtk |
| r6supplier1 | 25 | 441 | 266 dtk |
| r6supplier2 | 18 | 190 | 185 dtk |
| r6supplier3 | 13 | 124 | 136 dtk |

- Filter shard dipanggil dari kode PHP di `wallet.yml`. Total 91 SupplierRaceTest tanpa overlap. Batas job tetap 15 menit untuk wallet dan 20 menit untuk suite lain. Durasi di atas berasal dari proses lokal paralel. Belum ada pengukuran di runner GitHub.
- JUnit diperiksa berdasarkan nama kelas dan kasus termasuk dataset. Sebanyak 345 kasus MySQL juga berjalan pada SQLite. MySQL melengkapi 38 skip SQLite, terdiri dari TransactionConcurrencyTest 30, WalletRaceTest 6 dan TripayRaceTest 2. Total **1.117 kasus unik lulus dari 1.128**, dengan 11 browser NOT RUN.
- Reproduksi di lingkungan terisolasi harus memakai database disposable bersih, APP_ENV testing, APP_KEY uji, driver mock, mail dan cache array serta aset lokal terbangun. Jalankan `vendor/bin/phpunit --fail-on-incomplete --fail-on-warning --log-junit sqlite.xml` untuk SQLite. Untuk setiap entri matrix wallet, gunakan daftar files dan filter dari langkah PHPUnit di workflow dengan satu database baru per entri. Jangan menjalankan suite DDL terhadap database bersama. Pengujian anomali historis menonaktifkan trigger tertentu hanya pada fixture terisolasi.

### Sensitivitas

Pengujian awal delapan kasus pada salinan Ronde 2 menghasilkan lima assertion gagal, dua error dan satu kasus yang sudah hijau. Kasus hijau tersebut belum membedakan keputusan allFailed. Uji lanjutan memakai salinan baru `control-r2` dan `control-r3` dengan 13 kasus terpilih dan satu assertion langsung tambahan pada allFailed yang hanya ada di kedua salinan pembanding. Laporan tidak menggabungkan angka ini ke matriks utama.

- `control-r2.log` mencatat 11 kegagalan assertion dan dua error karena terdapat dua baris webhook saat tes mengharapkan satu. Perbedaan teramati mencakup SN dari proposal pending, keputusan allFailed, riwayat unsigned, callback berbeda, pola serial, keputusan numerik, akses admin, perubahan sandi dan WIB.
- `control-r3.log` mencatat 13 lulus dan 178 assertion. Tidak semua temuan mendapat eksperimen penghilangan guard satu per satu. Error jumlah baris webhook dan beda respons enrollment pada versi lama tidak membuktikan penyebab tunggal.
- Selama pengembangan, perubahan fixture yang menambah admin mengharuskan WebhookRaceTest memilih member secara eksplisit. Tes enrollment juga memuat ulang user setelah disable untuk mencerminkan request berikutnya. Keduanya diuji ulang dalam matriks final.

## 4. Aturan operasi dan risiko tersisa

**Transaksi dan bukti.** Kirim baru diizinkan hingga batas inklusif 15 menit menurut jam aplikasi. Setelah itu tidak boleh beralih penjual. Request started tanpa jawaban sah tetap pending/review. Hanya pengakuan 03 terverifikasi yang mengizinkan pemeriksaan referensi yang sama dalam batas umur. Setelah pelepasan lease, cek tersebut juga diblokir. Pastikan proses lama benar-benar berhenti sebelum menggunakan `h2h:settle-stopped` dengan `--sender-stopped` dan `--release-lease`, token yang tepat, admin aktif, alasan dan OTP melalui prompt. Status worker mati tidak membuktikan provider gagal. Eskalasi ke callback resmi atau verifikasi alternatif dua operator. Pantau antrean pending, keterlambatan callback dan harga melebihi max_cost. Harga berlebih perlu rekonsiliasi tersendiri. Harga hilang diberi tanda review dan tidak disebut sebagai harga aktual.

**Data historis.** Inventarisasi attempt tanpa jurnal tepercaya, pelepasan SN lama dan webhook tanpa payload sebelum migrasi. Migrasi menandai order pending tanpa bukti untuk review, tidak membuat tanda tangan provider. Data tidak lengkap dapat menahan dana sampai tersedia bukti. Baris legacy tanpa snapshot menggunakan proyeksi transaksi saat ini. MAC pelepasan lama tanpa ID approval tidak cukup untuk menampilkan SN. Hindari rollback setelah pelepasan baru tercatat. Migrasi binding menolak penghapusan kolom bila sudah ada sn_approval_id. Uji backup dan pemulihan pada salinan data seukuran produksi sebelum perubahan operasional.

**DBA dan kunci.** Trigger membatasi DML biasa. Hak DROP, ALTER, TRUNCATE, kemampuan mematikan trigger, pengembalian snapshot valid lengkap dan kompromi APP_KEY tetap merupakan batas kepercayaan. Hitungan pada transaksi juga berada dalam kendali DBA. Pisahkan akun migrasi dan aplikasi, tinjau hak TRIGGER serta kebijakan binary log, simpan checkpoint di penyimpanan eksternal yang tidak dapat ditulis ulang aplikasi, dan rekonsiliasi ledger. Jangan menyalin pengaturan global CI ke server tanpa peninjauan DBA. PostgreSQL dan MariaDB belum divalidasi. Target PostgreSQL pada PRD memerlukan implementasi trigger dan pengujian sendiri sebelum perpindahan.

**Rotasi.** Pastikan APP_PREVIOUS_KEYS tersedia untuk semua worker dan proses web selama masih ada bukti, proposal, pelepasan atau snapshot yang menggunakan kunci lama. Cadangkan kunci secara aman dan uji kemampuan baca sebelum dan sesudah rotasi. Menghapus kunci lama sebelum migrasi bukti dapat memblokir pembacaan. Prosedur penandatanganan ulang massal jurnal historis tidak dijalankan. Untuk snapshot_invalid, pulihkan kunci yang tepat, verifikasi kembali ciphertext dan target, lalu ajukan resend untuk event itu saja. Jika tetap gagal, tahan di karantina dan investigasi.

**Akses admin.** Siapkan dua manusia independen, akun aktif terverifikasi dan autentikator masing-masing. Dua akun yang dikuasai satu orang tidak menjamin pemisahan tugas. Jalankan sakustok:admin:create hanya dari terminal berizin. Bootstrap pertama menggunakan konfirmasi operator dan audit akun yang dibuat. Pembuatan berikutnya membutuhkan admin pemberi izin dan OTP. Enkripsi sesi dipaksa pada production di `config/session.php:50`. Gunakan SESSION_ENCRYPT=true, periksa driver database, cookie aman dan pencabutan sesi aktual. get_current_user pada PHP dapat merepresentasikan pemilik skrip. Gunakan identitas admin aplikasi dan log terminal terpusat untuk atribusi OS. Penolakan awal seperti argumen CLI tidak lengkap belum seluruhnya dicatat di audit database.

### Transisi webhook reseller

Pertahankan dua tanda tangan selama migrasi. Usulan masa migrasi minimum 90 hari sejak pemberitahuan reseller, tanpa penghentian otomatis. Dapatkan persetujuan pemilik dan bukti pengujian setiap reseller sebelum penghentian v1. Header lama X-SakuStok-Signature mencakup badan mentah saja. Integrasi yang sudah beralih harus mensyaratkan v2 dan menolak downgrade. Contoh pemeriksaan berikut menggunakan nilai header asli dan raw body sebelum decoding.

```php
$version = $request->header('X-SakuStok-Version');
$id = $request->header('X-SakuStok-Event-Id');
$type = $request->header('X-SakuStok-Event');
$sequence = $request->header('X-SakuStok-Sequence');
$signature = $request->header('X-SakuStok-Signature-V2');
abort_unless($version === 'v2' && $type === 'transaction.updated'
    && is_string($id) && \Illuminate\Support\Str::isUuid($id)
    && is_string($sequence) && preg_match('/^[1-9][0-9]*$/D', $sequence)
    && is_string($signature), 401);
$input = implode('.', [$version, $id, $type, $sequence]).'.'.$request->getContent();
abort_unless(hash_equals(hash_hmac('sha256', $input, $secret), $signature), 401);
```

Setelah verifikasi, catat penerimaan secara atomik per akun, mode dan event ID. Efek finansial hanya satu kali per trx_id. Urutan memakai ID pengiriman pertama, dapat tidak berurutan rapat dan tidak menjamin urutan kedatangan. Simpan urutan tertinggi agar pembaruan lama tidak menghapus SN terbaru. Balas 2xx untuk event duplikat yang telah diproses. Reseller yang hanya memeriksa trx_id berisiko kehilangan event pembaruan SN. Uji penerimaan reseller masih NOT RUN.

## 5. Syarat penutupan

Tinjau independen guard finansial, migrasi atas data historis, akses CLI dan pemulihan. Jalankan CI Ubuntu PHP 8.2 dan 8.4, browser, audit dependency online serta rehearsal rotasi kunci sebelum staging operasional. Pastikan operator, checkpoint eksternal, kebijakan retensi, kontrak reseller dan penanganan harga di atas batas disetujui sebelum pertimbangan produksi. Pekerjaan ini tidak memberi izin untuk tindakan Git atau rilis.

## 6. Inventaris perubahan Ronde 3

Daftar dibandingkan dengan manifest awal ditambah laporan Ronde 2. Berkas yang telah berubah sebelum Ronde 3 dan tidak disentuh kembali tidak dihitung.

- Diubah — `.github/workflows/tests.yml`
- Diubah — `.github/workflows/wallet.yml`
- Diubah — `app/Console/Commands/CreateAdminCommand.php`
- Diubah — `app/Console/Commands/RecoverWebhookCommand.php`
- Diubah — `app/Console/Commands/ResetAdminTwoFactor.php`
- Diubah — `app/Http/Controllers/Auth/PasswordController.php`
- Diubah — `app/Http/Controllers/ProfileController.php`
- Diubah — `app/Http/Controllers/TwoFactorController.php`
- Diubah — `app/Http/Middleware/RequireAdminTwoFactor.php`
- Diubah — `app/Models/Transaction.php`
- Diubah — `app/Models/User.php`
- Diubah — `app/Services/AnnouncementService.php`
- Diubah — `app/Services/ApprovalGrant.php`
- Diubah — `app/Services/ApprovalService.php`
- Diubah — `app/Services/EvidenceArtifact.php`
- Diubah — `app/Services/FraudMonitor.php`
- Diubah — `app/Services/IntegrityKey.php`
- Diubah — `app/Services/LogRetention.php`
- Diubah — `app/Services/Suppliers/AttemptEvidence.php`
- Diubah — `app/Services/Suppliers/SerialNumber.php`
- Diubah — `app/Services/Suppliers/SupplierEvidence.php`
- Diubah — `app/Services/TransactionProcessor.php`
- Diubah — `app/Services/TwoFactorGate.php`
- Diubah — `app/Services/WebhookService.php`
- Diubah — `bootstrap/app.php`
- Diubah — `config/session.php`
- Baru — `database/migrations/2026_12_27_000001_bind_transaction_evidence.php`
- Baru — `database/migrations/2026_12_27_000002_seal_financial_journals.php`
- Baru — `docs/ROUND_3_SECURITY_REMEDIATION_REPORT.md`
- Diubah — `docs/openapi.yaml`
- Diubah — `resources/views/admin/announcements.blade.php`
- Diubah — `resources/views/api/docs.blade.php`
- Diubah — `resources/views/components/admin/layout.blade.php`
- Diubah — `resources/views/profile/partials/update-password-form.blade.php`
- Diubah — `resources/views/profile/partials/update-profile-information-form.blade.php`
- Diubah — `resources/views/profile/two-factor.blade.php`
- Diubah — `routes/console.php`
- Diubah — `tests/Feature/AdminAnnouncementsAndFinanceTest.php`
- Diubah — `tests/Feature/AdminTwoFactorTest.php`
- Diubah — `tests/Feature/ConsolidatedRemediationTest.php`
- Diubah — `tests/Feature/DualControlTest.php`
- Diubah — `tests/Feature/EvidenceIntegrityTest.php`
- Diubah — `tests/Feature/FraudLogLinksTest.php`
- Diubah — `tests/Feature/LedgerInspectionTest.php`
- Diubah — `tests/Feature/LogRetentionTest.php`
- Diubah — `tests/Feature/RefundAuthorizationTest.php`
- Diubah — `tests/Feature/SupplierRaceTest.php`
- Diubah — `tests/Feature/TransactionConcurrencyTest.php`
- Diubah — `tests/Feature/TransactionHardeningTest.php`
- Diubah — `tests/Feature/TwoFactorAndAccountTest.php`
- Diubah — `tests/Feature/WalletRaceTest.php`
- Diubah — `tests/Feature/WebhookEventTest.php`
- Diubah — `tests/Feature/WebhookRaceTest.php`
- Diubah — `tests/LiveOrderScenario.php`
- Diubah — `tests/TestCase.php`
- Diubah — `tests/Unit/SerialNumberTest.php`
- Diubah — `tests/transaction-actor.php`
