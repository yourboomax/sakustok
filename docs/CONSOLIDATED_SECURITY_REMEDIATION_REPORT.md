# Laporan Remediasi Keamanan Gabungan: Codex + Gemini Neon

Status: **siap diaudit ulang, belum siap soft launch.** Semua perubahan masih lokal: belum ada commit, push, PR, merge atau deploy, dan staging kosong.

Istilah hasil: PASS, FAIL, PARTIAL, NOT RUN.

---

## 1. Baseline

| Item | Nilai |
|---|---|
| Branch | `feat/ariq/ci-transaction-hardening` |
| HEAD (tidak berubah) | `c00dfd74493ccb3c37329b2e080adeca9a501189` |
| Remote | `omnisaku/sakustok` (tidak diubah) |
| Staging | kosong (0 berkas) sebelum dan sesudah |
| Laporan auditor | `docs/GEMINI_NEON_ADVERSARIAL_REVIEW.md` dan temuan Codex. Keduanya tidak diubah. |
| Dokumen terlindungi | Hash SHA-256 dicatat sebelum kerja dan dicocokkan lagi sesudahnya (bagian 15) |
| Runtime lokal | PHP 8.4.12 (Windows, tanpa memakai ekstensi intl), MySQL 8.4.3 lokal di port 3317 (data di folder scratch, bukan produksi), SQLite `:memory:` |
| Akses produksi | Tidak ada. Tidak ada transaksi Digiflazz nyata, tidak ada TriPay produksi, `.env` tidak diubah. |

Perubahan worktree sebelum sesi ini adalah perubahan remediasi H1–H4 yang belum dikomit, ditambah dokumen Gemini yang baru. Keduanya sudah dijelaskan; tidak ada perubahan lain yang tidak terjelaskan.

## 2. Matriks temuan

Status temuan: **DITUTUP** berarti kode dan test regresi ada dan PASS secara lokal. **PARSIAL** berarti masih ada sisa yang dicatat di bagian 15.

