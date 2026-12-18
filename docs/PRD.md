# PRD SakuStok: Platform H2H Produk Digital

Versi 1.0, 18 Desember 2026.
Sumber: Proposal SakuStok v1.0 (16 Desember 2026), disusun ulang untuk agent pengembang.

## 1. Ringkasan produk

SakuStok adalah platform pemasok produk digital dengan model host-to-host (H2H). Member mendaftar, mengisi saldo deposit, lalu membeli top-up game, voucher, pulsa, dan PPOB melalui panel web atau API. Stok diambil dari Digiflazz, tetapi katalog sudah dikurasi sehingga setiap produk terhubung ke seller terbaik. Member tidak perlu menambah produk atau memilih seller sendiri.

Nilai jual: satu SKU, satu harga, dan satu format respons untuk setiap produk, apa pun seller di belakangnya. Seller cadangan dipakai otomatis saat seller utama gagal.

### Tujuan

1. Platform H2H tertutup. Panel dan API memakai satu akun, satu saldo, dan satu engine transaksi.
2. Setiap transaksi berakhir dengan status final yang jelas. Transaksi gagal otomatis direfund ke saldo.
3. Identitas pemasok tersembunyi. Kode produk, format respons, dan pesan galat sepenuhnya milik platform.
4. Dokumentasi API, sandbox, dan log request cukup lengkap agar developer bisa integrasi tanpa CS.

### Batasan versi pertama (jangan dibangun)

- Tidak ada toko publik atau pembelian tanpa akun.
- Belum ada level member dan harga bertingkat. Struktur data tetap disiapkan (kolom tier).
- Pembayaran hanya lewat saldo deposit, tanpa pembayaran per transaksi.
- Belum ada penarikan saldo ke rekening.
- Belum ada aplikasi mobile. Panel responsif di peramban.

## 2. Pengguna

| Segmen              | Cara memakai                   | Kebutuhan utama                           |
| ------------------- | ------------------------------ | ----------------------------------------- |
| Reseller manual     | Beli satu per satu lewat panel | Proses cepat, cek nickname, riwayat jelas |
| Pemilik toko online | API H2H dan webhook            | Ketersediaan tinggi, status akurat        |
| Developer           | API, sandbox, dokumentasi      | Dokumentasi rapi, sandbox, log request    |
| Admin internal      | Panel admin                    | Produk, seller, harga, member, refund     |

## 3. Alur layanan

1. **Pendaftaran.** Isi data, setujui S&K, verifikasi email (OTP WA menyusul).
2. **Deposit.** Pilih nominal dan metode. Setelah callback TriPay terverifikasi, saldo bertambah dan mutasi tercatat.
3. **Pembelian.** Pilih produk dan isi tujuan lewat panel atau API. Saldo dipotong, transaksi tercatat `pending`, respons kurang dari 300 ms.
4. **Pemrosesan.** Worker mengirim transaksi ke seller terkurasi di Digiflazz dan menunggu status final.
5. **Penyelesaian.** Status final tampil di panel dan dikirim lewat webhook. Gagal berarti refund otomatis.

## 4. Lingkup MVP per modul

| Modul           | Cakupan versi pertama                                                                                        |
| --------------- | ------------------------------------------------------------------------------------------------------------ |
| Akun            | Daftar, verifikasi email, login, reset sandi, 2FA TOTP opsional, rate limit login, notifikasi perangkat baru |
| Deposit         | TriPay (QRIS, VA, e-wallet), riwayat deposit, minimal deposit diatur admin                                   |
| Transaksi panel | Pilih produk, isi tujuan, cek nickname, beli, riwayat, cek status, ekspor CSV                                |
| API H2H         | Cek saldo, daftar harga, cek ID, transaksi, cek status, webhook                                              |
| Developer       | API key, IP whitelist, URL webhook, log request, sandbox, dokumentasi                                        |
| Engine          | Antrean, router seller, failover, poller, refund otomatis                                                    |
| Kurasi seller   | Sinkron daftar harga Digiflazz, skor seller, seller cadangan, pembaruan urutan berkala                       |
| Admin           | Produk, mapping seller, harga, member, transaksi, refund manual, rekonsiliasi, audit log                     |
| Harga           | Satu harga untuk semua member, dihitung ulang otomatis dari harga modal plus margin                          |
| Publik (SEO)    | Landing, katalog tanpa harga, dokumentasi API publik                                                         |

