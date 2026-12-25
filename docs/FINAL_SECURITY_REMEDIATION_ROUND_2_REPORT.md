# Laporan remediasi keamanan final, ronde 2

Tanggal: 25 Desember 2026. Status: **siap diaudit ulang, belum siap soft launch.** Tidak ada commit, push, PR, deploy, atau akses produksi. Semua pemasok, webhook dan pembayaran dalam pengujian dipalsukan.

Istilah status: PASS, FAIL, PARTIAL, NOT RUN.

## 1. Snapshot dan manifest

| Item | Nilai |
|---|---|
| Branch | `feat/ariq/ci-transaction-hardening` |
| HEAD | `c00dfd74493ccb3c37329b2e080adeca9a501189` (tidak berubah) |
| Staging | 0 berkas |
| Perubahan lokal | 72 berkas terlacak diubah, 41 berkas baru (9 di antaranya dokumen yang sudah ada sebelum ronde ini), ditambah laporan ini |
| Manifest kandidat | 576 berkas, SHA-256 atas manifest `0638a6081b5bd8154770d4e9833c39fc6e5dd7f271205ea64d0c646ad12f87f3` |

Manifest dibuat sekali setelah kode dibekukan, lalu dibandingkan sesudah tiap kelompok pengujian: identik. Laporan ini ditulis sesudahnya dan tidak masuk manifest. Seluruh angka di bagian 14 berasal dari snapshot itu, kecuali yang ditandai "salinan".

Hash utama untuk pencocokan cepat:

| Berkas | SHA-256 (16 digit awal) |
|---|---|
| `app/Services/WalletService.php` | `e872c242113c4b1b` |
| `app/Services/TransactionProcessor.php` | `0e57fdbcbab2573d` |
| `app/Services/ApprovalService.php` | `ff072338f6c9fb39` |
| `app/Services/ApprovalGrant.php` | `cd0d6df801959e18` |
| `app/Services/TwoFactorGate.php` | `baac0856f4b13ae3` |
| `app/Services/WebhookService.php` | `dcdca236d0249e52` |
| `app/Services/Suppliers/AttemptEvidence.php` | `435aba7e391fc5f5` |
| `app/Services/Suppliers/SupplierEvidence.php` | `c6f4eac416b824da` |
| `app/Services/Suppliers/SerialNumber.php` | `843c8f8bb1168f4e` |
| `database/migrations/2026_12_26_000001_harden_evidence_and_approvals.php` | `d3b49253feb8a065` |
| `.github/workflows/wallet.yml` | `b059fa1b7fcaaf30` |
| `.github/workflows/tests.yml` | `538978bf84d1e50d` (tidak diubah) |

## 2. Daftar temuan

Teks lengkap laporan reviewer ronde 2 tidak tersedia di repositori. Pemetaan memakai uraian dalam instruksi remediasi. "Ditutup lokal" berarti kode diperbaiki dan regresinya lulus di mesin ini. Penutupan resmi tetap keputusan reviewer.

| Temuan | Status | Tes regresi utama |
|---|---|---|
| Codex High 1: refund dapat dipanggil langsung | Ditutup lokal | `RefundAuthorizationTest`, `TransactionConcurrencyTest` |
| Codex High 3 / N-04: keaslian bukti alternatif | Ditutup lokal, batas di bagian 15 dan 16 | `DualControlTest`, `EvidenceIntegrityTest` |
| N-01: webhook multi-event | Ditutup lokal | `WebhookEventTest`, `AdminWebhookHistoryTest` |
| N-02: integritas bukti | Ditutup lokal, batas DBA di bagian 8 | `EvidenceIntegrityTest` |
| N-03: klasifikasi SN | PARTIAL. 20 bypass dan 3 false positive yang tercantum ditutup. Instruksi menyebut 22, dua lainnya tidak tercantum | `SerialNumberTest`, `WebhookEventTest` |
| N-04 / N-08: replay keputusan, pemalsuan payload | Ditutup lokal | `DualControlTest`, `EvidenceIntegrityTest` |
| N-05: 2FA admin wajib | Ditutup lokal | `AdminTwoFactorTest` |
| N-07: deadlock dan snapshot basi | Ditutup lokal | `TransactionConcurrencyTest` |
| N-09: tinjauan deposit | Ditutup lokal | `DualControlTest` |
| N-10: urutan kunci bukti alternatif | Ditutup lokal | `DualControlTest`, `TransactionConcurrencyTest` |
| Codex: audit batch, antrean sync, rollback migrasi | Ditutup lokal | `AdminBatchAtomicityTest`, `EvidenceIntegrityTest` |
| Codex High 2, N-06, N-11 | **Tidak dapat dinyatakan ditutup.** Tidak diuraikan dalam instruksi. Regresi High 2 dari ronde 1 tetap lulus | `ConsolidatedRemediationTest` |