| ID | Sumber | Ringkasan | Status | Bukti test utama |
|---|---|---|---|---|
| F-01 | Gemini | `reserved` terjebak di batas 15 menit | DITUTUP | `test_window_closing_while_waiting_for_the_send_lock_refunds_once_without_io`, `test_session_lock_failure_before_io_leaves_a_reserved_attempt_that_the_poller_recovers`, `test_sender_that_already_claimed_is_never_refunded_at_the_boundary`; MySQL multi-proses `TransactionConcurrencyTest::test_send_lock_contention_across_the_fifteen_minute_boundary_refunds_once_without_io` |
| F-02 | Gemini | Tidak ada dual control | PARSIAL (2FA opsional, lihat blocker B-1) | `test_balance_adjustment_changes_money_only_after_a_different_admin_approves`, `test_database_rejects_an_approver_equal_to_the_maker`, `test_approval_rechecks_both_admins_inside_the_transaction`, `test_expired_request_cannot_be_approved`, `test_alternative_evidence_settles_an_ambiguous_order_after_two_admins`, `test_phone_like_serial_is_hidden_until_two_admins_release_the_provider_value`, MySQL `test_two_checkers_approving_the_same_refund_move_money_once` |
| F-03 | Gemini | `TrimStrings`/`ConvertEmptyStringsToNull` memutasi callback | DITUTUP | `test_signed_callback_is_processed_from_the_exact_signed_bytes`, `test_empty_signed_serial_is_kept_as_empty_string_not_null`, `test_invalid_callback_never_changes_the_order` |
| F-04 | Gemini | Bypass `SerialNumber` dan false positive PLN | DITUTUP, ada risiko sisa R-3 | `tests/Unit/SerialNumberTest.php` (100 test) |
| F-05 | Gemini | `initialRejection` bergantung `wasRecentlyCreated` | DITUTUP | `test_retry_that_wins_the_first_send_claim_keeps_initial_rejection` (rc 43/62/66/68/69) |
| F-06 | Gemini | Callback: mode, `sameBuyer`, umur, raw_response ditimpa | DITUTUP | `test_callback_in_a_different_trading_mode_is_not_acknowledged`, `test_callback_from_another_supplier_account_is_held_for_review`, `test_conflicting_late_callback_is_stored_separately_without_moving_money`, `SupplierRaceTest` (89 hari → `callback_held`) |
| F-07 | Gemini | TransactionConcurrencyTest tidak ada di CI | PARSIAL (workflow ditulis, GitHub Actions NOT RUN) | `.github/workflows/wallet.yml` |
| F-08 | Gemini | Job cek hilang dan dispatch ekstra | DITUTUP | `test_check_job_that_cannot_get_the_order_lock_is_released_not_dropped`, `test_losing_the_lock_in_a_later_round_does_not_dispatch_an_extra_job`, MySQL `test_two_queue_workers_sharing_the_database_job_lock_send_once` |
| F-09 | Gemini | Otorisasi, idempotensi dan penutupan tinjauan admin | DITUTUP, kecuali 2FA (B-1) | `test_admin_action_is_idempotent_by_request_id`, `test_resolve_without_complete_evidence_needs_two_admins`, `test_financial_alert_close_needs_two_admins_and_fraud_review_locks_the_actor`, `test_single_admin_cannot_refund_or_adjust_directly` |
| F-10 | Gemini | Re-entry stale memicu konflik palsu rc 43 | DITUTUP | `test_stale_recheck_rejection_after_operator_settlement_is_not_a_conflict` |
| F-11 | Gemini | `h2h:settle-stopped` tanpa operator; sandbox/poller | DITUTUP | `SupplierRaceTest` (settle-stopped dengan `--actor`/`--reason` dan kasus negatif), `H2hTest::test_sandbox_never_debits_and_poller_leaves_sandbox_orders_alone` |
| Codex F-01 / High 1 | Codex | Refund tanpa memeriksa semua upaya | DITUTUP | `test_refund_is_refused_when_any_attempt_is_not_proven_terminal` (4 kasus), `test_refund_with_all_attempts_failed_needs_a_second_admin_and_runs_once`, MySQL `test_refund_proposal_is_refused_for_an_ambiguous_started_request_across_processes` |
| Codex High 2 | Codex | Re-POST permintaan ambigu yang sudah dimulai | DITUTUP | `test_started_request_with_ambiguous_result_is_never_posted_again` (4 kasus), `test_acknowledged_reference_is_rechecked_with_the_same_reference_only`, `SupplierRaceTest::test_job_releases_the_lock_on_error_and_never_resends_a_started_request`, hitungan POST lintas proses |
| M1 | Codex | Respons berlawanan disimpan terpisah | DITUTUP | `test_conflicting_late_callback_is_stored_separately_without_moving_money` (termasuk deteksi tamper hash chain) |
| M2 | Codex | Raw callback | DITUTUP | Lihat F-03; body mentah disimpan sebagai bukti |
| M3 | Codex | Reserved yatim | DITUTUP | Lihat F-01; poller memulihkan `reserved` → `unsent` |
| M4 | Codex | SN historis bocor | DITUTUP, ada catatan R-2 | `test_historical_phone_like_serial_is_hidden_on_every_public_path` (halaman, JSON API, CSV, webhook) |
| L (audit) | Brief A–Q | Audit gagal harus membatalkan mutasi | DITUTUP | `test_failed_success_review_audit_rolls_back_status_and_webhook`, `test_failed_unsent_recovery_audit_rolls_back_send_state_and_refund`, `test_failed_operator_audit_rolls_back_settlement`, `test_failed_admin_action_audit_rolls_back_the_action`, `test_failed_adjustment_or_approval_audit_rolls_back_money_and_approval`, `test_announcement_save_is_audited_and_rolled_back_with_its_audit` |
| Admin lain | Brief H | Mutasi admin lain tanpa cek ulang | DITUTUP | `test_announcement_save_is_audited_...`, `test_demoted_admin_with_a_stale_session_cannot_scan`, `CatalogSyncTest::test_demoted_admin_with_a_stale_session_cannot_sync_or_import` |

## 3. Akar masalah