## 5. Aturan bisnis kritis (wajib, jangan dilanggar)

Bagian ini paling penting. Kesalahan di sini langsung menyebabkan rugi uang.

1. **Saldo atomik.** Potong saldo dengan satu query bersyarat, lalu insert mutasi dalam DB transaction yang sama:
   `UPDATE balances SET amount = amount - :price WHERE user_id = :id AND amount >= :price`.
   Jika affected rows = 0, saldo tidak cukup. Dilarang pola baca saldo, cek di PHP, lalu tulis.
2. **Mutasi adalah sumber kebenaran.** Setiap perubahan saldo wajib punya baris `balance_mutations` (dengan `balance_after`). Kolom `balances.amount` hanya cache yang bisa dihitung ulang dari mutasi.
3. **Idempotency.** Unique index `(user_id, ref_id)` di `transactions`. Request ulang dengan ref_id sama mengembalikan transaksi yang sudah ada, tidak membuat transaksi baru dan tidak memotong saldo lagi.
4. **State machine ketat.** Status hanya `pending -> success` atau `pending -> failed`. Update dari status final ditolak, dicatat, dan ditandai untuk review manual. Gunakan update bersyarat `WHERE status = 'pending'`.
5. **Timeout bukan gagal.** Jika Digiflazz timeout, error jaringan, atau status tidak jelas, transaksi tetap `pending` dan dicek poller. Failover ke seller lain hanya boleh jika Digiflazz jelas menyatakan gagal.
6. **Refund otomatis.** Transaksi `failed` menghasilkan mutasi `refund` dalam DB transaction yang sama dengan perubahan status. Refund hanya sekali per transaksi.
7. **Normalisasi respons.** Respons Digiflazz tidak pernah diteruskan mentah. Buang kontak dan identitas seller (field Telegram, WhatsApp, nama seller). Pesan galat diganti kode milik platform. Respons asli hanya disimpan di `transaction_attempts` untuk admin.
8. **Callback idempotent.** Callback TriPay dan Digiflazz wajib diverifikasi signature-nya dan aman jika datang dua kali.
9. **Deposit kedaluwarsa.** Deposit `unpaid` yang lewat `expired_at` menjadi `expired`. Callback telat untuk deposit expired tidak menambah saldo otomatis, ditandai untuk review.
10. **Koreksi saldo manual** wajib disertai alasan dan tercatat di `audit_logs`.

## 6. Kebutuhan fungsional

### Akun

- FR-01 Pendaftaran wajib diverifikasi email (atau OTP WA) sebelum bisa deposit.
- FR-02 Percobaan login dibatasi. Login dari perangkat baru memicu notifikasi.
- FR-03 2FA TOTP opsional.
- FR-04 Admin bisa membekukan akun. Akun beku tidak bisa transaksi maupun memanggil API.

### Saldo dan deposit

- FR-10 Setiap perubahan saldo punya baris mutasi dalam DB transaction yang sama.
- FR-11 Pemotongan saldo atomik dengan syarat saldo cukup.
- FR-12 Callback deposit diverifikasi signature dan tahan callback ganda.
- FR-13 Minimal deposit diatur admin.
- FR-14 Koreksi saldo manual wajib alasan dan masuk audit log.

### Transaksi

- FR-20 Status hanya pending ke success atau failed. Perubahan dari status final ditolak dan ditandai.
- FR-21 Transaksi gagal otomatis menghasilkan mutasi refund.
- FR-22 Kombinasi member dan ref_id unik. Request ulang mengembalikan transaksi yang sama.
- FR-23 Cek nickname game tersedia langsung (sinkron) dengan cache.
- FR-24 Riwayat transaksi bisa difilter dan diekspor CSV.

### Produk, harga, engine

- FR-30 Produk memakai SKU internal yang dipetakan ke beberapa kode produk Digiflazz.
- FR-31 Harga jual disimpan per tier, dihitung dari harga modal plus margin.
- FR-32 Daftar harga Digiflazz disinkronkan terjadwal. Produk tanpa seller aktif otomatis nonaktif.
- FR-40 Router memilih seller berdasarkan prioritas, harga modal, dan status aktif.
- FR-41 Failover hanya pada gagal yang pasti. Timeout tetap pending.
- FR-42 Poller memeriksa transaksi pending berkala dan menandai yang terlalu lama (lebih dari 15 menit) untuk ditinjau.
- FR-43 Respons pemasok dinormalisasi. Respons asli hanya untuk admin.