## 3. Penyebab

- **Refund.** Pemeriksaan bukti hanya ada di pemanggil. `WalletService::refund()` sendiri hanya mencocokkan debit.
- **Bukti alternatif.** Ketikan admin disimpan di kolom yang sama dengan respons pemasok, dan menutup tinjauan otomatis.
- **Webhook.** Keputusan kirim dan kirim ulang melihat semua baris transaksi. Keberhasilan event pertama menghalangi event kedua.
- **Bukti.** Rantai hash tanpa kunci dapat dihitung ulang, dan tabel kosong dianggap utuh.
- **Persetujuan.** Hash payload tanpa kunci dapat dipalsukan bersama isinya. Pengaju dan pemeriksa mengunci baris dengan urutan berlawanan.
- **2FA.** Opsional untuk admin, dan satu kode dapat dipakai berulang dalam jendela 90 detik.
- **Batch.** Kewenangan dibaca sekali di awal, sedangkan audit ditulis sekali di akhir.

## 4. Desain perbaikan

- `AttemptEvidence::refundBlock()` menjadi satu-satunya definisi "dana boleh kembali". Dipakai prosesor dan dompet.
- `IntegrityKey` menurunkan kunci HMAC per tujuan dari `APP_KEY`. Kunci tidak ada di basis data.
- `ApprovalGrant` memeriksa tanda tangan persetujuan dan memakainya tepat satu kali di transaksi yang sama dengan tindakannya.
- `TwoFactorGate` memakai kode di bawah kunci akun, di transaksi yang sama dengan tindakannya.
- Setiap mutasi admin mengunci pelaksana lebih dulu, dan auditnya berada di transaksi yang sama.

## 5. Perubahan migrasi

| Migrasi | Perubahan |
|---|---|
| `2026_12_24_000001`, `2026_12_25_000001` (belum pernah dirilis) | `down()` menolak bila datanya akan hilang |
| `2026_12_26_000001` (baru) | Bukti bertanda HMAC, jangkar, artefak, kolom persetujuan, `conflict_at`, snapshot webhook, `two_factor_last_step`, 8 trigger |

- Diuji di MySQL 8.4: maju, rollback kosong, lalu maju lagi (PASS).
- Tanpa hak membuat trigger, migrasi berhenti sebelum mengubah tabel aplikasi (PASS, galat 1419 nyata). Produksi memerlukan hak `TRIGGER`, dan `log_bin_trust_function_creators=1` atau SUPER bila binary log aktif.
- Migrasi menolak bila tabel bukti atau persetujuan sudah berisi data format lama. Data tidak dihapus.
- PostgreSQL belum didukung migrasi ini dan ditolak dengan pesan jelas. PRD menyebut PostgreSQL sebagai target produksi, jadi trigger padanannya perlu dibuat sebelum pindah.

## 6. Persetujuan dua admin

- Tindakan: bukti alternatif, pelepasan SN, refund manual, penutupan tinjauan transaksi, koreksi saldo, penutupan tinjauan deposit, penutupan alert finansial.
- Urutan kunci tunggal: kunci sesi pesanan, akun menurut ID menaik, persetujuan, target, saldo. Didokumentasikan di `ApprovalService`.
- Kiriman ulang keputusan hanya diterima bila identik. Alasan, keputusan, pemeriksa, pengajuan atau hasil pemeriksaan yang berbeda ditolak.
- Pengajuan kedaluwarsa berstatus `expired`, tidak pernah `rejected`. Setiap percobaan terlambat diaudit.
- Bukti alternatif: pengaju melampirkan artefak asli, sumber, referensi dan waktu. Pemeriksa wajib membuka artefak (diaudit) dan mengetik ulang referensi, tujuan dan status dari sumber resmi. Nilai pengaju tidak ditampilkan kepadanya.
- Hasilnya selalu `operator_transcription`. SN dan harga ketikan dibuang, tinjauan tetap terbuka, dan bukti pemasok yang bertentangan menimbulkan konflik yang tidak dapat ditutup dua admin.

## 7. 2FA admin

- Seluruh route `admin.*` memakai middleware `admin.2fa`. Tes memeriksa daftar route sebenarnya, bukan contoh.
- Admin tanpa 2FA hanya mencapai halaman pemasangan. Sesi yang tidak melewati kode dikeluarkan.
- Kode sekali pakai lewat `two_factor_last_step`. Dua proses dengan kode sama: tepat satu berhasil (MySQL, PASS).
- Batas 5 kegagalan per akun dan 20 per IP per 5 menit. Kegagalan tercatat di `security_events`.
- Kode pemulihan hanya untuk masuk atau mengganti autentikator. Pemulihan admin memerlukan kode autentikator admin lain dan diaudit.