1. **Status kirim tidak eksplisit.** `send_token` dipakai sekaligus sebagai izin kirim dan sebagai bukti "belum terkirim". Begitu token dihapus, sistem tidak bisa lagi membedakan upaya yang belum dikirim dari yang mungkin sudah dikirim (F-01, M3, Codex High 2).
2. **Keputusan diambil dari snapshot.** Batas waktu dievaluasi sebelum kunci sesi diperoleh, dan `initialRejection` dihitung dari `wasRecentlyCreated`, bukan dari hasil klaim yang benar-benar terjadi (F-01, F-05, F-10).
3. **Input bertanda tangan dibaca lewat jalur yang dimutasi middleware.** Callback dibaca dari `$request->input()` yang sudah melewati `TrimStrings` dan `ConvertEmptyStringsToNull` (F-03, M2).
4. **Bukti pemasok ditimpa.** Hanya ada satu `raw_response` per upaya, sehingga respons berlawanan menghapus bukti sebelumnya (F-06, M1).
5. **Kewenangan satu orang untuk aksi finansial.** Satu admin bisa refund, koreksi saldo dan menutup tinjauan tanpa pemeriksa kedua. Kewenangan juga tidak selalu dibaca ulang di dalam transaksi (F-02, F-09, Codex High 1).
6. **Detektor SN berbasis ASCII mentah**, tanpa normalisasi untuk deteksi (F-04).
7. **Cakupan CI tidak mencakup test multi-proses** (F-07).

## 4. Berkas yang berubah

Daftar sesi ini, di atas perubahan H1–H4 yang belum dikomit. Semua belum dikomit.

**Kode aplikasi (diubah):**
- `app/Services/TransactionProcessor.php`
- `app/Jobs/ProcessTransaction.php`
- `app/Services/Suppliers/DigiflazzDriver.php`
- `app/Services/Suppliers/DigiflazzSendLock.php`
- `app/Http/Requests/DigiflazzCallbackRequest.php`
- `routes/api.php`
- `routes/console.php`
- `app/Models/Transaction.php`
- `app/Actions/MemberPanel.php`
- `app/Http/Controllers/MemberController.php`
- `resources/views/member/history.blade.php`
- `resources/views/member/order.blade.php`
- `app/Services/WebhookService.php`
- `app/Services/WalletService.php`
- `app/Services/FraudMonitor.php`
- `app/Services/AdminTransactionService.php`
- `app/Services/AdminAudit.php`
- `app/Services/AdminOperations.php`
- `app/Services/ImportAllCatalogOffers.php`
- `app/Services/CatalogSyncService.php`
- `app/Http/Controllers/AdminController.php`
- `app/Http/Controllers/MonitoringController.php`
- `app/Http/Requests/Admin/ReviewRequest.php`
- `app/Http/Requests/Admin/MemberActionRequest.php`
- `app/Http/Requests/Admin/FraudReviewRequest.php`
- `routes/admin.php`
- `resources/views/admin/transaction.blade.php`
- `resources/views/admin/member.blade.php`
- `resources/views/admin/alerts.blade.php`
- `resources/views/components/admin/layout.blade.php`

**Kode aplikasi (baru):**
- `app/Services/ApprovalService.php`
- `app/Services/Suppliers/SupplierEvidence.php`
- `app/Services/Suppliers/SerialNumber.php` (ditulis ulang)
- `app/Http/Controllers/Admin/ApprovalController.php`
- `app/Http/Requests/Admin/ApprovalProposalRequest.php`
- `app/Http/Requests/Admin/ApprovalDecisionRequest.php`
- `resources/views/admin/approvals.blade.php`

**Migrasi (baru):** `database/migrations/2026_12_25_000001_create_supplier_evidence_and_approvals.php`, yang berisi:
- tabel `supplier_evidence`
- tabel `approval_requests`, dengan CHECK `approver_id <> maker_id` (trigger di SQLite)
- unique `webhook_deliveries(transaction_id, event_id, attempt)` menggantikan `(transaction_id, attempt)`
- kolom `transactions.sn_release_hash`

`2026_12_24_000001_track_supplier_send_state.php` berasal dari putaran sebelumnya.

**CI:** `.github/workflows/wallet.yml` dipecah menjadi 4 job. `tests.yml` tidak diubah: matriks PHP 8.2/8.4, `composer audit --locked` dan `deploy/test-release.sh` tetap ada.