### Kurasi seller

- FR-60 Setiap SKU dipetakan ke beberapa kode produk Digiflazz yang masing-masing terkunci ke satu seller. Pergantian seller dilakukan router platform, bukan dengan mengubah pengaturan di panel Digiflazz.
- FR-61 Agent kurasi memberi skor seller dari harga modal, success rate, waktu proses, dan rating.
- FR-62 Agent hanya memakai API resmi Digiflazz. Tidak ada scraping atau otomatisasi panel web (S&K Digiflazz pasal 2.11).
- FR-63 Setiap perubahan urutan seller tercatat dan bisa dikembalikan.
- FR-64 Admin bisa mengunci SKU dari perubahan otomatis dan memblokir seller tertentu.
- FR-65 Harga jual dihitung ulang otomatis dengan margin minimum agar tidak terjual rugi.
- FR-66 Kontak dan identitas seller tidak pernah diteruskan ke member.

### Admin

- FR-50 Dashboard operasional: transaksi per status, pending tertahan, saldo Digiflazz.
- FR-51 Rekonsiliasi harian: ledger dibandingkan mutasi saldo pemasok, selisih ditandai.
- FR-52 Semua aksi admin tercatat di audit log.

## 7. Spesifikasi API H2H

REST JSON, versi di path (`/api/v1`). Subdomain produksi: `api.sakustok.id`.

### Autentikasi

Header wajib:

- `X-API-Key`: API key member.
- `X-Timestamp`: Unix epoch detik. Ditolak jika selisih lebih dari 300 detik.
- `X-Signature`: `hex(HMAC_SHA256(secret, timestamp + "." + raw_body))`. Untuk GET, raw_body string kosong.

Mode `production` hanya menerima IP yang terdaftar di whitelist. Mode `sandbox` memakai key terpisah, tidak memotong saldo sungguhan, dan punya produk uji yang menghasilkan sukses, gagal, atau pending sesuai SKU uji. Rate limit per API key dan per IP. Semua request dan respons dicatat di `api_logs` (tanpa secret).

### Endpoint

| Metode | Endpoint                        | Fungsi                              |
| ------ | ------------------------------- | ----------------------------------- |
| GET    | `/api/v1/balance`               | Cek saldo                           |
| GET    | `/api/v1/products`              | Daftar harga dan status produk      |
| POST   | `/api/v1/check-id`              | Cek nickname atau ID tujuan game    |
| POST   | `/api/v1/transactions`          | Buat transaksi dengan `ref_id` unik |
| GET    | `/api/v1/transactions/{ref_id}` | Cek status transaksi                |

Contoh request transaksi:

```json
{ "ref_id": "INV-0001", "sku": "ML86", "destination": "12345678", "zone": "1234" }
```

Contoh respons:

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

| Status  | Arti                  | Saldo                 |
| ------- | --------------------- | --------------------- |
| pending | Sedang diproses       | Sudah terpotong       |
| success | Berhasil, SN tersedia | Tetap terpotong       |
| failed  | Gagal dengan alasan   | Dikembalikan otomatis |

### Kode respons platform (usulan awal)

| Kode | Arti                                                     |
| ---- | -------------------------------------------------------- |
| 00   | Berhasil diterima atau sukses                            |
| 10   | Signature tidak valid                                    |
| 11   | Timestamp kedaluwarsa                                    |
| 12   | IP tidak terdaftar                                       |
| 13   | API key tidak valid atau akun dibekukan                  |
| 20   | Saldo tidak cukup                                        |
| 21   | Produk tidak ditemukan                                   |
| 22   | Produk sedang gangguan                                   |
| 23   | Tujuan tidak valid                                       |
| 24   | ref_id sudah dipakai dengan data berbeda                 |
| 30   | Transaksi gagal dari pemasok (pesan sudah dinormalisasi) |
| 99   | Kesalahan sistem, cek status dengan ref_id yang sama     |

### Webhook ke member