## 8. Integritas bukti

- HMAC mencakup isi, transaksi, upaya, urutan, sumber, tingkat kepercayaan, referensi, tanda tangan, klasifikasi, pelaku, waktu dan hash sebelumnya. Isi dienkripsi.
- Jangkar menyimpan jumlah dan hash terakhir dengan HMAC sendiri, di transaksi yang sama.
- 18 cara pengubahan sesudah trigger dimatikan semuanya terdeteksi dan menahan refund, di SQLite dan MySQL 8.4 (PASS).
- **Batas DBA.** DBA dapat mematikan trigger atau `TRUNCATE`. Itu terdeteksi tanpa `APP_KEY`, kecuali pengembalian bukti dan jangkar bersama-sama ke keadaan lama yang pernah sah. Pemegang `APP_KEY` sekaligus akses tulis basis data dapat memalsukan keduanya.
- Rotasi `APP_KEY` wajib mengisi `APP_PREVIOUS_KEYS`. Tanpa itu refund tertahan.

## 9. Klasifikasi SN

- 20 bypass yang tercantum ditahan, 3 false positive lolos (142 tes, PASS).
- SN beralasan `contact`, `phone_like` atau `unicode` dapat dilepas dua admin. Nilainya diambil dari bukti pemasok yang utuh, tidak dapat diketik atau diganti. Pelepasan memicu event webhook baru.
- SN kosong, markup, atau berisi baris baru tidak pernah dapat dilepas.
- Klasifikasi berbasis aturan. Penyamaran baru tetap mungkin.

## 10. Otorisasi refund

- `failAndRefund()` (otomatis): perubahan `pending` ke `failed` dan pengembalian dana satu operasi.
- `refund(order, approvalId)` (manual): memakai satu persetujuan sah tepat satu kali.
- Tidak ada `force`. Refund ditolak bila ada token kirim aktif, debit tidak cocok, sudah dikembalikan, konflik, bukti tidak utuh, supplier dipilih tanpa upaya, atau satu saja upaya belum terbukti final.
- 15 kondisi pada pemanggilan langsung dan 5 pada jalur otomatis: dana tidak bergerak (PASS).

## 11. Webhook multi-event

Skenario lengkap lulus: Event 1 diterima dengan SN kosong, SN dilepas dua admin, Event 2 gagal HTTP 503, admin mengirim ulang, Event 2 diterima, Event 1 tidak terkirim ulang, dan keduanya tampil terpisah. Isi event dibekukan terenkripsi serta terikat ke transaksi dan event.

**Perubahan kontrak:** reseller wajib melakukan deduplikasi dengan `X-SakuStok-Event-Id`, bukan hanya `trx_id`. Reseller yang membuang `trx_id` berulang akan kehilangan pembaruan SN. Panduan, halaman dokumentasi API dan OpenAPI sudah diubah. Header itu tidak ikut ditandatangani, sehingga efek keuangan tetap satu kali per `trx_id`.

## 12. Antrean dan retry

- Satu proses `queue:work` dengan antrean basis data menerima job terkunci, merilisnya dengan jeda 5 detik, lalu menjalankan ulang job yang sama dan mengirim tepat satu POST (MySQL, jam nyata, `CACHE_STORE=database`, PASS).
- Driver `sync` tidak dapat menjalankan ulang job. Cek ulang yang terkunci ditolak dengan kode 29, tanpa POST dan tanpa perubahan pesanan.
- Retensi menghapus riwayat webhook satu transaksi sekaligus, sehingga event tidak kehilangan pasangannya.

## 13. Workflow CI

- `tests.yml` tidak diubah: PHP 8.2 dan 8.4, `composer audit --locked`, `test-release.sh`.
- `wallet.yml`: empat job MySQL terpisah tetap ada, ditambah satu job `TransactionConcurrencyTest` di PHP 8.4. Nama job memuat versi PHP. `SupplierRaceTest` tidak digandakan.
- Langkah baru: verifikasi versi PHP, izin trigger untuk akun uji, dan pemeriksaan 8 trigger. Kata sandi root hanya untuk kontainer uji sekali pakai.
- Batas waktu tidak dinaikkan pada ronde ini. Sintaks YAML valid (PASS).
- **GitHub Actions: NOT RUN.** Tidak ada klaim CI lulus.

## 14. Hasil pengujian