**Test:**
- Baru: `tests/Feature/ConsolidatedRemediationTest.php`, `tests/Unit/SerialNumberTest.php` (ditulis ulang)
- Diperbarui: `TransactionConcurrencyTest`, `tests/transaction-actor.php`, `tests/wallet-process.php`, `WalletRaceTest`, `SupplierRaceTest`, `TransactionHardeningTest`, `H2hTest`, `AdminPanelTest`, `MonitoringTest`, `AdminMemberProfileTest`, `LedgerInspectionTest`, `WalletDriverLimiterHygieneTest`, `CatalogSyncTest`, `tests/TestCase.php`

## 5. State machine transaksi

Dimensi: `transactions.status` (pending/success/failed), `transactions.send_token`, `transactions.needs_review`, `transaction_attempts.result` (pending/success/failed/unsent), dan `transaction_attempts.send_state` (`reserved`/`started`/`unsent`, atau null untuk data lama).

| Dari | Ke | Pelaku | Syarat (di bawah kunci baris pesanan) |
|---|---|---|---|
| (tidak ada upaya) | upaya `reserved`, token baru | worker `process()` | pesanan pending, debit cocok, dalam jendela 15 menit |
| `reserved` | `started` | worker, CAS `UPDATE ... WHERE send_state='reserved'` | di bawah GET_LOCK sesi; `canSend` mengevaluasi ulang jendela dan token **sesudah** kunci diperoleh |
| `reserved` | `unsent` + refund + failed | worker (`canSend` gagal), poller atau admin `check` | CAS `WHERE result='pending' AND send_state='reserved'`, raw null, lewat 15 menit |
| `started` / null lama | final (success/failed) | respons sinkron, callback atau cek rc 03 | `matches()`, `sameBuyer`, debit cocok, tanpa konflik |
| `started` / null lama tanpa bukti | `needs_review` (tetap pending) | poller | **tidak pernah** refund otomatis, **tidak pernah** dikirim ulang |
| pending ambigu | final | dua admin (bukti alternatif) atau `h2h:settle-stopped` (operator, alasan, token) | lihat bagian 11 |
| failed | refund manual | dua admin | `refundable()`: setiap upaya terbukti unsent atau gagal tersimpan |

## 6. Protokol `send_state`

1. `selectLocked` membuat upaya `reserved` dengan `send_token`, lalu commit. Upaya pending hanya dipakai ulang jika `reserved` dan raw null, atau (bukan UNSENT dan sudah ada ack). Selain itu pesanan diberi `needs_review`, dan tidak ada pengiriman.
2. Driver mengambil GET_LOCK sesi dengan nama `sakustok.<hash(env|db)>.dgf.<id>`. Kegagalan kunci (503) terjadi **sebelum I/O**, sehingga upaya tetap `reserved` dan bisa dipulihkan.
3. Di dalam kunci, `canSend` membaca ulang pesanan dan mengevaluasi ulang jendela (15 menit untuk kirim baru, 89 hari untuk cek rc 03). `claimSend` lalu menjalankan CAS `reserved → started`. Hasilnya `'first'` jika klaim menang, `'check'` jika upaya sudah `started`/lama dengan ack rc 03, atau `null` (tidak ada I/O).
4. Hanya `'first'` boleh POST permintaan baru. Hanya `'check'` boleh POST ulang, dengan `ref_id` yang sama, untuk cek status rc 03.
5. `send_token = null` **tidak pernah** dianggap bukti belum terkirim. Bukti belum terkirim hanya `send_state='reserved'` yang dimenangkan lewat CAS ke `unsent`.

## 7. Kebijakan retry dan refund

- **Retry otomatis** hanya untuk upaya yang terbukti gagal (`failed` tersimpan) atau `unsent`, dan menuju seller berikutnya.
- **Penolakan awal** (rc 43/62/66/68/69) hanya berlaku bila `$send === 'first'`. Penolakan saat cek (`'check'`) tidak memicu failover dan tidak dianggap konflik (F-10).
- **Refund otomatis** hanya terjadi bila semua upaya gagal atau `unsent`.
- **Refund manual** hanya lewat maker-checker, dan `refundable()` memeriksa semua upaya. Refund ditolak bila ada upaya `started` atau lama tanpa bukti gagal, bila token masih ada, ada konflik, atau debit tidak cocok.
- **Permintaan ambigu** (started tanpa respons, atau timeout) tidak pernah dikirim ulang dan tidak pernah direfund otomatis. Penyelesaiannya hanya lewat callback, cek rc 03 dengan ref sama, bukti alternatif dua admin, atau `h2h:settle-stopped`.
- **Job cek** yang tidak mendapat kunci dirilis ulang setelah 5 detik, dibatasi `$tries`, lalu gagal dan terlihat di `failed_jobs`.