- Dikirim saat status final ke `webhook_url` member.
- Header `X-SakuStok-Signature: hex(HMAC_SHA256(secret, raw_body))` dan `X-SakuStok-Event: transaction.updated`.
- Retry dengan exponential backoff sampai member membalas HTTP 2xx (misalnya 1, 5, 15, 60 menit, lalu 6 jam, maksimal 8 percobaan).
- Semua percobaan tercatat di `webhook_deliveries`, tampil di panel member, dan bisa dikirim ulang manual.
- Percobaan pertama paling lambat 5 detik setelah status final.

## 8. Integrasi Digiflazz

Verifikasi ulang detail berikut dengan dokumentasi resmi: https://developer.my.digiflazz.com

- Base URL `https://api.digiflazz.com/v1`.
- `POST /cek-saldo`, sign `md5(username + apikey + "depo")`.
- `POST /price-list`, sign `md5(username + apikey + "pricelist")`, body `cmd: prepaid` atau `pasca`.
- `POST /transaction`, sign `md5(username + apikey + ref_id)`. Field: `buyer_sku_code`, `customer_no`, `ref_id`, `testing` (true untuk mode uji).
- Cek status transaksi dengan memanggil `/transaction` lagi memakai `ref_id` yang sama.
- Callback webhook Digiflazz: verifikasi header `X-Hub-Signature` berisi `sha1=` + `HMAC_SHA1(secret, raw_body)`.
- `ref_id` ke Digiflazz dibuat per percobaan (per attempt), bukan ref_id member, supaya failover ke seller lain tidak bentrok.
- Kredensial Digiflazz disimpan terenkripsi atau di `.env`, tidak pernah di repository.
- Sediakan driver `mock` (`DIGIFLAZZ_DRIVER=mock`) untuk pengembangan lokal tanpa kredensial, dengan SKU uji yang menghasilkan sukses, gagal, pending, dan timeout.

## 9. Model data

| Tabel                | Fungsi                           | Kolom utama                                                                                                                                                                                              |
| -------------------- | -------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| users                | Akun member dan admin            | name, email, phone, role (member, admin), status (active, frozen), two_factor_secret                                                                                                                     |
| api_credentials      | Kunci API                        | user_id, mode (production, sandbox), api_key, secret (encrypted), ip_whitelist (json), webhook_url, last_used_at                                                                                         |
| balances             | Saldo terkini (cache)            | user_id (unique), amount (bigint, rupiah)                                                                                                                                                                |
| balance_mutations    | Jejak saldo                      | user_id, type (deposit, purchase, refund, adjustment), amount (signed), balance_after, reference_type, reference_id, note                                                                                |
| deposits             | Invoice deposit                  | user_id, amount, fee, method, gateway_ref, status (unpaid, paid, expired, failed), paid_at, expired_at                                                                                                   |
| categories           | Kategori produk                  | name, slug, type (game, pulsa, data, voucher, ppob)                                                                                                                                                      |
| products             | SKU internal                     | sku (unique), name, brand, category_id, status (active, inactive, disturbed), locked, needs_zone                                                                                                         |
| product_prices       | Harga jual per tier              | product_id, tier (default `public`), price, min_margin                                                                                                                                                   |
| supplier_products    | SKU ke kode Digiflazz per seller | product_id, supplier (digiflazz), buyer_sku_code, seller_name, cost, priority, is_active, is_blocked                                                                                                     |
| seller_scores        | Skor seller                      | supplier_product_id, success_rate, avg_final_seconds, rating, scored_at                                                                                                                                  |
| seller_order_logs    | Riwayat perubahan urutan seller  | product_id, before (json), after (json), actor                                                                                                                                                           |
| transactions         | Transaksi member                 | trx_id (unique), user_id, ref_id, product_id, destination, zone, price, cost, status, sn, message, channel (panel, api), mode, supplier_product_id, needs_review, finalized_at. Unique (user_id, ref_id) |
| transaction_attempts | Percobaan ke pemasok             | transaction_id, supplier_product_id, supplier_ref_id, request (json), raw_response (json), result                                                                                                        |
| webhook_deliveries   | Log webhook                      | transaction_id, url, attempt, http_status, response_body, next_retry_at, delivered_at                                                                                                                    |
| api_logs             | Log request API                  | user_id, method, path, ip, status_code, request (json), response (json), duration_ms                                                                                                                     |
| audit_logs           | Jejak aksi admin                 | actor_id, action, subject_type, subject_id, before (json), after (json), ip. Tidak bisa diubah atau dihapus dari panel                                                                                   |
| settings             | Konfigurasi                      | key, value (misalnya min_deposit, default_margin)                                                                                                                                                        |

