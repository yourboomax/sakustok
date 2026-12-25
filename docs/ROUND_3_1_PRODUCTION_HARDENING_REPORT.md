# Ronde 3.1 — Penguatan transaksi dan akses administratif

25 Desember 2026 · `feat/ariq/round-3-1-production-hardening` · base `14853978d70b033e2ddf8cdc859e4140bee5f0ff` (squash PR #103)

**Hasil pengujian HEAD lokal — PASS. Status keseluruhan — PARTIAL.** Ruang lingkup meliputi R3-NEW-M1 dan L1–L4 dari Gemini Neon Independent Re-Audit Round 3, dengan keputusan awal *APPROVE WITH CONDITIONS*. Persetujuan produksi tetap terpisah. Tidak ada push, PR, merge, akses server, deployment atau transaksi nyata.

## Baseline dan batas kerja

- Root `D:\sakustok\sakustok`. Mulai dari `feat/ariq/ci-transaction-hardening` di `6a1e542af3dc233dce29409fdeac4480d5f2908e`. Tidak ada perubahan tracked atau staging. Delapan dokumen lokal yang belum dilacak dibiarkan di tempatnya.
- `origin` masih menunjuk `omnisaku/sakustok`. Setelah fetch, SHA main sama dengan referensi main `yourboomax/sakustok` dan tree sama dengan branch lama. Main lokal maju secara fast-forward dari `c00dfd7`. Branch baru dibuat dari main. URL dan identitas Git tidak diubah. Email penulis cocok dengan riwayat #103. Keterkaitan privat email ke akun GitHub tidak diverifikasi melalui API.
- Dasar peninjauan mencakup PRD bagian 5, laporan remediasi Ronde 3, dan seluruh laporan Gemini yang tersedia lokal sebagai `docs/Markdown yang ditempel (1)(20261225-110802).md`. Berkas Gemini dan delapan dokumen lokal tidak ikut commit. Tidak ada migrasi baru, perubahan migrasi historis, perubahan workflow maupun penghapusan artefak QA.

## M1 — Rekonsiliasi biaya pemasok di atas batas

### Alur dan batas kewenangan

| Tahap | Pesanan dan attempt | Uang, SN dan webhook |
|---|---|---|
| Reservasi | Pesanan pending, rujukan pemasok dan SKU terikat pada attempt | Satu debit sesuai harga jual, biaya awal dan batas disimpan |
| Sukses dengan biaya positif ≤ batas | Jalur normal `applySuccess` termasuk tepat pada batas | Biaya aktual, inspeksi SN, penjadwalan hasil akhir |
| Sukses di atas batas | `holdExcessPrice` mempertahankan attempt success, order pending, needs_review dan evidence | Biaya awal tetap, tanpa debit baru, refund, failover, SN atau webhook sukses |
| Pengajuan | Snapshot tersimpan di approval pending selama 24 jam | Hanya catatan dan alasan dari maker, tanpa mutasi uang |
| Tolak atau kedaluwarsa | Keputusan tersimpan, order tetap pending untuk review | Tanpa pelepasan atau pembalikan. Proposal baru memerlukan ID baru dan bukti valid |
| Setuju dan eksekusi | Grant dikonsumsi satu kali, status berganti secara kondisional menjadi success | Cost aktual, harga jual dan ledger tetap, SN sesuai kebijakan, satu event final bila webhook terkonfigurasi |

`evidenceTarget` melayani attempt yang masih pending. `resolvable` menangani jalur lain yang tidak menjangkau pasangan success/pending ini. Memasukkan transkripsi baru akan mengaburkan sumber bukti. Aksi khusus `transaction.reconcile_excess_cost` tersedia pada halaman transaksi dan antrean approval melalui ApprovalController, ApprovalProposalRequest dan ApprovalDecisionRequest.

1. Maker aktif menggunakan step-up dan memberikan alasan serta catatan rekonsiliasi (5–200 karakter). `ApprovalService::prepare` meminta `TransactionProcessor::excessCost` menghitung snapshot di bawah kunci pesanan. Cakupan terbatas ke produksi live, pending untuk review, tanpa token kirim, SN, atau konflik. Debit asli harus cocok dan belum dikembalikan. Buyer harus sama, seluruh attempt sebelumnya harus terbukti gagal.
2. Attempt terakhir harus sudah dimulai, sukses, cocok dengan produk pemasok dan biaya permintaan, serta bebas transkripsi approval. `AttemptEvidence::verified` dan `SupplierEvidence::rows` memeriksa rantai bukti, identitas dan kecocokan respons. Hanya bukti sukses terverifikasi dengan referensi dan data asli yang sama diterima. Harga harus berupa rupiah bulat positif yang dapat diparsing. Bukti hilang, rusak, kedaluwarsa, buyer berbeda, atau sukses yang bertentangan menghentikan rekonsiliasi. Duplikat identik mempertahankan referensi pertama.
3. Snapshot mengikat transaksi, member, identitas buyer, attempt, produk, SKU, referensi pemasok, ID/hash/sumber/waktu bukti, biaya awal, batas, harga aktual dan jual, selisih, margin, rugi dan catatan. MAC proposal mengikat payload, maker, target, aksi, waktu, masa berlaku, alasan dan ID permintaan. Checker aktif yang berbeda menggunakan TOTP, ID keputusan dan alasan keputusan sendiri. MAC keputusan mengikat checker dan proposal. Perubahan data komersial ditolak. Replay identik mengembalikan hasil yang sama, pemakaian ID dengan input berbeda ditolak.
4. `ApprovalService::decideLocked`, `ApprovalGrant::consume` dan `TransactionProcessor::reconcileExcessCost` menggunakan kunci pengiriman yang sama dengan callback serta transaksi DB untuk keputusan, OTP, konsumsi grant, pembacaan ulang snapshot, finalisasi, penjadwalan dan audit. Snapshot harus identik. Kegagalan audit membatalkan seluruh perubahan. Catatan `transaction.excess_cost_reconciled` memuat maker, checker, ID approval, biaya, dampak, alasan, rujukan bukti dan status SN. Audit proposal dan keputusan melengkapi jejak append-only.
5. `finish` tidak memanggil debit tambahan atau refund pada sukses. Margin = harga jual − biaya aktual. Selisih = aktual − batas. Rugi = maksimum dari nol dan nilai negatif margin. Contoh harga jual Rp19.500, batas Rp19.000 dan aktual Rp21.000 menghasilkan selisih Rp2.000, margin −Rp1.500 dan rugi Rp1.500. Antrean persetujuan menampilkan dampak komersial sebelum keputusan. Pemilik perlu menetapkan siapa yang berwenang menerima kerugian dan penanganan akuntansinya. Tidak ada tagihan tambahan otomatis.
6. `Transaction::memberSn`, `MemberPanel::orderStatuses` dan `ApprovalGrant::serialReleased` menahan SN pending dan memverifikasi kembali grant terlaksana, nilai biaya, batas, inspeksi kategori dan MAC `sn.excess.v1` atas byte SN, target, attempt, approval, checker dan waktu eksekusi. SN mencurigakan tetap memerlukan `transaction.release_sn` terpisah dengan bukti asli. Tidak ada kolom penggantian SN bebas. Event pelepasan terpisah dapat menyusul. Satu event sukses logis dapat mengalami beberapa upaya HTTP, sehingga penerima tetap perlu deduplikasi.

## L1 — Pemisahan akun admin dan H2H

Autentikasi API sebelumnya terpisah dari invalidasi sesi web. `CredentialService::issue` mengunci dan membaca ulang akun member. `AuthenticateH2h::handle` menolak pemilik admin termasuk untuk kunci lama. `TransactionService` memeriksa ulang akses di bawah kunci saat reservasi. Validasi peran dipisahkan dari UPDATE last_used_at setelah uji InnoDB menemukan saling tunggu saat penguncian akun. Uji ulang mencakup pencabutan, rotasi, perubahan IP dan promosi member menjadi admin.

`TwoFactorGate::resetAdmin` dan `TwoFactorController::destroy` memanggil `CredentialService::revokeForAdminReset` dalam transaksi yang sama dengan perubahan 2FA. Semua kunci aktif milik target, baik sandbox maupun production, memperoleh revoked_at dan revoked_reason (`admin_2fa_reset` atau `admin_2fa_disabled`). Audit menyimpan actor, target, alasan, mode dan jumlah. Kunci yang sudah dicabut tetap memiliki riwayatnya. Kunci reseller lain tidak berubah. Reset paralel hanya menghasilkan satu mutasi berhasil. Integrasi internal kelak memerlukan keputusan arsitektur pemilik.

## L2 — Sesi setelah perubahan kata sandi

Sebelumnya step-up tidak membatalkan sesi perangkat lain. `PasswordController::update` dan `TwoFactorGate::accountChange/changePassword` memeriksa kata sandi saat ini dan TOTP admin di bawah kunci akun. Pembaruan hash, konsumsi OTP, `revokeAdminSessions` (sesi database dan rotasi remember_token) serta event `auth.admin_password_changed` bersifat atomik. Sesudah commit, guard menggunakan user terbaru, ID sesi diregenerasi dengan penghapusan ID lama, dan proof `RequireAdminTwoFactor` diperbarui untuk perangkat saat ini. Proof terikat pada hash kata sandi, sehingga proof lama tidak lagi valid. Sesi admin lama saat rollout dapat meminta login ulang.

`NewPasswordController::store` membatasi broker publik ke member dan memeriksa ulang peran serta email di bawah kunci. Token publik tidak dapat mengubah password admin, termasuk saat peran berubah. Perubahan biasa oleh member tidak menjalankan pencabutan sesi admin.

## L3 — Klasifikasi SN

Pencarian frasa CJK tunggal, daftar TLD terbatas dan pengecualian token berdasarkan satu segmen tarif menyebabkan kontak lolos. `SerialNumber::inspect/checkCopy` memeriksa konteks 客服, 微信, 联系 dan 联系客服 serta bentuk domain dengan jalur, query, port, punycode, Unicode dan karakter lebar penuh. Domain tanpa jalur memakai sinyal tambahan termasuk lima TLD berisiko. `plnToken`, `withoutCustomerInitials` dan `phoneReason` menilai struktur token, nama, tarif, daya dan segmen kontak. Nama dan inisial pelanggan yang sah tetap bisa lewat. Normalisasi hanya pada salinan deteksi. Fixture positif menguji kesamaan byte dan kategori produk. Lampiran mencakup seluruh input SerialNumberTest.

## L4 — Audit CLI, approver dan bukti historis

- `AdminAudit::cli` membedakan actor aplikasi terverifikasi dari proses. Audit merekam command, UUID korelasi, waktu, target, alasan, hasil, PID dan effective UID dari POSIX atau sumber unavailable. UID adalah akun proses. Penolakan tidak diberi actor terverifikasi berdasarkan klaim pengguna. Tidak menyimpan argv, OTP, token autentikasi atau identitas dari environment.
- `CreateAdminCommand::handle` menormalisasi email dengan trim dan strtolower, memvalidasi format, peran, status, verifikasi email, 2FA dan pemisahan akun. Bootstrap pertama tetap memerlukan akses terminal interaktif dan konfirmasi eksplisit, dengan actor aplikasi kosong. Saat baru ada satu admin, penambahan admin kedua memerlukan persetujuan dan TOTP admin yang ada. Mulai dua admin, pengaju wajib memakai `--actor`, approver berbeda dan kedua TOTP dikonsumsi atomik. Daftar admin dikunci dan diperiksa ulang dalam urutan ID.
- `RecoverWebhookCommand`, `ResetAdminTwoFactor`, `routes/console.php`, `TransactionProcessor::settleStoppedSend` dan `WebhookService::recoverStopped` mencatat hasil dan penolakan termasuk parameter awal, otorisasi, OTP, token dan sender aktif. `--sender-stopped` merupakan keterangan operator. Event sender_recovered mencatat pemulihan saja. Jejak sender_stopped historis tetap diperhitungkan. Saat POST webhook, kunci cache berdurasi 30 detik berbasis hash token membantu mendeteksi sender aktif. Operator tetap harus memeriksa supervisor dan proses lain. Perintah katalog, monitoring, retensi dan integrasi lain tidak memperoleh kebijakan provisioning baru.
- Pencarian referensi mencakup aplikasi, command, test dan migrasi. Pembaca `SupplierEvidence::baseline()` yang tidak memiliki pemanggil aktif dihapus. Uji integritas menggunakan bukti per transaksi. Setting historis, rantai bukti, audit dan migrasi lama dipertahankan. ID historis tidak membuktikan kelengkapan bukti.

## Validasi dan bukti pengujian

Salinan QA terpisah tanpa konfigurasi rahasia aplikasi. Windows, PHP 8.4.12, PHPUnit 11.5.58, SQLite in-memory, MySQL **8.4.3 InnoDB REPEATABLE READ** pada loopback dengan tiga skema disposable berbeda. Data buatan, driver dan HTTP simulasi. Migrasi dan pengujian trigger hanya pada basis data QA. Uji konkurensi memakai proses terpisah. Jumlah antarbaris yang tumpang tindih tidak dijumlahkan.

| Pengujian | Kasus | Assertion | Dilewati | Hasil |
|---|---|---|---|---|
| SQLite lengkap | 1187 | 11814 | 40 | 1147 lulus |
| MySQL inti | 140 | 1433 | 0 | PASS |
| MySQL konkurensi transaksi | 32 | 654 | 0 | PASS |
| MySQL kredensial, wallet, webhook dan TriPay | 29 | 433 | 0 | PASS |
| SQLite CLI dan pemulihan terpilih | 47 | 794 | 0 | PASS |

Seluruh 40 kasus yang dilewati SQLite ditemukan berdasarkan kelas dan nama kasus dalam hasil MySQL yang lulus. Tiga eksekusi MySQL mencakup 197 kasus unik. AdminCredentialTest muncul pada dua eksekusi MySQL. Tanda pisah menandai suite yang tidak dijalankan lengkap di mesin tersebut.

| Suite terpilih | SQLite (kasus / assertion) | InnoDB (kasus / assertion) |
|---|---|---|
| AdminCredentialTest | 4 / 22 | 4 / 22 |
| AdminTwoFactorTest | 16 / 390 | 16 / 390 |
| ConsolidatedRemediationTest | 50 / 204 | — |
| DualControlTest | 35 / 235 | 35 / 235 |
| EvidenceIntegrityTest | 13 / 216 | 13 / 216 |
| ExcessCostTest | 16 / 177 | 16 / 177 |
| MemberBrowserTest | 9 / 183 | — |
| PasswordResetTest | 5 / 12 | 5 / 12 |
| PasswordUpdateTest | 5 / 28 | 5 / 28 |
| RefundAuthorizationTest | 25 / 144 | 25 / 144 |
| SerialNumberTest | 173 / 474 | — |
| SupplierRaceTest | 91 / 1024 | — |
| TransactionConcurrencyTest | dilewati | 32 / 654 |
| TransactionHardeningTest | 75 / 679 | — |
| TripayRaceTest | dilewati | 2 / 39 |
| TwoFactorAndAccountTest | 6 / 60 | 6 / 60 |
| WalletRaceTest | dilewati | 6 / 197 |
| WebhookEventTest | 15 / 149 | 15 / 149 |
| WebhookRaceTest | 17 / 175 | 17 / 175 |

- M1 mencakup batas inklusif, hold, penolakan self-approval, 2FA, MAC, replay identik dan berbeda, input biaya, kehilangan bukti, anchor dan SKU berubah, transkripsi, harga negatif atau pecahan, buyer, duplikat callback, penolakan, expiry, rollback saat audit gagal, poll SN dan pelepasan terpisah. Uji dua checker dan callback menilai satu grant, satu settlement, satu debit awal, saldo, ledger dan satu webhook. Uji integritas mencakup perlindungan perubahan bukti dan audit.
- L1 dan L2 mencakup admin lama dan promosi saat reservasi, dua reset bersamaan, penonaktifan web, rollback, member tetap berfungsi, dua sesi admin, regenerasi sesi aktif, remember token, TOTP serta token reset publik sesudah promosi.
- L3 dan L4 mencakup semua fixture pada lampiran, email normal/kapital/spasi/invalid, approver tidak ada, non-admin, nonaktif, tanpa 2FA, maker yang sama, persetujuan sah, penolakan sebelum mutasi, OTP salah, token berbeda dan pengirim aktif.
- PHP lint dan Laravel Pint `--test` lulus pada 37 berkas PHP yang berubah di luar Blade. Dua template Blade dicakup lewat pengujian aplikasi. `composer validate --strict`, `npm run build` pada salinan QA dan `git diff --check` lulus. PHP 8.2 serta XAMPP macOS **NOT RUN**. Tidak ada bukti CI remote baru untuk branch ini.

**Validasi per commit — PARTIAL.** Setiap unit diuji secara terarah. Uji WalletRaceTest yang lebih luas kemudian menemukan timeout pada perubahan awal H2H di `53f2826`. Perbaikan `7e10ae0` lulus pengujian ulang, termasuk skenario promosi. Riwayat dipertahankan. Tidak ada klaim bahwa seluruh suite hijau secara terpisah pada setiap commit perantara. Kandidat audit adalah keseluruhan branch setelah perbaikan tersebut.

## Batas bukti, risiko sisa dan rekomendasi audit

| Tahap | Syarat dan risiko |
|---|---|
| Audit independen | Ulangi manipulasi bukti dan grant, callback bersamaan, rollback setelah konsumsi OTP, pemeriksaan akses member dan webhook, serta jalur CLI. Gunakan HEAD akhir termasuk tindak lanjut penguncian H2H. Jangan mengambil commit awal pembatasan H2H secara terpisah. |
| Staging | **NOT RUN**. Ulangi di PHP 8.2 dan Linux POSIX dengan cache bersama, sesi database, worker/queue dan supervisor sebenarnya. Uji kompatibilitas proof saat rollout, penghentian worker lama, login ulang dan rotasi kunci integritas di semua worker. Latih backup/restore dan validasi trigger, hak TRIGGER, binlog, checkpoint bukti eksternal dan kinerja query. PostgreSQL dan MariaDB tidak diuji. |
| Soft launch | **Belum diizinkan**. Perlukan kebijakan tertulis kerugian, dua admin manusia independen, batas nilai dan pemantauan harian saldo, biaya, hold, kesalahan klasifikasi SN dan duplikasi webhook. Verifikasi dukungan penerima untuk ID event dan transisi versi webhook. |
| Produksi | **Belum diizinkan**. Audit independen, pengujian staging, persetujuan pemilik, akses SSH terverifikasi pengelola, pemulihan dan prosedur penghentian harus siap. Tidak ada uji SSH, Digiflazz/TriPay nyata, delivery eksternal atau perubahan server dalam pekerjaan ini. |

- Bukti lama tanpa send_state, buyer yang tidak sama, atau rantai tidak lengkap tetap perlu investigasi. Harga yang tidak terverifikasi pada jalur sukses biasa tetap ditandai untuk review dengan estimasi, tanpa mengakui input tersebut sebagai biaya aktual. Belum ada jalur penagihan selisih.
- MAC memerlukan kunci eksternal yang terlindungi. Trigger dan audit database lokal tidak mengatasi pemulihan seluruh basis data ke snapshot lama oleh administrator berhak penuh. Gunakan checkpoint independen.
- Heuristik SN tidak menjamin semua penulisan kontak terdeteksi. Pantau TLD baru tanpa jalur, penggunaan huruf serupa, nomor dalam kata, serta nama dan format produk baru.
- Identitas proses tidak membuktikan identitas manusia. Ketiadaan kunci cache juga tidak membuktikan proses mati. Verifikasi operator dan sender melalui prosedur supervisor dan catatan akses OS, khususnya saat cache terputus atau lease berakhir. Pengujian effective UID POSIX di Linux **NOT RUN**.

## Riwayat dan berkas

- `ba495d6f714e1b97bf09a8faf39e6f95963e2ad5` feat: add dual-control excess cost reconciliation
- `53f282694e845795afa399cabb0c6d66e0456d06` security: restrict H2H credentials and API reservations to members
- `3316663508ec12468eecfe6f0c442367e018dcb2` security: revoke legacy admin API credentials atomically on 2FA reset
- `f0532f7525dfde20a92e5afe1a4aa2e2948cc3f9` fix: invalidate other admin sessions on password change
- `0caaade096b70eccf61f94d28719e2faf776d966` fix: detect CJK contacts and structural URLs and validate PLN serial context
- `2726d92e9907ea21e7f845c4faff66d136774e85` refactor: remove obsolete supplier evidence baseline reader
- `dde3a07b5ff7c4996a27724816a21cf13df7f71a` security: verify CLI approvers and separate process identity from admin audit
- `7e10ae047e7f6cc91ec78614199549040fbc4cf6` fix: preserve account lock order during H2H authentication
- `2c28408acb2704fc3626b89319333b260b5318a3` security: bind reconciled serials to executed grants on member reads

Hash commit dokumen ini dapat diperiksa dengan `git log -1 --format="%H %s" -- docs/ROUND_3_1_PRODUCTION_HARDENING_REPORT.md`. Hash commit yang memuat dokumen baru terbentuk setelah isinya difinalkan.

### Inventaris perubahan terhadap base

- `app/Actions/MemberPanel.php`
- `app/Console/Commands/CreateAdminCommand.php`
- `app/Console/Commands/RecoverWebhookCommand.php`
- `app/Console/Commands/ResetAdminTwoFactor.php`
- `app/Http/Controllers/Admin/ApprovalController.php`
- `app/Http/Controllers/Auth/NewPasswordController.php`
- `app/Http/Controllers/Auth/PasswordController.php`
- `app/Http/Controllers/TwoFactorController.php`
- `app/Http/Middleware/AuthenticateH2h.php`
- `app/Http/Middleware/RequireAdminTwoFactor.php`
- `app/Http/Requests/Admin/ApprovalDecisionRequest.php`
- `app/Http/Requests/Admin/ApprovalProposalRequest.php`
- `app/Models/Transaction.php`
- `app/Services/AdminAudit.php`
- `app/Services/ApprovalGrant.php`
- `app/Services/ApprovalService.php`
- `app/Services/CredentialService.php`
- `app/Services/Suppliers/SerialNumber.php`
- `app/Services/Suppliers/SupplierEvidence.php`
- `app/Services/TransactionProcessor.php`
- `app/Services/TransactionService.php`
- `app/Services/TwoFactorGate.php`
- `app/Services/WebhookService.php`
- `docs/ROUND_3_1_PRODUCTION_HARDENING_REPORT.md`
- `resources/views/admin/approvals.blade.php`
- `resources/views/admin/transaction.blade.php`
- `routes/console.php`
- `tests/Feature/AdminCredentialTest.php`
- `tests/Feature/AdminTwoFactorTest.php`
- `tests/Feature/Auth/PasswordUpdateTest.php`
- `tests/Feature/ConsolidatedRemediationTest.php`
- `tests/Feature/EvidenceIntegrityTest.php`
- `tests/Feature/ExcessCostTest.php`
- `tests/Feature/SupplierRaceTest.php`
- `tests/Feature/TransactionConcurrencyTest.php`
- `tests/Feature/TransactionHardeningTest.php`
- `tests/Feature/WalletRaceTest.php`
- `tests/Feature/WebhookRaceTest.php`
- `tests/Unit/SerialNumberTest.php`
- `tests/transaction-actor.php`

## SHA-256 dokumen yang dipertahankan

Setiap baris menyajikan hash awal dan akhir yang identik. Delapan dokumen yang dilindungi, tiga laporan historis dan empat PRD dibandingkan byte demi byte melalui SHA-256. Untuk laporan Gemini yang masuk selama pekerjaan, pembanding awal diambil saat berkas tersedia.

| Berkas di docs | SHA-256 awal = akhir |
|---|---|
| `CODEX_REVIEW_REMEDIATION_H1_H4_REPORT.md` | `8FFE8B006B2E322646480056775460C2286F8F46A5E2D34480EF47834AC868DD` |
| `CONSOLIDATED_SECURITY_REMEDIATION_REPORT.md` | `D80608969F2AF626326A006A362E195BB3AC8BD616528EFD4EBC770CEED37917` |
| `FINAL_SECURITY_REMEDIATION_ROUND_2_REPORT.md` | `30DD3114CE27A7833B826B4295801F5CCB7961708B4385ADD23F7E682378B7AA` |
| `GEMINI_NEON_ADVERSARIAL_REVIEW.md` | `AE141BAB02F7772BD990163A7FB270CFCD143A698D19E4FB906A4121AC416F3A` |
| `M1_PRODUCTION_DEPLOYMENT_READINESS.md` | `E3C806D6B7DE5F7791ED51A276F5831C8E00D48737601E5583C2FEE3689B5A37` |
| `M1_PRODUCTION_DEPLOYMENT_RUNBOOK.md` | `7EC30A986FE7DD4AF8084418BFE4364C8D145FEF875964B2C6C8E653E5F42236` |
| `M2_1_IMPLEMENTATION_READINESS.md` | `BE484E3D45DD6052BE7F75F788B5BF3F8B7611E803F1C7140C5321881F94A5E3` |
| `PHASE_1_2_CI_TRANSACTION_HARDENING_REPORT.md` | `054EF337B2EB9F60699767AEA3CA8D45B775F3401EAB101761C7AB2E2083BECC` |
| `PRD-v2.md` | `FB9B6061B22309602917930FB6A059F03D6150A0923180F9530B7018DB02505D` |
| `PRD-v3-flow.md` | `12BAFEB6C596DE54BA322FED1BE3D2759C1478B96C07240310740B0551F0FA61` |
| `PRD-v4-lanjutan.md` | `C96B7252AE379638E1562997A9F3BA21400C3B367E2F65F8BCF1B0ED5410CEC9` |
| `PRD.md` | `904A74D9062856F4F8E36DE4002C3378B8FB18EAFB2AB02289605B04060FD6A5` |
| `PRODUCTION_LAUNCH_READINESS_AUDIT.md` | `DECACDBB74DB48CAFA143D3E94774498F4C33AAABB7CAF080F3EB6D5A3894363` |
| `ROUND_3_SECURITY_REMEDIATION_REPORT.md` | `B7CB6D6ED2E22981422ACE409F5AE09349308A1B756B0ED5CED33D8CBF177383` |
| `SAKUSTOK_FULL_PRODUCTION_READINESS_AUDIT.md` | `7C36B699989E141C8C1F54A8A9B011D0D351F1F128EEC6DDD13B9B056EDA109E` |
| `Markdown yang ditempel (1)(20261225-110802).md` | `FCA7AECD648F67586FA213B245EAA0FB8716AB8626AFF4F7DECAA788787E4890` |

## Lampiran — Seluruh fixture SerialNumberTest

Input sintetis sesuai data provider. Karakter kontrol dan pengarah teks ditampilkan sebagai escape, byte UTF-8 rusak dalam hex. Setiap baris mewakili satu input dan hasil yang diharapkan.

### Diterima persis

```text
valid  "Token: 1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh"
valid  "1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh"
valid  "1234 5678 9012 3456 7890/SITI AMINAH/R1M/900VA/14.2"
valid  "1234-5678/S.T.MEGASARI/R1/900VA"
valid  "1234-5678/A.WA.MELATI/R1/900VA"
valid  "REF:ABC123/ADMIN:2500/TAGIHAN:150000"
valid  "R231224.1530.200123"
valid  "0041002318762419283"
valid  "1234567890123456"
valid  "0812345678901234"
valid  "08123456789012345678"
valid  "628123456789012345"
valid  "ABCD-EFGH-1234-5678"
valid  "Kode: X7KQ-PL29-ZT4M PIN: 4821"
valid  "TRX 7712345 / ID 123456789(2001) / 86 Diamonds"
valid  "DANA 2412241530123456 a.n. BUDI"
valid  "SN:R1224153012/10GB/30 hari"
valid  "0812"
valid  "081234567"
valid  "Kode Ünïcødé José 123"
valid  "Kode José 123"
valid  "José 123"
valid  "Ref#A1 (voucher) +bonus & 10%"
valid  " 12345 "
valid  "A"
valid  "999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999"
valid  "AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12AB12XYZ"
valid  "ééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééé"
valid  "=SUM(1;2)"
valid  "ADMIN:2500 / REF 8123456789"
valid  "BESTSELLER-2026-ABCD"
valid  "รหัส 12345"
valid  "ꦱꦏꦸ 12345"
valid  "兑换码 ABCD-1234"
valid  "ADMIN: Rp 2.500; TAGIHAN 150000"
valid  "1234-0812-3456-7890-1111/SITI WA/R1/900VA"
valid  "08:12:34, 5000/10"
valid  "100+20 Diamonds"
```

### Ditahan beserta alasan

```text
missing  ""
invalid  "   "
invalid  "---"
invalid  "9999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999999"
invalid  "éééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééééé"
invalid  "1234\n5678"
invalid  "1234\r5678"
invalid  "1234\t5678"
invalid  "1234\u00005678"
invalid  "\u001b[31m1234"
invalid  "1234\u200b5678"
invalid  "12\u200b34"
invalid  "1234\u202e5678"
invalid  "\u202e123"
invalid  "1234\u20285678"
invalid  "1234\u00a05678"
invalid  "1234\u30005678"
invalid  "bytes(hex) 31323334ff"
invalid  "<b>1234</b>"
invalid  "`1234`"
invalid  "{{ 1234 }}"
invalid  "12\\34"
invalid  "@tokoku 12345"
contact  "Seller Budi 12345"
contact  "https://wa.me/62812"
contact  "Promo http://diskon.example"
contact  "www.toko.id 1234"
contact  "digiflazz 12345"
contact  "Order via WhatsApp 12345"
contact  "Seĺler 12345"
contact  "https://example.com"
contact  "www.example.com"
contact  "wa.me/6281234567890"
contact  "t.me/tokoku"
contact  "klaim di bit.ly/cs-toko"
contact  "info s.id/tokoku"
contact  "linktr.ee/toko"
contact  "tinyurl.com/abc"
contact  "Hubungi +6281234567890"
contact  "+62 812-3456-7890"
contact  "+62 (812) 3456-7890"
contact  "+62  812-3456-7890"
contact  "WA 081234567890"
contact  "CS 0812-3456-7890"
contact  "WA 62812-3456-7890"
contact  "CS 0812-34567890"
contact  "WA: (0812) 3456-7890"
contact  "CS 0812/3456/7890"
contact  "CS WA: 812-3456-7890"
contact  "CS ０８１２３４５６７８９０"
contact  "Hubungi ѕеllеr 123"
contact  "CS 1234-0812-3456-7890"
contact  "WA 2026 0812 3456 7890"
contact  "WA 0812_3456_7890"
contact  "CS 0812,3456,7890"
contact  "WA +62_812_3456_7890"
contact  "CS 006281234567890"
contact  "WA +65 8123 4567"
contact  "CS +1-555-123-4567"
contact  "CS 021-5551234"
contact  "1234/wa.me/62812"
contact  "1234/t.me/toko"
contact  "1234/bit.ly/cs"
contact  "//wa.me/62812"
contact  "tokosaya.com/cs"
contact  "sëller 123"
contact  "whàtsapp 123"
contact  "tèlegram 123"
contact  "dİgiflazz 123"
contact  "wà.me/123"
phone_like  "0812*3456*7890"
contact  "ADMIN:0812-3456-7890"
contact  "ADMIN:812-3456-7890"
contact  "ADMIN:2500 / 0812 3456 7890"
contact  "x.wa.me/62812"
contact  "1234/tokosaya.co.id"
contact  "TELE-GRAM 123"
contact  "wh4tsapp 123"
contact  "RESELLER 2026"
contact  "1234-0812-3456-7890 CS"
contact  "1234 / +65 8123 4567"
phone_like  "0812_3456_7890"
phone_like  "006281234567890"
phone_like  "081234567890"
phone_like  "81234567890"
phone_like  "6281234567890"
phone_like  "0812 3456 789"
phone_like  "0812 3456 7890"
phone_like  "1234 0812-3456-7890"
phone_like  "０８１２３４５６７８９０"
unicode  "wรhatsap 12345"
unicode  "รัััั 12345"
unicode  "ТОКЕN 1234"
unicode  "ΑΒC 123"
unicode  "Á́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́́123"
unicode  "É́ 123"
unicode  "1234-אב-5678"
unicode  "1234 ال 5678"
unicode  "ＡＢＣ 123"
unicode  "١٢٣"
unicode  "2×3"
unicode  "12345 🎁"
```

### Kontak Ronde 3.1 pada game, voucher, pulsa, data dan PPOB

```text
contact  "客服 12345"
contact  "微信 12345678"
contact  "联系 12345"
contact  "联系客服"
contact  "联系客服 12345"
contact  "请联系客服：１２３４５"
contact  "微信:abc789"
contact  "toko.top/cs"
contact  "promo.cfd/klaim"
contact  "claim.icu/bonus"
contact  "store.live/contact"
contact  "game.fun/cs"
contact  "toko.top"
contact  "promo.cfd"
contact  "claim.icu"
contact  "store.live"
contact  "game.fun"
contact  "sub.promo.example/klaim"
contact  "bonus.example?ref=1"
contact  "https://x.example/a"
contact  "x.example:443/a"
contact  "xn--fsq.xn--fiqs8s/cs"
contact  "商店。中国/客服"
contact  "例子.测试/兑换"
contact  "ｔｏｋｏ．ｔｏｐ／ｃｓ"
contact  "1234-0812-3456-7890-1111/CS/R1"
contact  "1234-0812-3456-7890-1111/WA/R1/900VA"
contact  "1234-0812-3456-7890-1111/CS/R1/1300VA/25,5 kWh"
contact  "1234-0812-3456-7890-1111/BUDI/CS/R1"
```

### Kasus tambahan di luar data provider

```text
unicode (pulsa, data, ppob), valid (game, voucher, streaming, tanpa kategori)  "รหัส 12345"
valid (pulsa, data, ppob)  "Kode José 123"
contact (game)  "รหัส wa.me/62812"
ditahan (game)  "1234-0812-3456-7890"
ditahan (game)  "0812-3456-7890-1234"
ditahan (game)  "1234-0812-3456-7890-1111 CS"
ditahan (game)  "s-e-l-l-e-r 123"
ditahan (game)  "s3ll3r 123"
ditahan (game)  "k-o-n-t-a-k 123"
ditahan (game)  "k0nt4k 123"
ditahan (game)  "SN123 +65 8123 4567"
ditahan (game)  "REF1 +1-555-123-4567"
ditahan (game)  "toko.dev/cs"
ditahan (game)  "promo.vip/klaim"
ditahan (game)  "wa.toko.pro"
ditahan (game)  "klaim.click/bonus"
ditahan (game)  "claim.ai?ref=123"
ditahan (game)  "021-555-1234"
ditahan (game)  "联系客服 12345"
valid (voucher)  "ADMIN-00012345"
valid (voucher)  "REF-12345678"
valid (voucher)  "REF 9876543210"
valid (voucher)  "BESTSELLER-20261225"
valid (voucher)  "1234-5678-9012-3456"
valid (voucher)  "1234-5678-9012-3456-7890/BUDI/R1/1300VA/25,5 kWh"
valid (voucher)  "1234-5678-9012-3456-7890/ADMIN:2500/R1"
ditahan (pulsa)  "ADMIN-00012345"
valid (game)  "兑换码 12345"
valid (voucher)  "星际联系站 5678"
valid (game)  "  A3-B9_X7/42  "
valid (voucher)  "AB12.CD34-EF56"
valid (pulsa)  "R231224.1530.200123"
valid (data)  "SN:R123/10GB"
valid (ppob)  "1234-5678-9012-3456-7890/BUDI/R1/1300VA/25,5 kWh"
valid (ppob)  "1234-0812-3456-7890-1111/SITI WA/R1/900VA"
valid (ppob)  "1234-0812-3456-7890-1111/S.T.MEGASARI/R1/900VA"
missing  null
missing  12345
missing  1.5
missing  true
missing  ["12345"]
```