## 8. Raw callback

- `DigiflazzCallbackRequest::validationData()` men-decode `getContent()` (depth 64). `rawData()` mengembalikan `data` dari body mentah tersebut.
- Nilai seperti `" 12345 "` dan `" 18800 "` tetap persis. String kosong tetap string kosong.
- Tanda tangan HMAC diverifikasi atas body mentah yang sama.
- Body mentah disimpan apa adanya ke `supplier_evidence.payload` dengan `signature = 'hmac-sha1:verified'`.
- Mode callback yang berbeda dari `TradingMode::guard()` menghasilkan **503**, bukan 200 diam-diam. Digiflazz akan mengirim ulang.
- `sameBuyer` diperiksa. Callback untuk pesanan berumur 89 hari atau lebih disimpan sebagai bukti, lalu pesanan ditahan untuk tinjauan (`transaction.callback_held`), bukan difinalkan.

## 9. Bukti append-only

- Tabel `supplier_evidence` berisi: sumber, provider_ref, payload mentah, payload_hash, signature, klasifikasi, actor_id, `previous_hash` dan `chain_hash` per transaksi.
- Semua respons dicatat, termasuk yang berlawanan dan rc 03. `raw_response` lama pada upaya tidak lagi menjadi satu-satunya bukti.
- `SupplierEvidence::intact()` mendeteksi perubahan baris karena rantai hash putus. Hal ini sudah dibuktikan lewat test tamper.
- **Batasan:** append-only ditegakkan di aplikasi dan lewat hash chain, **bukan** lewat trigger atau hak akses basis data. Pengguna DB dengan hak UPDATE tetap bisa mengubah data. Perubahan itu terdeteksi tetapi tidak tercegah (R-4). Payload juga tidak dienkripsi (R-5).

## 10. Kebijakan SN

- Ada dua representasi: SN asli dari pemasok, yang tersimpan sebagai bukti dan tidak pernah diubah, dan salinan ternormalisasi yang **hanya** dipakai untuk deteksi. Normalisasinya: fullwidth dilipat ke ASCII dan tanda kombinasi dibuang.
- Urutan klasifikasi: missing → invalid → contact → phone_like → unicode. Yang tercakup:
  - nomor HP berpemisah, 62/+62, dan tanda kurung
  - shortener (wa.me, t.me, bit.ly, s.id, dan lain-lain) dengan batas token
  - kata kunci kontak yang dikombinasikan dengan nomor
  - angka fullwidth, Cyrillic dan Greek, Zalgo (lebih dari satu tanda kombinasi), serta RTL dan karakter kontrol
- Nama pelanggan PLN `S.T.MEGASARI` dan `A.WA.MELATI` lolos.
- Member hanya melihat `Transaction::memberSn()`: SN asli bila sudah dilepas dua admin (`sn_release_hash` cocok), selain itu `SerialNumber::safe()`. Ini berlaku di halaman, JSON API, CSV dan webhook.
- **Admin tidak bisa mengganti SN dengan teks bebas.** Pelepasan hanya untuk SN asli pemasok yang ditahan sebagai `phone_like`, lewat maker-checker.

## 11. Maker-checker

- Tabel `approval_requests` berisi:
  - `request_id` uuid unik, `action_type`, target, `payload` dan `payload_hash`, `evidence_hash`, alasan
  - `status` (pending/approved/rejected/expired), `maker_id`, `approver_id`
  - `decision_request_id` unik, `expires_at` (24 jam)
