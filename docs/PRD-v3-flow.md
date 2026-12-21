# PRD SakuStok v3: Rancangan Flow Pengembangan

Versi 3.1, 21 Desember 2026 (status diperbarui; rancangan flow tidak berubah).
Menggantikan rencana di `docs/PRD-v2.md` sebagai dokumen arah pengembangan berikutnya. Riwayat v1 (`docs/PRD.md`) dan v2 tetap disimpan.
Basis awal: `main` @ `f8d15ea`. Status di bawah diperbarui pada `main` @ `77af1c4` (PR #60).

Ringkasan: P0 sampai P2 backlog v2 sudah dikerjakan sebagian besar lewat PR #19 sampai #60. Dokumen ini mencatat status terkini, item yang masih tersisa, dan flow pengembangan berikutnya.

---

## 1. Kondisi terkini (diperbarui 21 Desember 2026)

| Area | Status |
| --- | --- |
| Engine transaksi, saldo atomik, ledger, idempotensi, state machine | Stabil dengan tes konkurensi |
| Webhook reseller (klaim, tanda tangan, retry, kirim ulang manual) | Selesai |
| Kunci Digiflazz dan serialisasi callback | Selesai |
| Panel reseller (detail transaksi, polling, revoke API key, salin kredensial) | Selesai |
| SEO publik (head, OG, JSON-LD, sitemap, katalog per kategori/brand) | Selesai |
| Admin (KPI omzet/modal/laba, filter tanggal, ekspor CSV, pengumuman, pengaturan nama situs dan banner pemeliharaan) | Selesai |
| 2FA TOTP, kode pemulihan, kunci WhatsApp profil | Selesai |
| Skor seller otomatis (informasi admin, tanpa mengubah urutan) | Selesai |
| CI konkurensi MySQL 8.4 InnoDB (P0-05: Wallet, TriPay, Supplier, Webhook) | **HIJAU** (`.github/workflows/wallet.yml` lulus di `main` pada run #50682353469 dan #50684286222) |
| Aksi massal markup/status produk + filter kategori (A1) | Selesai (PR #48) |
| Optimasi sinkronisasi katalog dan FraudMonitor (A8) | Selesai (PR #51) |
| Kuota invoice deposit aktif dan pemisahan aktivasi deposit (A6) | Selesai (PR #58) |
| Deploy otomatis dan arsip rilis deterministik (P0-2) | Selesai (PR #52 sampai #60) |

Angka tes terakhir: 498 tes lulus, 4 dilewati, pada suite lokal SQLite (lihat log CI untuk angka terkini).

---

## 1a. Status Tahap A

| Item | Status |
| --- | --- |
| A1 Bulk markup/status produk + filter kategori | Selesai (PR #48) |
| A2 Dokumentasi API lengkap + OpenAPI 3 | Belum; dilanjutkan sebagai P0-3 di `docs/PRD-v4-lanjutan.md` |
| A3 Detail produk publik | Belum |
| A4 Arsip produk | Belum |
| A5 Tambah/edit member admin | Sebagian: tampil dan koreksi member di admin, belum ada form buat member |
| A6 Kuota invoice deposit aktif + pemisahan aktivasi deposit | Selesai (PR #58) |
| A7 Retensi log otomatis | Belum |
| A8 Optimasi sync dan FraudMonitor | Selesai (PR #51) |

Notifikasi admin Telegram sudah tersedia secara opsional (PR #39, `docs/TELEGRAM_OPS.md`), sehingga item "Notifikasi admin" di tabel 2 kini menunggu nilai ambang dari pemilik, bukan lagi menunggu implementasi.

---

## 2. Yang masih tersisa dari backlog v2

| Prioritas | Item | Alasan masih terbuka |
| --- | --- | --- |
| P0 | Notifikasi admin (Telegram/email) untuk alert critical, saldo pemasok rendah, transaksi tertahan | Butuh token bot dan ambang saldo dari pemilik |
| P0 | Optimasi `CatalogSyncService::updateMappings()` dan pemisahan jadwal `FraudMonitor` ledger | Butuh pengukuran dataset besar; belum ada data produksi |
| P0 | Cek status tagihan TriPay dan preview biaya deposit | Butuh kredensial TriPay; hanya bisa diuji dengan akun merchant |
| P0 | Retensi log otomatis (`api_logs`, `security_events`, `catalog_syncs`) | Butuh keputusan masa retensi |
| P1 | Cek nickname game produksi + tombol di `/beli` | Butuh keputusan vendor cek ID |
| P1 | Perluasan kanal deposit TriPay | Butuh akun merchant yang mengaktifkan kanal tambahan |
| P1 | Bulk markup/status produk + filter kategori | Selesai (PR #48) |
| P1 | Dokumentasi API lengkap + OpenAPI | Bisa dikerjakan berikutnya (P0-3 PRD v4) |
| P2 | Detail produk publik (deskripsi, estimasi proses) | Bisa dikerjakan berikutnya |
| P2 | Arsip produk dan tambah/edit member admin | Bisa dikerjakan berikutnya |
| P2 | Kuota invoice deposit aktif dan pemisahan aktivasi deposit dari order | Selesai (PR #58) |
| P3 | Tier harga, pascabayar, multi-provider, deposit manual, penarikan saldo, aplikasi mobile | Perlu keputusan bisnis |

Diperbarui: revoke API key dan 2FA sudah selesai di PR #22 dan #27, jadi tidak lagi tercantum sebagai celah.

---

## 3. Prinsip flow pengembangan

1. **Satu PR, satu tujuan**: setiap perubahan kecil, dapat ditinjau, dan selalu disertai tes fitur.
2. **Aturan uang tidak boleh dilanggar**: saldo atomik, ledger sebagai sumber kebenaran, idempotensi, refund sekali, timeout bukan gagal.
3. **Bukti sebelum klaim**: angka atau klaim fitur harus punya bukti kode, tes, atau CI.
4. **Pekerjaan diparalelkan maksimal 4 stream** (batas API key), dan tidak pernah dua proses tes berat sekaligus pada satu repo.
5. **Keputusan pemilik dipisahkan**: hal yang butuh akun, token, atau pilihan bisnis ditandai dan tidak dikarang.
6. **Reliabilitas worker**: bila worker macet di provider (rate limit atau stream putus), koordinator menghentikannya dan melanjutkan pekerjaan yang sama sendiri, tanpa task atau PR duplikat.

---

## 4. Flow pengembangan berikutnya

```mermaid
flowchart TD
    A[Backlog dari PRD v3] --> B{Butuh pilihan pemilik?}
    B -->|Ya| C[Tandai Needs you di item, lanjut item lain]
    B -->|Tidak| D[Spesifikasi tugas jelas]
    D --> E[Worker atau koordinator: kode + tes]
    C -->|Pemilik menjawab| D
    E --> F[PR: CI PHP 8.2 dan 8.4]
    F -->|Gagal| G[Perbaiki berdasar log CI]
    G --> F
    F -->|Hijau| H[Review perubahan dan merge squash]
    H --> I[CI main hijau]
    I --> J[Perbarui PRD/status]
    J --> A
```

### Tahap A: Penuntasan sisa yang bisa dikerjakan tanpa keputusan pemilik

Urutan yang disarankan:

1. **A1 Bulk markup/status produk + filter kategori** (P1). Admin bisa memilih banyak SKU, menerapkan markup nominal atau persen, dan mengubah status, dengan audit log dan konfirmasi sandi. Kriteria: tidak ada produk aktif yang dijual di bawah modal + margin.
2. **A2 Dokumentasi API lengkap + OpenAPI 3** (P1). Tabel kode error, contoh JSON semua endpoint, jadwal retry webhook, contoh cURL/Node/Python, dan berkas OpenAPI di `docs/`.
3. **A3 Detail produk publik** (P2). Deskripsi, estimasi proses, dan catatan per kategori dari data produk.
4. **A4 Arsip produk** (P2). Soft delete dengan audit; transaksi lama tetap terbaca.
5. **A5 Tambah/edit member admin** (P2). Dengan audit dan tanpa bypass rahasia.
6. **A6 Kuota invoice deposit aktif + pemisahan aktivasi deposit** (P2).
7. **A7 Retensi log otomatis** (P0, bisa memakai retensi default yang cukup aman seperti 90 hari untuk log API dan 180 hari untuk keamanan, lalu diubah admin).
8. **A8 Optimasi sync dan FraudMonitor** (P0). Ukur pada dataset sintetis besar lalu buktikan perbaikannya.

### Tahap B: Butuh keputusan atau akses pemilik

| Blok | Yang dibutuhkan |
| --- | --- |
| Notifikasi admin | Token bot Telegram atau kanal lain + ambang saldo pemasok |
| Cek status TriPay / preview biaya | Kredensial akun TriPay sandbox |
| Cek nickname produksi | Vendor/API cek ID |
| Kanal deposit tambahan | Akun merchant dengan kanal aktif |
| Tier harga, pascabayar, multi-provider | Keputusan bisnis dan prioritas |

### Tahap C: Setelah keputusan

Implementasi mengikuti pola Tahap A, lalu dokumentasi dan PRD diperbarui kembali.

---

## 5. Definisi selesai untuk setiap PR

- Tes baru untuk perilaku yang ditambahkan atau diubah.
- Suite penuh lulus lokal dan CI PHP 8.2 serta 8.4 hijau.
- Tidak ada perubahan pada kontrak lama (API, webhook, format respons) tanpa tes yang membuktikan kompatibilitas.
- Tidak ada rahasia di repo.
- Ringkasan perubahan dan bukti tes ada di deskripsi PR.

### Pengujian konkurensi MySQL 8.4 / InnoDB (P0-05)

Workflow `.github/workflows/wallet.yml` diperluas untuk menguji race condition pada `mysql:8.4` (`pull_request` ke `main`, `push` ke `main` dan `feat/**`, serta `workflow_dispatch`):

- **Isolasi & verifikasi mesin:** memakai database CI terisolasi (`sakustok_ci_test` / `sakustok_ci`, `DB_SOCKET=''`), memverifikasi `VERSION()` `8.4.*` dan `@@default_storage_engine = InnoDB`, menjalankan `php artisan migrate --force` + `migrate:status`, lalu memverifikasi seluruh `BASE TABLE` memakai engine `InnoDB`.
- **Konsistensi subprocess & bootstrap:** `composer install --no-plugins --no-scripts` diikuti `php artisan package:discover --no-interaction`, `pdo_sqlite` (dipakai `WebhookRaceTest` untuk guard PDO lintas DB), dan `npm run build` (dibutuhkan `GET /integrasi` pada `WebhookRaceTest`). Subprocess (`wallet-process.php`, `tripay-process.php`, `supplier-process.php`, `webhook-worker.php`) mewarisi variabel `DB_*` yang sama dan tervalidasi oleh `RaceDatabase::child()`.
- **Eksekusi serial tanpa skip diam-diam:** keempat suite dijalankan berurutan dengan `--testdox --fail-on-skipped --fail-on-incomplete --fail-on-warning`:
  - **Wallet (`WalletRaceTest`):** inisialisasi saldo serentak & debit bersyarat lintas 2 koneksi MySQL, duplikasi `purchase`/`refund` via `unique_ledger_entry`, dan `ref_id` sama panel+API.
  - **TriPay (`TripayRaceTest`):** pembacaan `DepositService::reconcile()` saat callback sedang commit `PAID` sehingga tetap 1 mutasi Rp50.000. *(Duplikasi callback & edge case biaya/waktu tercakup di suite SQLite `TripayReconcileTest`/`MemberFlowTest`.)*
  - **Supplier (`SupplierRaceTest`):** koneksi callback kedua & subprocess `GET_LOCK` (`information_schema.processlist`), konflik/timeout/ack `03`, pemulihan `send_token`, dan retry refund SQLSTATE `40001` simulasi.
  - **Webhook (`WebhookRaceTest`):** klaim serentak subprocess `webhook-worker.php`, pencegahan kirim ganda, backoff 8 upaya dengan satu `event_id`, `webhooks:recover`, dan guard identitas DB/tabel antrean.
- **Status saat ini:** **PASS**. Keempat suite lulus di GitHub Actions MySQL 8.4 InnoDB (run `main` #50682353469 dan #50684286222).
- **Kriteria penerimaan pengujian:** migrasi maju MySQL 8.4 bersih dengan seluruh tabel `InnoDB`, keempat race suite lulus di GitHub Actions tanpa skip/warning/incomplete, dan suite SQLite PHP 8.2/8.4 tetap lulus.

---

## 6. Risiko dan mitigasi

| Risiko | Mitigasi |
| --- | --- |
| Provider worker macet atau rate limit | Maksimal 4 stream; koordinator mengambil alih pekerjaan yang macet |
| Regresi aturan uang | Tes khusus wallet, state machine, refund, idempotensi wajib ada |
| Perubahan UI memecah tes lama | Perbarui tes yang memang menguji perilaku baru, jangan melonggarkan asersi |
| Data produksi belum ada untuk optimasi | Ukur dengan dataset sintetis dan jelaskan batasannya |
| Keputusan pemilik menumpuk | Setiap keputusan dicatat sebagai item Needs you dengan pilihan |

---

## 7. Keputusan terbuka

1. Kanal notifikasi admin: Telegram, email, atau WhatsApp?
2. Ambang saldo pemasok rendah untuk alert?
3. Masa retensi log yang diinginkan?
4. Vendor cek nickname?
5. Kanal deposit tambahan mana yang dibutuhkan dulu?
6. Kapan tier harga reseller diaktifkan?