Semua nominal uang disimpan sebagai integer rupiah (bigint), bukan float.

## 10. Antrean dan job

| Antrean      | Job                                                                                                   |
| ------------ | ----------------------------------------------------------------------------------------------------- |
| transactions | ProcessTransaction: pilih seller, kirim ke Digiflazz, simpan attempt, failover hanya jika gagal pasti |
| callbacks    | HandleDigiflazzCallback, HandleTripayCallback                                                         |
| poller       | PollPendingTransactions (terjadwal tiap menit), tandai pending lebih dari 15 menit                    |
| webhooks     | DispatchMemberWebhook dengan backoff                                                                  |
| sync         | SyncDigiflazzPricelist (terjadwal), hitung ulang harga jual, nonaktifkan produk tanpa seller aktif    |
| curation     | ScoreSellers dan ReorderSellers (terjadwal)                                                           |

## 11. Halaman

### Publik (SEO, dirender di server)

`/` beranda, `/api-h2h`, `/reseller`, `/produk/{kategori}`, `/produk/{brand}` (katalog tanpa harga), `/docs` dokumentasi API, `/login`, `/register`. Meta title, description, canonical, Open Graph, schema.org, sitemap otomatis.

### Panel member (wajib login)

Dashboard (saldo, ringkasan hari ini), Order produk, Riwayat transaksi dan cek status (filter, ekspor CSV), Deposit dan riwayat deposit, Mutasi saldo, Pricelist (unduh CSV), Pengaturan API (key production dan sandbox, regenerate secret, IP whitelist, webhook URL, log request, log webhook dan kirim ulang), Keamanan akun (2FA, sesi aktif), Dokumentasi API.

### Panel admin (role admin)

Dashboard operasional, Member (detail, bekukan, koreksi saldo dengan alasan), Produk dan kategori, Mapping seller per SKU (urutan, kunci, blokir), Harga dan margin, Deposit, Transaksi (detail attempt dan respons asli, refund manual, tandai review), Rekonsiliasi, Pengaturan, Audit log.

## 12. Standar non-fungsional

| Aspek                      | Target                                                       |
| -------------------------- | ------------------------------------------------------------ |
| Respons API transaksi      | p95 di bawah 300 ms (jawaban pending)                        |
| Cek saldo dan daftar harga | p95 di bawah 150 ms                                          |
| Ketersediaan API           | 99,5% per bulan                                              |
| Kapasitas awal             | Minimal 50 transaksi per detik saat jam sibuk                |
| Integritas saldo           | Selisih ledger dan saldo nol pada rekonsiliasi harian        |
| Webhook                    | Percobaan pertama paling lambat 5 detik setelah status final |
| Backup                     | Harian, uji pemulihan berkala                                |

### Keamanan

- API secret, kredensial pemasok, dan token disimpan terenkripsi (`encrypted` cast).
- Rate limit per API key dan per IP, proteksi brute force login.
- Validasi dan otorisasi ketat (policy per resource, member hanya melihat datanya sendiri).
- Header server dan nama pemasok tidak terekspos.
- Audit log append-only.
- VAPT sebelum rilis publik.

## 13. Indikator keberhasilan

Success rate per hari dan per seller, median dan p95 waktu sampai final, jumlah pending lebih dari 15 menit, selisih rekonsiliasi (target nol), webhook sukses di percobaan pertama, tiket CS per 1.000 transaksi, member aktif 30 hari, margin kotor per produk dan seller.

## 14. Urutan pengerjaan yang disarankan

1. Skema database, model, seeder (admin, member contoh, kategori, produk contoh dengan driver mock).
2. WalletService (debit, credit, refund atomik) beserta test race condition dan idempotency.
3. TransactionService, state machine, ProcessTransaction, driver Digiflazz `mock` dan `live`, router dan failover, poller.
4. API H2H: middleware signature, timestamp, IP whitelist, rate limit, log. Endpoint dan kode respons.
5. Webhook member dengan backoff dan log.
6. Panel member.
7. Panel admin.
8. Deposit TriPay (sandbox) dan callback.
9. Sinkron pricelist, skor seller, rekonsiliasi.
10. Halaman publik, SEO, dokumentasi API.

Setiap langkah wajib disertai feature test (PHPUnit). Aturan di bagian 5 wajib punya test khusus.