- `approver_id <> maker_id` ditegakkan di basis data (CHECK di MySQL/PostgreSQL, trigger di SQLite) dan di aplikasi.
- Jenis yang memakai alur ini:
  - `transaction.evidence`: bukti alternatif dari sumber `digiflazz_dashboard` atau `digiflazz_support`. Hasil hanya success atau failed.
  - `transaction.release_sn`
  - `transaction.refund`
  - `transaction.resolve`
  - `balance.adjust`: `WalletService::adjust` menolak tanpa persetujuan yang valid, dan setiap persetujuan hanya bisa dieksekusi sekali.
  - `fraud.close`: menutup alert finansial (deposit, conflict, wallet, refund).
- Saat keputusan diambil, urutan kuncinya: pemeriksa (S) → baris persetujuan (X) → pengaju (S) → target → saldo.
- Pemeriksaan saat keputusan:
  - status masih pending dan belum kedaluwarsa
  - hash payload cocok
  - target masih memenuhi syarat
  - pengaju dan pemeriksa masih admin aktif
- Eksekusi dan audit `approval.approved` terjadi dalam satu transaksi. Kegagalan audit membatalkan semuanya.
- Pengajuan idempoten untuk `request_id` dan payload yang sama. Hanya boleh ada satu pengajuan pending per target.

## 12. Autentikasi admin

- Setiap mutasi admin membaca ulang akun pelaksana di dalam transaksi DB (`ActiveAccount::lock`) dan memeriksa peran saat ini. `AdminAudit::record` juga memeriksanya lagi, sehingga admin yang dibekukan atau diturunkan dengan sesi lama tetap ditolak.
- Celah tambahan yang ditutup sesi ini:
  - impor semua katalog: cek ulang per batch sebelum produk dibuat
  - sinkronisasi katalog: cek ulang sebelum baris `catalog_syncs`
  - pemindaian fraud: cek ulang sebelum sinyal ditulis
  - simpan pengumuman: sekarang dalam transaksi dan diaudit (`announcement.saved`)
- Kata sandi wajib untuk `resolve`, pengajuan, keputusan dan penutupan alert finansial. `request_id` wajib untuk `handle()`, dan pengiriman ulang menghasilkan `24`.
- `FraudMonitor::review` memakai `ActiveAccount::lock`.
- `h2h:settle-stopped` mewajibkan `--actor` (admin aktif, dikunci di dalam GET_LOCK) dan `--reason` (5–200 karakter). Audit mencatat actor_id, alasan dan user OS.
- **Blocker B-1:** 2FA admin **belum wajib**. Bila admin sudah mengaktifkan 2FA, kode TOTP diwajibkan untuk pengajuan dan keputusan. Admin tanpa 2FA tetap bisa bertindak dengan kata sandi saja. Ini tidak diklaim sebagai 2FA wajib.

## 13. CI

**`wallet.yml`** sekarang berupa matriks 4 job terpisah, masing-masing dengan kontainer MySQL 8.4 sendiri dan `fail-fast: false`:

| Job | Isi | Timeout |
|---|---|---|
| 1 | WalletRaceTest, TripayRaceTest, WebhookRaceTest | 15 menit |
| 2 | SupplierRaceTest | 20 menit |
| 3 | TransactionConcurrencyTest (proses OS terpisah, termasuk `ProcessTransaction::handle()` dengan kunci job di `cache_locks` basis data) | 20 menit |
| 4 | TransactionHardeningTest, QueueEvidenceTest, ConsolidatedRemediationTest | 20 menit |

Setiap job:
- memeriksa versi 8.4, engine InnoDB dan isolation level global `REPEATABLE-READ`, lalu mencatatnya ke log
- memverifikasi semua tabel hasil migrasi memakai InnoDB
- menjalankan `--fail-on-skipped --fail-on-incomplete --fail-on-warning`
- menulis JUnit dan mengunggahnya sebagai artefak (`if: always()`)
- mencatat durasi suite

**`tests.yml`** tidak diubah: matriks PHP 8.2 dan 8.4, `composer audit --locked` dan `deploy/test-release.sh` tetap ada.

**Status GitHub Actions: NOT RUN.** Belum ada push, jadi workflow ini belum pernah berjalan di GitHub. Sintaks YAML sudah diverifikasi lokal. Timeout 20 menit adalah perkiraan dari durasi lokal (bagian 14) dan belum terbukti di runner GitHub.