| Pemeriksaan | Hasil | Rincian |
|---|---|---|
| SQLite penuh, PHP 8.4.12 | PASS | 1.102 tes, 0 gagal, 42 dilewati (31 khusus MySQL, 11 memerlukan Chrome). Dijalankan dalam 8 proses, jumlah cocok dengan `--list-tests` |
| MySQL 8.4.3 InnoDB, PHP 8.4.12 | PASS | 360 dari 360 tes, 3.560 asersi, 0 dilewati, `REPEATABLE-READ` |
| Multi-proses OS | PASS | `TransactionConcurrencyTest` 23 tes, `SupplierRaceTest` 91, `WalletRaceTest` 6, `TripayRaceTest` 2, `WebhookRaceTest` 16 |
| PHP 8.2 | NOT RUN | Tidak terpasang di mesin ini. Sintaks lolos di 8.3 dan 8.4. Lint 8.1 hanya menolak konstanta trait, fitur 8.2 |
| 11 tes peramban (salinan kode yang sama) | PARTIAL | 10 lulus memakai Microsoft Edge. 1 NOT RUN karena `playwright-core` tidak terpasang |
| `deploy/test-release.sh` | PARTIAL | Lulus. Dua bagian POSIX dilewati di Windows dan hanya berjalan di Linux |
| `composer audit --locked` | PASS | Tidak ada advisory |
| Pint | PASS | Berkas yang diubah, kecuali sepuluh yang sudah gagal sebelum pekerjaan ini dan dibiarkan |

Dua run MySQL sebelumnya pada snapshot ini tidak lengkap karena kesalahan skrip runner: 48 tes, lalu 147 tes. Pencocokan jumlah menangkapnya. Run pertama tidak dipakai. Angka 360 adalah gabungan run kedua (147) dan run untuk delapan berkas sisanya (213), tanpa tumpang tindih, dengan manifest yang sama.

**Uji ketajaman tes.** Di salinan scratch, 11 perbaikan dicabut satu per satu. Sembilan langsung membuat tes gagal. Dua lainnya (pemakaian persetujuan sekali dan langkah TOTP) punya dua lapisan pengaman, dan tes gagal setelah kedua lapisan dicabut.

## 15. Risiko tersisa

1. Dua admin yang bersekongkol, atau satu orang yang memegang dua akun beserta autentikatornya, tetap dapat meloloskan transkripsi palsu.
2. `transaction_attempts.raw_response` tetap teks biasa untuk operasional, termasuk SN. Enkripsi hanya pada riwayat bukti, artefak dan snapshot webhook.
3. Upaya sebelum migrasi dinilai dari `raw_response` lama karena tidak punya bukti bertanda tangan. Batasnya bertanda HMAC dan tidak dapat digeser.
4. Minimal dua admin aktif dengan 2FA harus siap sebelum rilis. Sesudah rilis semua admin wajib masuk ulang.
5. Durasi di runner GitHub belum diketahui. Lokal, jumlah waktu `SupplierRaceTest` 27 menit saat delapan lajur berbagi satu server dan disk, sedangkan batas job 20 menit. Bila job itu melewati batas, suite perlu dipecah, bukan batasnya dinaikkan.
6. Hak trigger akun basis data produksi belum diperiksa.

## 16. Temuan yang memerlukan bukti pemasok

- Pesanan dengan bukti pemasok yang bertentangan tetap tertahan. Tidak ada jalur dua admin untuk menutupnya tanpa pernyataan resmi Digiflazz.
- Digiflazz tidak menyediakan ekspor dashboard bertanda tangan yang dapat diverifikasi mesin sejauh yang diketahui proyek ini. Keaslian artefak bergantung pada pemeriksaan manusia, sehingga tidak pernah berstatus `verified_provider`.
- Pesanan timeout tanpa pengakuan rc 03 menunggu callback sah atau bukti alternatif. Sistem tidak menebak hasilnya.

## 17. Syarat audit ulang

1. Reviewer mencocokkan hash bagian 1 sebelum memulai.
2. Reviewer memberikan uraian N-06, N-11, Codex High 2, dan dua bypass SN yang tidak tercantum.
3. GitHub Actions dijalankan setelah pemilik mengizinkan push: semua job `tests.yml` dan lima job `wallet.yml`, termasuk PHP 8.2 dan bagian POSIX uji rilis.
4. Migrasi diuji pada salinan basis data staging dengan hak akun yang sama seperti produksi.
5. Fokus yang disarankan: `AttemptEvidence::refundBlock`, `ApprovalGrant`, urutan kunci `ApprovalService`, `SupplierEvidence::rows`, `WebhookService::eventRows`, dan `RequireAdminTwoFactor`.
