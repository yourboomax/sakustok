# PRD SakuStok v2

Versi 2.0, 20 Desember 2026.
Basis: `main` @ `5a1fb85` (19 Desember 2026, PR #19). Menggantikan `docs/PRD.md` v1.0 sebagai rujukan rencana, tanpa menghapusnya.
Sumber: `docs/PRD.md` v1.0, `docs/SAKUSTOK_GAP_ANALYSIS.md` (audit pada `bdcf139`), `docs/deposit.md`, `docs/webhook-reseller.md`, `docs/pemulihan-pengiriman.md`, `docs/pemeriksaan-margin.md`, `AGENTS.md`, `README.md`, dan verifikasi langsung kode di `main`.

Klaim status di dokumen ini diberi bukti berkas atau route. Sesuatu yang tidak diperiksa langsung ditandai "belum diverifikasi".

---

## 1. Ringkasan produk

SakuStok adalah platform pemasok produk digital model host-to-host (H2H) untuk reseller. Member mendaftar, mengisi saldo deposit, lalu membeli pulsa, paket data, top-up game, voucher, dan PPOB lewat panel web atau API. Katalog dikurasi dari Digiflazz sehingga satu SKU punya satu harga dan satu format respons, dengan seller cadangan otomatis bila seller utama gagal.

Nilai jual: harga seragam, ketersediaan tinggi, status transaksi akurat, saldo aman (ledger mutasi), dan API yang nyaman untuk integrator.

### Tujuan

1. Satu akun, satu saldo, satu engine transaksi untuk panel dan API.
2. Setiap transaksi berakhir dengan status final yang jelas; gagal berarti refund otomatis.
3. Identitas pemasok tersembunyi dari member.
4. Dokumentasi, sandbox, dan log cukup untuk integrasi developer tanpa bantuan CS.

### Batasan versi berjalan

- Tanpa toko publik: pembelian hanya untuk member terdaftar lewat panel dan API; halaman publik hanya katalog informasi.
- Pembayaran hanya melalui saldo deposit, bukan bayar per transaksi.
- Belum ada penarikan saldo ke rekening.
- Belum ada aplikasi mobile; panel responsif di peramban.
- Tier harga belum aktif; struktur `product_prices.tier` ada tetapi semua kode memakai `'public'` (`app/Models/Product.php`, `app/Services/AdminCatalog.php`, `app/Services/CatalogService.php`).

### Glosarium

| Istilah | Arti |
| --- | --- |
| H2H | Host-to-host: transaksi otomatis antar sistem via API. |
| SKU internal | Kode produk milik SakuStok yang dipetakan ke kode Digiflazz. |
| Seller | Akun penjual di Digiflazz yang menyediakan stok. |
| Upaya (attempt) | Satu pengiriman ke pemasok untuk satu transaksi. |
| Ledger | `balance_mutations`, sumber kebenaran saldo. |
| Izin kirim (`send_token`) | Token yang membatasi hanya satu pengirim aktif per pesanan. |
| Sandbox | Mode uji dengan produk simulasi tanpa saldo sungguhan. |

---

## 2. Pengguna

| Segmen | Cara memakai | Kebutuhan utama |
| --- | --- | --- |
| Reseller manual | Panel web | Proses cepat, cek ID, riwayat jelas, status live |
| Pemilik toko online | API H2H + webhook | Ketersediaan, status akurat, webhook andal |
| Developer | API, sandbox, dokumentasi | Dokumen lengkap, contoh respons, log request |
| Admin internal | Panel admin | Produk, seller, harga, member, refund, rekonsiliasi, audit |

---

## 3. Alur layanan end-to-end

1. **Pendaftaran**: isi nama, email, nomor WhatsApp, sandi, setujui S&K; verifikasi email (`routes/auth.php`, `RegisterRequest`).
2. **Deposit**: pilih nominal dan kanal TriPay (QRIS, BRI VA, BNI VA); callback terverifikasi menambah saldo dan mencatat mutasi (`DepositService`, `TripayDriver`).
3. **Pembelian**: pilih produk, isi tujuan (nomor HP, ID game + zona/server); saldo dipotong atomik, transaksi `pending` (`TransactionService`).
4. **Pemrosesan**: worker mengirim ke seller terkurasi, menyimpan upaya dan respons mentah; callback dan poller memantau (`ProcessTransaction`, `TransactionProcessor`).
5. **Penyelesaian**: status final tersimpan, refund otomatis bila gagal, webhook reseller dijadwalkan (`WebhookService`, `DispatchMemberWebhook`).

```mermaid
flowchart LR
    A[Daftar & verifikasi] --> B[Deposit TriPay]
    B --> C[Saldo & mutasi]
    C --> D[Pesan via panel/API]
    D --> E[Debit atomik + pending]
    E --> F[Kirim ke seller]
    F --> G{Hasil}
    G -->|Sukses| H[Final sukses + SN]
    G -->|Gagal pasti| I[Refund otomatis]
    G -->|Tidak pasti| J[Pending + poller / review]
    H --> K[Webhook reseller]
    I --> K
```

---

## 4. Kebutuhan fungsional per modul

Legend: **Ada** = terverifikasi di kode dan ada tes atau route; **Sebagian** = sebagian jalur tersedia; **Belum** = tidak ada.

### 4.1 Akun dan autentikasi

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-01 | Registrasi dengan verifikasi email sebelum deposit | Ada | `routes/auth.php`, `RegisterRequest`, `app/Models/User.php` |
| FR-02 | Batas percobaan login, proteksi bot | Ada | `LoginRequest`, `GuardAgainstBots`, `SecurityHardeningTest` |
| FR-03 | 2FA TOTP opsional | Belum | Tidak ada kolom `two_factor_secret` di migrasi |
| FR-04 | Admin bisa membekukan akun; akun beku tidak bisa transaksi/API | Ada (parsial) | `MemberActionRequest`, `TransactionService`; akun beku masih bisa login ke panel web |
| FR-05 | Kelola nomor WhatsApp dari profil | Sebagian | `whatsapp` ada di `users` (migrasi 2026_12_19_000002), tidak tampil di `/profile` |
| FR-06 | Hapus akun aman | Ada | `ProfileController::destroy` memblokir akun berhistori dengan alasan 422 + audit `account.deletion_blocked` (PR #18) |

### 4.2 Saldo dan deposit

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-10 | Setiap perubahan saldo punya baris mutasi | Ada | `WalletService`, unique `unique_ledger_entry` |
| FR-11 | Pemotongan saldo atomik bersyarat | Ada | `WalletService::change()` |
| FR-12 | Callback deposit terverifikasi dan idempoten | Ada | `TripayCallbackRequest`, `DepositService` |
| FR-13 | Minimal deposit diatur admin | Ada | `settings.min_deposit`, `config/h2h.php` |
| FR-14 | Koreksi saldo manual dengan alasan + audit | Ada | `AdminTransactionService`, `audit_logs` |
| FR-15 | Kanal deposit beragam (e-wallet, VA lain, retail, transfer manual) | Belum | `config/h2h.php` hanya QRIS, BRIVA, BNIVA |
| FR-16 | Preview biaya deposit sebelum checkout | Belum | `member/deposit.blade.php` |
| FR-17 | Cek status tagihan ulang ke TriPay dari admin | Belum | Tidak ada endpoint status TriPay |
| FR-18 | Tautan bayar ulang deposit tertunda | Ada | `/deposit/{deposit}/lanjutkan`, `deposits.checkout_url` (PR #19) |
| FR-19 | Batas kuota invoice `unpaid` aktif per member | Belum | Hanya throttle `5/menit` di `routes/web.php` |

### 4.3 Transaksi dan engine

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-20 | State machine ketat `pending` ke `success`/`failed` | Ada | `TransactionProcessor`, conditional update |
| FR-21 | Refund otomatis sekali per transaksi gagal | Ada | `WalletService::refund`, `H2hTest` |
| FR-22 | Idempotensi `(user_id, ref_id)` | Ada | Unique index di migrasi h2h |
| FR-23 | Cek nickname game produksi (sinkron + cache) | Sebagian | `CatalogService::checkId` menolak 503 kode `22` di luar sandbox |
| FR-24 | Riwayat transaksi dengan filter dan ekspor CSV | Ada | `/riwayat`, `/riwayat/unduh` |
| FR-25 | Detail transaksi dan status live di riwayat | Belum | Tidak ada polling JS atau halaman detail (`member/history.blade.php`) |
| FR-26 | Validasi tujuan sesuai profil produk (numerik, alfanumerik, Riot ID, server) | Ada | `ProductInputProfile`, `OrderRequest`, migrasi `add_input_metadata_to_products` |
| FR-27 | Modal konfirmasi sebelum debit | Belum | `member/buy.blade.php` |
| FR-28 | Failover hanya pada gagal pasti; timeout tetap pending | Ada | `TransactionProcessor`, `DigiflazzBoundaryTest` |
| FR-29 | Serialisasi pengiriman vs callback (kunci sesi) | Ada | `DigiflazzSendLock`, `DigiflazzSendLockTest` |
| FR-30 | Poller dan pemulihan pesanan tertahan | Ada | `routes/console.php`, `h2h:settle-stopped` |

### 4.4 Katalog, produk, harga

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-40 | SKU internal dipetakan ke beberapa kode Digiflazz | Ada | `supplier_products`, `AdminCatalog` |
| FR-41 | Harga jual dari modal + margin | Ada | `CatalogSyncService`, `AdminCatalog` |
| FR-42 | Sinkron pricelist terjadwal; produk tanpa seller nonaktif | Ada | `h2h:sync` tiap 30 menit (`routes/console.php`) |
| FR-43 | Aturan input per brand dengan alias eksplisit | Ada | `config/h2h.php` `catalog_input_rules.brands`, `ProductInputProfile` |
| FR-44 | Bulk markup (nominal/%) dan bulk status produk | Belum | `admin/products.blade.php` hanya edit per produk |
| FR-45 | Arsip/hapus produk | Belum | Hanya status active/inactive/disturbed |
| FR-46 | Skor seller otomatis dan reorder | Belum | Tidak ada tabel `seller_scores` di migrasi |
| FR-47 | Produk pascabayar (inquiry/pay tagihan) | Belum | Driver hanya `cmd: prepaid` |
| FR-48 | Multi-provider di admin | Belum | Hardcode `digiflazz`/`mock` di `config/h2h.php` |

### 4.5 Panel reseller

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-50 | Dashboard saldo dan ringkasan | Ada | `MemberController::index`, `member/home.blade.php` |
| FR-51 | Beli produk | Ada | `/beli`, `/order` |
| FR-52 | Riwayat dan ekspor | Ada | `/riwayat`, `/riwayat/unduh` |
| FR-53 | Deposit dan riwayat deposit | Ada (terbatas kanal) | `/deposit`, `/deposit/riwayat` |
| FR-54 | Mutasi saldo | Ada | `/mutasi` |
| FR-55 | Daftar harga dan unduh CSV | Ada | `/daftar-harga`, `/integrasi/produk.csv` |
| FR-56 | Pengaturan API: kunci production/sandbox, IP whitelist, webhook URL | Ada | `/integrasi`, `CredentialService` |
| FR-57 | Revoke/nonaktifkan API key | Belum | `CredentialController` hanya buat/regenerate |
| FR-58 | Kirim ulang webhook manual | Belum | Tidak ada di `api/credentials.blade.php` |
| FR-59 | Log request API dan webhook penuh (filter, paginasi, WIB) | Sebagian | Ringkasan di `/integrasi`, waktu tampil UTC |
| FR-60 | Detail produk (deskripsi, estimasi proses) | Belum | Hanya ringkasan di `/beli` dan `/daftar-harga` |

### 4.6 Panel admin

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-70 | Dashboard operasional dan antrean tinjauan | Ada | `AdminPanel::dashboard`, `admin/index.blade.php` |
| FR-71 | Manajemen member (lihat, freeze, koreksi saldo) | Ada | `/admin/member`, `/admin/member/{member}` |
| FR-72 | Tambah/edit data member | Belum | Tidak ada form |
| FR-73 | Transaksi: cari, filter status/mode/today/review/stale | Ada | `AdminPanel::orders` |
| FR-74 | Transaksi: filter rentang tanggal, opsi sandbox, ekspor CSV | Belum | `orders()` hanya `today` |
| FR-75 | Omzet, modal, laba di dashboard dan rekonsiliasi | Belum | Tidak ada `SUM(price)`/`SUM(cost)` di `AdminPanel` |
| FR-76 | Detail webhook lengkap di detail transaksi (`event_id`, `outcome`, `delivered_at`, `next_retry_at`) | Belum | `admin/transaction.blade.php` belum menampilkan |
| FR-77 | Filter kategori di `/admin/produk` | Belum | Hanya cari + status |
| FR-78 | Log, anti-fraud, audit | Ada | `/admin/monitoring/log`, `/admin/anti-fraud`, `/admin/audit` |
| FR-79 | Rekonsiliasi harian otomatis | Ada | `h2h:reconcile` 00:30 WIB |
| FR-80 | Pengaturan sistem (identitas, logo, metode bayar, maintenance) | Sebagian | Hanya `min_deposit`, `default_margin`, kontak |

### 4.7 API dan developer

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-90 | Autentikasi HMAC-SHA256, timestamp, IP whitelist, rate limit, log | Ada | `AuthenticateH2h`, `routes/api.php` |
| FR-91 | Endpoint saldo, produk, transaksi, cek status | Ada | `H2hController` |
| FR-92 | Endpoint cek ID | Sebagian | Sandbox simulasi; produksi 503 |
| FR-93 | Webhook reseller bertanda tangan dengan retry dan log | Ada | `WebhookService`, `docs/webhook-reseller.md` |
| FR-94 | Dokumentasi lengkap (contoh respons, kode error, cURL/Node/Python) | Sebagian | `api/docs.blade.php` belum memuat semua |
| FR-95 | OpenAPI/Postman spec | Belum | Tidak ada |

### 4.8 Publik dan SEO

| ID | Kebutuhan | Status | Bukti |
| --- | --- | --- | --- |
| FR-100 | Beranda dan halaman Company (tentang, produk, FAQ, kontak, ketentuan, privasi, testimoni) | Ada | `HomeController`, `web.php` `/{page}` |
| FR-101 | Form kontak, newsletter, testimoni dengan bot guard | Ada | `routes/web.php` |
| FR-102 | Katalog publik per kategori/brand | Belum | Tidak ada route `/produk/{kategori}` |
| FR-103 | Sitemap, robots dinamis, Open Graph, schema.org | Sebagian | `public/robots.txt` ada; canonical ada di `welcome.blade.php`; sitemap dan OG tidak ada |

---

## 5. Aturan bisnis kritis

Wajib dipertahankan pada semua perubahan berikutnya, masing-masing dengan tes khusus.

1. **Saldo atomik**: potong dengan satu query bersyarat `where amount >= :price`, lalu insert mutasi dalam transaksi DB yang sama (`WalletService::change()`).
2. **Mutasi adalah sumber kebenaran**: `balances.amount` hanya cache, bisa dihitung ulang dari `balance_mutations`.
3. **Idempotensi**: unique `(user_id, ref_id)` pada `transactions`; request ulang mengembalikan transaksi yang sama.
4. **State machine ketat**: hanya `pending -> success` atau `pending -> failed`; update dari status final ditolak dan ditandai review.
5. **Timeout bukan gagal**: error jaringan atau status tidak jelas tetap `pending`; failover hanya bila pemasok jelas menyatakan gagal.
6. **Refund sekali**: mutasi refund dalam transaksi DB yang sama dengan perubahan status (`WalletService::refund`).
7. **Normalisasi respons**: respons pemasok tidak pernah diteruskan mentah; kontak/identitas seller dibuang; respons asli hanya di `transaction_attempts`.
8. **Callback idempoten**: Digiflazz (HMAC-SHA1 `X-Hub-Signature`) dan TriPay (HMAC-SHA256) diverifikasi dan aman bila ganda.
9. **Deposit kedaluwarsa**: `unpaid` lewat `expired_at` menjadi `expired`; callback telat tidak menambah saldo, ditandai review.
10. **Koreksi manual** wajib alasan dan tercatat di `audit_logs`.
11. **Satu pengirim per pesanan**: `send_token` dan `DigiflazzSendLock` menjamin callback tidak balapan dengan pengiriman.
12. **Tanpa rahasia di repo**: kredensial hanya di `.env`/penyimpanan terenkripsi.

---

## 6. Spesifikasi API H2H v1 (kondisi sekarang)

REST JSON di `/api/v1`, middleware `AuthenticateH2h` (`routes/api.php`).

### Autentikasi

- `X-API-Key`: kunci member.
- `X-Timestamp`: epoch detik, ditolak jika terlalu jauh.
- `X-Signature`: `hex(HMAC_SHA256(secret, timestamp + "." + raw_body))`; GET memakai body kosong.
- Mode production memakai IP whitelist; sandbox memakai kunci terpisah, tanpa saldo sungguhan, dengan produk uji.
- Rate limit per kunci dan IP; request/response dicatat di `api_logs` tanpa secret.

### Endpoint

| Metode | Endpoint | Fungsi | Status |
| --- | --- | --- | --- |
| GET | `/api/v1/balance` | Cek saldo | Ada |
| GET | `/api/v1/products` | Daftar harga dan status | Ada |
| POST | `/api/v1/check-id` | Cek ID/nickname | Sebagian (produksi 503 `22`) |
| POST | `/api/v1/transactions` | Buat transaksi dengan `ref_id` unik | Ada |
| GET | `/api/v1/transactions/{ref_id}` | Cek status | Ada |
| POST | `/api/callbacks/tripay` | Callback deposit | Ada (internal) |
| POST | `/api/callbacks/digiflazz` | Callback pemasok | Ada (internal) |

### Contoh request dan respons transaksi

```json
{ "ref_id": "INV-0001", "sku": "ML86", "destination": "12345678", "zone": "1234" }
```

```json
{
    "success": true,
    "code": "00",
    "data": {
        "trx_id": "SKS2612180001",
        "ref_id": "INV-0001",
        "sku": "ML86",
        "destination": "12345678",
        "price": 19500,
        "status": "pending",
        "sn": null,
        "message": "Transaksi sedang diproses",
        "created_at": "2026-12-18T12:00:00+07:00"
    }
}
```

### Status transaksi

| Status | Arti | Saldo |
| --- | --- | --- |
| pending | Diproses | Sudah terpotong |
| success | Berhasil, SN tersedia | Tetap terpotong |
| failed | Gagal | Dikembalikan otomatis |

### Kode respons platform

| Kode | Arti |
| --- | --- |
| 00 | Berhasil diterima atau sukses |
| 10 | Signature tidak valid |
| 11 | Timestamp kedaluwarsa |
| 12 | IP tidak terdaftar |
| 13 | API key tidak valid atau akun dibekukan |
| 20 | Saldo tidak cukup |
| 21 | Produk tidak ditemukan |
| 22 | Produk sedang gangguan / verifikasi ID belum tersedia |
| 23 | Tujuan tidak valid |
| 24 | ref_id sudah dipakai dengan data berbeda |
| 30 | Transaksi gagal dari pemasok (pesan dinormalisasi) |
| 99 | Kesalahan sistem, cek status dengan ref_id yang sama |

### Webhook ke member

- Dikirim saat status final ke `webhook_url`: header `X-SakuStok-Signature` (HMAC-SHA256) dan `X-SakuStok-Event`.
- Retry dengan backoff hingga dibalas 2xx; semua percobaan di `webhook_deliveries`, terlihat di panel, bisa dikirim ulang manual (fitur kirim ulang manual belum ada, lihat FR-58).
- Rincian di `docs/webhook-reseller.md`.

### Perbedaan dengan dokumen lama

- `POST /check-id` di v1.0 dianggap tersedia; kini jelas hanya simulasi sandbox.
- Format `destination`/`zone` kini mengikuti profil per produk (`ProductInputProfile`), bukan hanya angka.
- Endpoint internal callback tidak termasuk kontrak publik.

---

## 7. Model data ringkas

| Tabel | Fungsi |
| --- | --- |
| `users`, `api_credentials` | Akun dan kunci API (production/sandbox, IP whitelist, webhook URL) |
| `balances`, `balance_mutations` | Cache saldo dan ledger sumber kebenaran |
| `deposits` | Invoice deposit (TriPay, `checkout_url`, status, `expired_at`) |
| `categories`, `products`, `product_prices`, `supplier_products` | Katalog, harga per tier (kini hanya `public`), mapping seller |
| `seller_order_logs` | Riwayat perubahan urutan seller |
| `transactions`, `transaction_attempts` | Pesanan member dan upaya ke pemasok (`send_token`, `needs_review`) |
| `webhook_deliveries` | Log webhook reseller (`claim_token`, `event_id`, status) |
| `api_logs`, `audit_logs`, `security_events`, `fraud_alerts`, `catalog_syncs`, `catalog_offers`, `reconciliations`, `settings` | Operasional, keamanan, audit, konfigurasi |

Semua nominal uang disimpan sebagai integer rupiah (bigint), bukan float.

---

## 8. Non-fungsional

| Aspek | Target |
| --- | --- |
| Respons API transaksi | p95 di bawah 300 ms (jawaban pending) |
| Cek saldo dan daftar harga | p95 di bawah 150 ms |
| Ketersediaan API | 99,5% per bulan |
| Kapasitas awal | Minimal 50 transaksi/detik saat sibuk |
| Integritas saldo | Selisih ledger dan saldo nol pada rekonsiliasi harian |
| Webhook | Percobaan pertama paling lambat 5 detik setelah status final |
| Backup | Harian dengan uji pemulihan berkala |

Keamanan: rahasia tersimpan terenkripsi, rate limit, otorisasi per resource, header keamanan dan CSP, audit append-only, TrustProxies berbasis `security.trusted_proxies` (PR #18), VAPT sebelum rilis publik.

Pemeliharaan: retensi log belum otomatis (`api_logs`, `security_events`, `catalog_syncs`).

---

## 9. Analisis celah

Prioritas: **P0** penghambat rilis, **P1** penting, **P2** peningkatan, **P3** jangka panjang.

### 9.1 Akun dan keamanan

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Akun beku masih bisa login web | Freeze hanya memblokir transaksi/deposit/API | `MemberActionRequest`, `TransactionService` | Member beku melihat panel dan data | P2 |
| 2FA dan notifikasi perangkat baru belum ada | Tidak ada kolom/middleware | migrasi `users` | Akun rentan bila sandi bocor | P2 |
| WhatsApp tidak bisa diubah | Kolom ada, UI tidak | `users.whatsapp`, `profile/edit.blade.php` | Kontak tidak bisa dikoreksi | P2 |
| Manajemen sesi aktif | Belum ada | — | Sulit mencabut sesi bocor | P3 |

### 9.2 Deposit dan pembayaran

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Kanal pembayaran terbatas | Hanya QRIS, BRIVA, BNIVA | `config/h2h.php` | Reseller pun sulit deposit | P1 |
| Tanpa preview biaya | Biaya baru tampil setelah checkout | `member/deposit.blade.php` | Kejutan biaya | P2 |
| Tidak ada cek status tagihan | Deposit tertahan bila TriPay timeout | `DepositService` | Saldo tertahan, CS manual | P1 |
| Kuota invoice belum dibatasi | Hanya throttle 5/menit | `routes/web.php` | Spam invoice `unpaid` | P2 |
| Masa berlaku deposit hardcoded 1 jam | Tidak bisa diatur | `DepositService` | Kurang fleksibel | P3 |
| Deposit ditentukan `ordersEnabled()` | Deposit ikut terkunci bila order live dimatikan | `TradingMode::depositsEnabled()` | Tidak bisa uji deposit terpisah | P2 |

### 9.3 Transaksi dan engine

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Cek nickname produksi belum ada | 503 di produksi | `CatalogService::checkId` | Reseller salah ketik ID | P1 |
| Detail transaksi dan polling belum ada | Riwayat statis | `member/history.blade.php` | Menunggu pending tanpa informasi | P1 |
| Modal konfirmasi beli belum ada | Langsung debit | `member/buy.blade.php` | Debit tak sengaja | P2 |
| `balance_after` dari SELECT biasa | Tanpa `lockForUpdate()` | `WalletService` | Risiko snapshot basi di MySQL REPEATABLE READ | P2 |
| Callback sinkron menunggu kunci 20 detik | Bila pengirim menahan kunci | `routes/api.php`, `DigiflazzSendLock` | Digiflazz bisa menerima 503 | P2 (terdokumentasi) |
| Nama lock tanpa prefix database | Dua instance di satu server bisa saling tunggu | `DigiflazzSendLock` | Blocking antar instance | P3 |

### 9.4 Katalog, produk, harga

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Tanpa bulk markup/status | Edit satu per satu | `admin/products.blade.php` | Tidak realistis untuk ribuan SKU | P1 |
| Tanpa arsip produk | Hanya status | `AdminCatalog` | Katalog kotor | P2 |
| Tanpa filter kategori di produk | Hanya cari + status | `admin/products.blade.php` | Sulit menemukan SKU | P2 |
| Skor seller otomatis belum ada | Prioritas manual | `supplier_products.priority` | Kurasi manual berat | P2 |
| Pascabayar belum ada | Hanya prabayar | `DigiflazzDriver` | Hilang segmen PPOB tagihan | P3 |
| Multi-provider belum ada | Hardcode driver | `config/h2h.php` | Vendor lock-in | P3 |
| `updateMappings()` satu per satu | `save()` per SKU dalam transaksi panjang | `CatalogSyncService` | Timeout di hosting saat 12k SKU | P1 |

### 9.5 Panel reseller

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Tanpa revoke API key | Hanya buat/regenerate | `CredentialController` | Kunci bocor tak bisa dicabut cepat | P1 |
| Tanpa kirim ulang webhook | — | `api/credentials.blade.php` | Debug integrasi lambat | P1 |
| Log waktu UTC | Bukan WIB | `api/credentials.blade.php` | Membingungkan | P2 |
| Flash klaim update otomatis | Tanpa polling | `member/history.blade.php` | Ekspektasi keliru | P2 |
| Detail produk tidak ada | Hanya ringkasan | `member/buy.blade.php` | Info kurang | P2 |

### 9.6 Panel admin

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Tanpa KPI omzet/modal/laba | Tidak ada agregasi | `AdminPanel::dashboard` | Pemilik tak melihat profit | P1 |
| Filter transaksi terbatas | Hanya `today`, tanpa sandbox di UI | `AdminPanel::orders` | Audit lambat | P2 |
| Tidak ada ekspor CSV admin | — | — | Laporan manual | P2 |
| Detail webhook kurang | Tanpa `event_id`/`outcome`/`next_retry_at` | `admin/transaction.blade.php` | Troubleshooting lambat | P2 |
| Tambah/edit member tidak ada | Hanya freeze dan koreksi saldo | `admin/members.blade.php` | Onboarding manual sulit | P2 |
| Pengaturan sistem minim | Identitas/logo/metode bayar terkunci di kode | `admin/settings.blade.php` | Sulit dikelola tanpa deploy | P2 |

### 9.7 API dan developer

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Docs belum lengkap | Tanpa tabel error, contoh JSON, cURL/Node/Python | `api/docs.blade.php` | Integrasi lambat, tanya CS | P1 |
| Tanpa OpenAPI/Postman | — | — | Tidak bisa generate klien | P2 |
| Cek ID produksi | 503 | `CatalogService::checkId` | Fitur setengah | P1 |

### 9.8 Operasional, notifikasi, retensi

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Notifikasi Telegram/Email/WA belum ada | Tidak ada kanal alert | — | Alert critical terlambat dilihat | P1 |
| Pengumuman dinamis belum ada | Teks statis | `member/home.blade.php` | Info manual tiap kali | P2 |
| Retensi log belum otomatis | Tabel tumbuh terus | `api_logs`, `security_events`, `catalog_syncs` | DB membengkak | P2 |
| `FraudMonitor::scan()` penuh tiap menit | `SUM(amount) GROUP BY user_id` | `FraudMonitor` | Beban DB saat data besar | P1 |

### 9.9 Publik dan SEO

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Sitemap dan OG belum ada | Hanya canonical dan robots statis | `welcome.blade.php`, `public/robots.txt` | SEO organik kurang | P3 |
| Halaman katalog publik belum ada | Hanya halaman Company | `routes/web.php` | Kurang konten masuk | P3 |
| Halaman error kustom belum ada | Default Laravel | `resources/views/errors` tidak ada | Tampilan tidak konsisten | P2 |

### 9.10 Pengujian dan dokumentasi

| Temuan | Kondisi sekarang | Bukti | Dampak | Prioritas |
| --- | --- | --- | --- | --- |
| Izin POSIX di Windows | Sudah dilewati dengan helper | `CatalogSyncTest` (PR #17) | Tidak ada | Selesai |
| Cek ID produksi belum dites | Tidak bisa tanpa vendor | `CatalogService` | Regresi tak terdeteksi | P1 |
| Tidak ada tes performa | Hanya fungsi | `tests` | Kapasitas tak terbukti | P2 |
| Drift dokumentasi jadwal cron | Sudah 30 menit di kode | `routes/console.php`, `admin/catalog.blade.php` | Membingungkan | P2 |

---

## 10. Daftar bug yang perlu diperbaiki

| # | Bug | Bukti | Tingkat |
| --- | --- | --- | --- |
| B1 | Akun beku tetap bisa login ke panel web | `MemberActionRequest`, sesi login | Sedang |
| B2 | Waktu log API/webhook tampil UTC mentah | `api/credentials.blade.php` | Rendah |
| B3 | `balance_after` dibaca tanpa `lockForUpdate()` | `WalletService` | Sedang |
| B4 | Deposit terkunci saat order live dimatikan | `TradingMode::depositsEnabled()` | Sedang |
| B5 | `balance()` Digiflazz bisa `null` bila JSON mengembalikan string | `DigiflazzDriver::balance` | Rendah |
| B6 | `updateMappings()` lambat pada 12k SKU | `CatalogSyncService` | Tinggi |
| B7 | `FraudMonitor::scan()` penuh tiap menit | `FraudMonitor` | Sedang |
| B8 | Flash "status diperbarui otomatis" tanpa polling | `member/history.blade.php` | Rendah |

Sudah diperbaiki sejak audit dan terverifikasi: TrustProxies (PR #18), hapus akun berhistori (PR #18), validasi tujuan/zona per produk, `needs_zone` tidak lagi khusus MLBB, label `member-status` berbahasa Indonesia, `Transaction::$hidden`/`$casts`, lowercase email reset, blokir email disposable di profil, uji izin berkas Windows (PR #17), tautan bayar ulang deposit (PR #19).

---

## 11. Backlog fitur yang harus ditambahkan

### P0: penghambat rilis

| ID | Judul | Masalah | Kriteria penerimaan | Dependensi | Modul |
| --- | --- | --- | --- | --- | --- |
| F-01 | Notifikasi admin Telegram untuk alert critical, saldo pemasok rendah, transaksi tertahan | Alert hanya terlihat bila admin membuka panel | Alert `critical` terkirim ke Telegram dalam 1 menit; saldo < ambang memicu pesan; tes dengan kanal tiruan | Token bot Telegram | Monitoring |
| F-02 | Optimasi `CatalogSyncService` dan `FraudMonitor` | Transaksi panjang dan scan penuh tiap menit | Waktu sinkron turun signifikan pada dataset besar; scan ledger dipisah dari scan keamanan dan berselang | Indeks DB | Katalog, Monitoring |
| F-03 | Cek status tagihan TriPay + preview biaya deposit | Deposit tertahan saat timeout | Admin bisa cek status; biaya tampil sebelum checkout; tes callback tetap idempoten | Akun TriPay | Deposit |

### P1: penting

| ID | Judul | Masalah | Kriteria penerimaan | Dependensi | Modul |
| --- | --- | --- | --- | --- | --- |
| F-04 | Cek nickname produksi + tombol di `/beli` | Reseller salah ketik ID | Cache + rate limit; tes numerik dan alfanumerik; error jelas | Vendor cek ID | Transaksi |
| F-05 | Polling status `/riwayat` + halaman detail transaksi | Riwayat statis | Polling berhenti saat tidak ada pending; detail menampilkan `trx_id`, pesan, SN, refund; tes ownership | — | Panel reseller |
| F-06 | Revoke API key + tombol salin | Kunci bocor tak bisa dicabut | Revoke langsung membuat kunci lama 401 kode `13`; tes ownership | — | API reseller |
| F-07 | Kirim ulang webhook manual | Debug lambat | Hanya untuk status final; tidak mengubah klaim yang teruji; tes | WebhookService | Webhook |
| F-08 | KPI omzet/modal/laba + grafik tren admin | Profitabilitas tidak terlihat | Angka akurat tanpa transaksi sandbox; grafik patuh CSP; tes | Indeks `(mode, created_at)` | Admin |
| F-09 | Bulk markup/status produk + filter kategori | Edit manual tak realistis | Bulk nominal dan persen dengan audit; tidak ada produk aktif di bawah modal+margin; tes | AdminCatalog | Produk |
| F-10 | Perluasan kanal deposit TriPay | Pilihan terbatas | Kanal baru dari akun merchant; callback dan fee teruji | Akun TriPay | Deposit |
| F-11 | Dokumentasi API lengkap + OpenAPI | Integrasi lambat | Tabel kode error, contoh JSON semua endpoint, retry webhook, cURL/Node/Python, OpenAPI 3 | — | Developer |
| F-12 | Retensi log otomatis | DB membengkak | Command pruning terjadwal dengan batas retensi dari pengaturan; tes | — | Operasional |
| F-13 | Filter tanggal + sandbox + ekspor CSV admin | Audit lambat | Filter rentang tanggal; sandbox muncul; CSV anti formula injection | — | Admin |

### P2: peningkatan

| ID | Judul | Masalah | Kriteria penerimaan | Modul |
| --- | --- | --- | --- | --- |
| F-14 | Modal konfirmasi beli | Debit tak sengaja | Ringkasan produk, tujuan, harga sebelum konfirmasi | Transaksi |
| F-15 | Detail produk (deskripsi, estimasi, catatan cut-off) | Info kurang | Halaman detail dari data produk | Katalog |
| F-16 | Arsip produk | Katalog kotor | Soft delete dengan audit; transaksi lama tetap terbaca | Produk |
| F-17 | Tambah/edit member + metadata API key | Onboarding manual | Form dengan audit dan tanpa bypass rahasia | Admin |
| F-18 | Pengumuman dinamis admin ke reseller | Info manual | CRUD pengumuman; tampil di dashboard | Admin |
| F-19 | Halaman error kustom | Tampilan tidak konsisten | 403/404/419/429/500/503 berbahasa Indonesia | UI |
| F-20 | Skor seller otomatis dan reorder | Kurasi manual berat | Skor dari success rate, waktu, harga; riwayat perubahan bisa dikembalikan | Katalog |
| F-21 | Pengaturan sistem (identitas, logo, metode bayar, maintenance) | Terkunci di kode | Halaman admin dengan audit | Admin |
| F-22 | 2FA TOTP + notifikasi perangkat baru | Akun rentan | Aktif/nonaktif dengan kode pemulihan; tes | Akun |
| F-23 | Kelola WhatsApp di profil | Kontak tak bisa diubah | Tampil dan bisa diubah dengan validasi | Akun |
| F-24 | Kuota invoice deposit aktif | Spam invoice | Batas konfigurabel per user | Deposit |
| F-25 | `balance_after` dengan `lockForUpdate()` | Snapshot basi | Tes konkurensi membuktikan nilai benar | Wallet |
| F-26 | Pemisahan aktivasi deposit dari order | Deposit terkunci | Flag sendiri dengan tes | Deposit |

### P3: jangka panjang

| ID | Judul | Catatan |
| --- | --- | --- |
| F-27 | Tier/level member dan harga bertingkat | Manfaatkan `product_prices.tier` |
| F-28 | Pascabayar (inquiry/pay tagihan) | Modul baru, kolom tagihan |
| F-29 | Multi-provider | Tabel provider dan konfigurasi admin |
| F-30 | Deposit manual transfer bank | Kode unik dan verifikasi admin |
| F-31 | SEO lanjutan (sitemap, OG, schema.org, katalog publik) | Konten masuk |
| F-32 | Aplikasi mobile | Di luar cakupan versi berjalan |
| F-33 | Penarikan saldo | Butuh aturan bisnis baru |

---

## 12. Milestone dan urutan pengerjaan

| Milestone | Isi | Definisi selesai |
| --- | --- | --- |
| M1: Fondasi (selesai) | Auth, wallet atomik, engine transaksi, webhook aman, katalog sync, hardening keamanan (PR #18) | CI hijau, tes aturan bisnis lulus |
| M2: Operasional admin (selesai) | Monitoring, audit, anti-fraud, rekonsiliasi dasar | Admin bisa melihat dan meninjau |
| M3: Kesiapan produksi | F-01, F-02, F-03, F-12 (P0) | Alert berjalan, performa sinkron aman, deposit bisa di-cek ulang |
| M4: Pengalaman reseller | F-04, F-05, F-06, F-07 | Cek ID, status live, revoke kunci, resend webhook |
| M5: Skala katalog dan bisnis | F-08, F-09, F-10, F-13 | Admin bisa mengelola ribuan SKU dan melihat laba |
| M6: Developer dan publik | F-11, F-15, F-19, F-21 | Docs lengkap, produk jelas, UI rapi |
| M7: Akun dan keamanan | F-22, F-23, F-24, F-25, F-26 | 2FA, profil lengkap, wallet lebih ketat |
| M8: Ekspansi | F-20, F-27, F-28, F-29, F-30 | Tier, pascabayar, multi-provider, deposit manual |

Setiap PR wajib menyertakan feature test dan tidak boleh melanggar bagian 5.

---

## 13. Keputusan yang masih terbuka untuk pemilik

1. Vendor/API cek nickname game mana yang dipakai (online resmi atau agregator), termasuk biaya per panggilan?
2. Kanal deposit tambahan mana yang dibutuhkan dulu: e-wallet, VA bank lain, retail, atau transfer manual?
3. Kapan tier harga reseller diaktifkan, dan bagaimana aturan levelnya?
4. Apakah aplikasi mobile dibutuhkan, atau panel responsif cukup?
5. Ambang saldo pemasok dan kanal alert mana yang dipakai (Telegram, email, WhatsApp)?
6. Kebijakan penarikan saldo: diizinkan atau tidak?
7. Target skala (jumlah transaksi per hari) untuk menentukan prioritas indeks dan kapasitas?
8. Metode pembayaran pascabayar bila F-28 dikerjakan?

---

## 14. Lampiran

### 14.1 Fitur acuan kelas reseller/VIPayment terhadap SakuStok

| Fitur acuan | SakuStok |
| --- | --- |
| Halaman publik (hero, langkah, keunggulan, FAQ, testimoni, produk, kontak) | Ada |
| Daftar reseller gratis lalu login | Ada |
| Deposit bank/e-money/QRIS dengan minimal dan riwayat | Sebagian (QRIS, 2 VA) |
| Transaksi dengan form tujuan (HP/ID game + zona) | Ada |
| Status dan riwayat transaksi | Sebagian (tanpa polling/detail) |
| API terdokumentasi | Sebagian |
| Halaman S&K, kontak, daftar produk | Ada |
| Cek nickname game | Sebagian (sandbox) |
| Aplikasi mobile | Belum (di luar cakupan) |
| Tier harga reseller | Belum |

### 14.2 Ringkasan cakupan tes saat ini

18 file Feature test dan 3 file Unit test (`tests/Feature`, `tests/Unit`), termasuk tes aturan bisnis (`H2hTest`), konkurensi pemasok (`SupplierRaceTest`, `DigiflazzBoundaryTest`, `DigiflazzSendLockTest`), webhook paralel (`WebhookRaceTest`, `RaceIsolationTest`), keamanan (`SecurityHardeningTest`, `MilestoneOneSecurityTest`), katalog (`CatalogSyncTest`, `MilestoneTwoCatalogAndOrderTest`), admin dan monitoring. Suite lokal di Windows: seluruh tes lulus setelah PR #17 (lihat riwayat uji terakhir).

Gambaran jumlah tes dan asersi selalu berubah seiring PR baru; angka terkini ada di log CI GitHub Actions.

### 14.3 Rencana tindak lanjut

1. PR untuk P0 (F-01, F-02, F-03, F-12) secara terpisah per fitur.
2. Lanjut P1 sesuai Milestone M4 dan M5.
3. Tinjau dokumen ini setiap akhir milestone; perbarui status Ada/Sebagian/Belum.