## 14. Test

Setiap run dicatat terpisah di folder scratch `p13/` (tidak di repo). Setiap catatan berisi HEAD, branch, jumlah staged, versi PHP, versi MySQL, isolation level, engine, perintah, waktu mulai dan selesai, exit code, durasi, JUnit, log, dan SHA-256 berkas terkait. Snapshot tidak digabung.

### SQLite (`:memory:`), PHP 8.4.12

| Run | Hasil |
|---|---|
| Suite penuh (`full-3`), run antara | PASS: 954 test, 9714 assertion, 32 skipped, exit 0, 204 detik |
| Suite penuh akhir | lihat bagian 14a |

### MySQL 8.4.3 InnoDB, REPEATABLE-READ, `--fail-on-skipped`, PHP 8.4.12

Hasil ditulis per run di bagian 14a.

### Skenario multi-proses OS (MySQL)

| Skenario | Test |
|---|---|
| Dua worker DB dengan kunci cache bersama (`cache_locks`) | `test_two_queue_workers_sharing_the_database_job_lock_send_once`: satu POST, worker kedua selesai tanpa I/O, job cek dirilis ulang |
| Dua worker `process()` | `test_two_worker_processes_send_the_order_once` |
| Dua admin | `test_two_admins_acting_at_the_same_time_move_money_at_most_once`, `test_two_checkers_approving_the_same_refund_move_money_once` |
| Callback + settle | `test_stopped_sender_recovery_waiting_for_the_session_lock_settles_from_the_latest_evidence` |
| Crash sebelum I/O | `test_worker_stopped_before_io_is_recovered_as_unsent_exactly_once` |
| Crash sesudah I/O / respons hilang | `test_worker_stopped_after_provider_received_stays_in_review_until_provider_evidence`, `test_refund_proposal_is_refused_for_an_ambiguous_started_request_across_processes` |
| Refund + callback terlambat | `test_callbacks_after_refund_from_another_process_never_move_money` |
| Kontensi kunci di batas 15 menit | `test_send_lock_contention_across_the_fifteen_minute_boundary_refunds_once_without_io`: GET_LOCK dipegang proses lain, jam bergeser ke 15:01 sesudah kunci diperoleh, tidak ada POST, satu refund |
| Admin dibekukan saat menunggu | `test_checker_frozen_while_refund_approval_waits_is_rejected_after_commit` (komit dan rollback) |
| Dispatch gagal | `TransactionHardeningTest::test_lost_failover_dispatch_is_rediscovered_by_the_poller_from_stored_state` (dijalankan juga di MySQL, job 4) |
| Audit gagal | 6 test rollback di `ConsolidatedRemediationTest` (dijalankan juga di MySQL, job 4) |

### Lint dan gaya

- `php -l` untuk 56 berkas PHP yang berubah: PASS di PHP 8.1.10, 8.3.25 dan 8.4.12.
- **PHP 8.2: NOT RUN** (tidak tersedia secara lokal).
- Pint: berkas yang gagal hanya karena perubahan sesi ini sudah dirapikan. Sepuluh berkas yang sudah gagal Pint di baseline (`c00dfd7`) dibiarkan agar diff tidak membesar.

### 14a. Hasil run akhir

Semua run akhir berjalan pada kode yang sama. Hash diff dan berkas baru dicatat sebelum dan sesudah, dan nilainya identik ("code unchanged during runs").

Kondisi umum:
- HEAD `c00dfd74493ccb3c37329b2e080adeca9a501189`, staged 0
- PHP 8.4.12, Windows
- MySQL 8.4.3, `REPEATABLE-READ`, InnoDB
- Semua run MySQL memakai `--fail-on-skipped`

| Run | Lingkungan | Test | Assertion | Skipped | Exit | Durasi | Hasil |
|---|---|---|---|---|---|---|---|
| `concurrency-final`: TransactionConcurrencyTest | MySQL | 15 | 288 | 0 | 0 | 129 dtk | PASS |
| `wallet-tripay-webhook-final`: Wallet, Tripay, Webhook | MySQL | 24 | 372 | 0 | 0 | 194 dtk | PASS |
| `supplier-race-final`: SupplierRaceTest | MySQL | 91 | 1113 | 0 | 0 | 697 dtk | PASS |
| `hardening-queue-consolidated-final`: TransactionHardening, QueueEvidence, ConsolidatedRemediation | MySQL | 129 | 816 | 0 | 0 | 46 dtk | PASS |
| `sqlite-final`: suite penuh | SQLite `:memory:` | 959 | 9726 | 34 | 0 | 232 dtk | PASS (dengan skip) |

Rincian 34 skip SQLite, semuanya sudah ada sebelum sesi ini:
- 23 test khusus MySQL: TransactionConcurrencyTest 15, WalletRaceTest 6, TripayRaceTest 2. Semuanya PASS di run MySQL di atas.
- 11 test yang memerlukan Chrome dan build Vite: MemberBrowserTest 9, OperationalPagesTest 1, SellerComparisonTest 1. Statusnya **NOT RUN** secara lokal.

Durasi SupplierRaceTest lokal (697 detik di Windows) cukup dekat dengan batas job 20 menit, jika waktu persiapan job ikut dihitung. Durasi di runner GitHub Linux belum diukur (NOT RUN).

Dokumen terlindungi: kedelapan hash SHA-256 cocok dengan baseline (OK 8/8). `git diff --check` bersih. Staging kosong. MySQL lokal sudah dimatikan.

Run antara (`concurrency-1` FAIL) adalah kegagalan alat test, bukan kode: kait jam memakai `DB::listen`, padahal GET_LOCK memakai PDO langsung. Kait dipindah ke driver, lalu run diulang. Semua run antara disimpan dan tidak dihapus.

## 15. Hal yang belum selesai, blocker dan risiko

- **B-1 (blocker):** 2FA admin opsional. Maker-checker tetap berlaku, tetapi akun admin yang hanya dilindungi kata sandi menjadi titik lemah.
- **B-2:** GitHub Actions NOT RUN. PHP 8.2 NOT RUN secara lokal.
- **B-3:** Format respons resmi Digiflazz untuk beberapa kasus (callback berlawanan, rc 03 berulang, harga berupa string berspasi) belum punya bukti dokumentasi resmi, jadi statusnya **UNKNOWN**. Test memakai bentuk yang diasumsikan.
- **R-1:** Pesanan sandbox tidak disentuh poller dan bisa tetap pending. Ini disengaja (tanpa debit), tetapi perlu pembersihan operasional.
- **R-2:** Pelepasan SN memakai webhook dengan `event_id` baru. Integrasi member yang men-dedup hanya berdasarkan `trx_id` akan mengabaikan pembaruan SN.
- **R-3:** Deret angka berbentuk token (grup 4 digit dengan satu jenis pemisah) sengaja tidak dianggap nomor HP agar token PLN lolos. Nomor HP yang ditulis persis dalam bentuk itu bisa lolos.
- **R-4:** Append-only belum ditegakkan di basis data (belum ada trigger atau pencabutan hak UPDATE/DELETE).
- **R-5:** Payload bukti disimpan tanpa enkripsi.
- **R-6:** Celah gaya Pint di baseline tetap ada (10 berkas).
- Dokumen terlindungi: tidak berubah (bagian 14a).

## 16. Rekomendasi untuk auditor

1. Mulai dari `TransactionProcessor::process()`, `claimSend()`, `canSend()`, `recoverLocked()` dan `refundable()`, lalu cocokkan dengan tabel di bagian 5 dan 6.
2. Coba cari jalur yang bisa mengubah `reserved` menjadi `started` tanpa CAS, atau me-refund upaya `started`.
3. Verifikasi bahwa `approval_requests` tidak bisa dieksekusi dua kali. Coba jalankan `WalletService::adjust` langsung, keputusan ulang dengan `decision_request_id` berbeda, dan admin yang sama sebagai maker dan checker lewat SQL langsung.
4. Uji `SerialNumber` dengan payload baru, terutama nomor HP berbentuk token (R-3).
5. Jalankan `wallet.yml` di GitHub Actions dan bandingkan durasi dengan bagian 14a.
6. Putuskan kebijakan 2FA wajib (B-1) dan penegakan append-only di tingkat DB (R-4) sebelum soft launch.
