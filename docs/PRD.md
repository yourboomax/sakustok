# PRD SakuStok: Platform H2H Produk Digital

[Beranda](../README.md) · [Diagram dan ERD](DIAGRAM.md)

> **Catatan retrospektif.** Ringkasan berikut disusun dari produk yang sudah dibangun. Spesifikasi asli tetap di bawah. “Sudah ada” berarti ada implementasi di repositori, bukan pengesahan transaksi nyata.

**Masalah dan tujuan.** Reseller perlu menerima hasil yang konsisten ketika permintaan terputus. Dari panel atau API, pilih produk, kirim referensi dan tujuan, lalu cocokkan hasil dengan mutasi saldo. Lihat bagian 3 untuk alur lengkap dan bagian 5 untuk aturan bisnis.

| Kebutuhan | Status | Rujukan |
| --- | --- | --- |
| Mencari produk dan menyimpan favorit | Sudah ada | [Tes panel](../tests/Feature/ResellerTest.php) |
| Membuat dan melacak deposit | Sudah ada | [Deposit](deposit.md) |
| Mencegah debit ganda untuk referensi yang sama | Sudah ada | [Tes H2H](../tests/Feature/H2hTest.php) |
| Memeriksa hasil dan pengiriman webhook | Sudah ada | [Monitor webhook](../tests/Feature/WebhookMonitorTest.php) |
| Menarik saldo ke rekening | Belum ada | Batasan versi pertama, bagian 1 |

- **Konsistensi:** [pemroses](../app/Services/TransactionProcessor.php) memeriksa transaksi yang belum pasti. [Layanan saldo](../app/Services/WalletService.php) mencatat pengembalian setelah kegagalan final.
- **Pemisahan akun:** [riwayat transaksi](../tests/Feature/MemberOrderTrackingTest.php) hanya dapat diperiksa pemiliknya.

---

Versi 1.0, 18 Desember 2026. Aturan level, Premium dan deposit diperbarui pada 27 Desember 2026, sumber produk pada 28 Desember 2026.
Lihat [alur H2H bersama Omnisaku](h2h-omnisaku.md) untuk pemisahan akun kerjasama, margin, dan akses member.
Sumber: Proposal SakuStok v1.0 (16 Desember 2026), disusun ulang untuk agent pengembang.

## 1. Ringkasan produk

SakuStok adalah platform pemasok produk digital dengan model host-to-host (H2H). Member mendaftar, mengisi saldo deposit, lalu membeli top-up game, voucher, pulsa, PPOB, produk digital, dan layanan sosial media melalui panel web atau API. Semua produk diambil dari Omnisaku pada harga modal, tanpa margin antaraplikasi, dan harga jualnya diatur di panel SakuStok. Akun Digiflazz hanya menyediakan satu tujuan webhook dan tujuan itu dipakai Omnisaku, jadi SakuStok tidak mengirim pesanan baru ke sana. Member tidak perlu menambah produk atau memilih seller sendiri.

Setiap produk punya satu SKU, satu harga untuk level dan kanal yang dipilih, serta satu format respons terlepas dari seller di belakangnya. Jalur Digiflazz dan VIP Payment tetap ada di kode sebagai pilihan konfigurasi. Aturan yang menyebut keduanya berlaku bila jalur itu dipakai.

### Tujuan

1. Platform H2H tertutup. Panel dan API memakai satu akun, satu saldo, dan satu engine transaksi.
2. Setiap transaksi berakhir dengan status final yang jelas. Transaksi gagal otomatis direfund ke saldo.
3. Identitas pemasok tersembunyi. Kode produk, format respons, dan pesan galat sepenuhnya milik platform.
4. Dokumentasi API, sandbox, dan log request cukup lengkap agar developer bisa integrasi tanpa CS.

### Batasan versi pertama (jangan dibangun)

- Tidak ada toko publik atau pembelian tanpa akun.
- Member baru mulai di Basic. Satu pesanan API produksi yang sukses membuka Spesial untuk pesanan API berikutnya.
- Pembayaran hanya lewat saldo deposit, tanpa pembayaran per transaksi.
- Belum ada penarikan saldo ke rekening.
- Belum ada aplikasi mobile. Panel responsif di peramban.

## 2. Pengguna

| Segmen              | Cara memakai                   | Kebutuhan utama                            |
| ------------------- | ------------------------------ | ------------------------------------------ |
| Pembeli pribadi     | Beli lewat web dengan akun     | Rincian paket dan format tujuan yang jelas |
| Reseller manual     | Beli satu per satu lewat panel | Proses cepat, cek nickname, riwayat jelas  |
| Pemilik toko online | API H2H dan webhook            | Ketersediaan tinggi, status akurat         |
| Developer           | API, sandbox, dokumentasi      | Dokumentasi rapi, sandbox, log request     |
| Admin internal      | Panel admin                    | Produk, seller, harga, member, refund      |

## 3. Alur layanan

1. **Pendaftaran.** Isi data, setujui S&K, verifikasi email (OTP WA menyusul).
2. **Deposit.** Pilih nominal dan metode, periksa total bayar dan saldo bersih, lalu setujui ketentuan. Saldo bertambah bersama mutasi setelah pembayaran terverifikasi.
3. **Pembelian.** Pilih produk dan isi tujuan lewat panel atau API. Saldo dipotong, transaksi tercatat `pending`, respons kurang dari 300 ms.
4. **Pemrosesan.** Worker mengirim transaksi ke pemasok dan menunggu status final.
5. **Penyelesaian.** Status final tampil di panel dan dikirim lewat webhook. Gagal berarti refund otomatis.

## 4. Lingkup MVP per modul

| Modul           | Cakupan versi pertama                                                                                        |
| --------------- | ------------------------------------------------------------------------------------------------------------ |
| Akun            | Daftar, verifikasi email, login, reset sandi, 2FA TOTP opsional, rate limit login, notifikasi perangkat baru |
| Deposit         | TriPay (QRIS, VA), riwayat, voucher internal, minimum dan tarif diatur admin, metode manual terbatas         |
| Transaksi panel | Pilih produk, isi tujuan, cek nickname, beli, riwayat, cek status, ekspor CSV                                |
| API H2H         | Cek saldo, daftar harga, cek ID, transaksi, cek status, webhook                                              |
| Developer       | API key, IP whitelist, URL webhook, log request, sandbox, dokumentasi                                        |
| Engine          | Antrean, router seller, failover, poller, refund otomatis                                                    |
| Katalog pemasok | Sinkron harga modal, wilayah dan format tujuan, SKU otomatis untuk paket baru                                |
| Admin           | Produk, mapping seller, harga, member, transaksi, refund manual, rekonsiliasi, audit log                     |
| Harga           | Basic dan Spesial dihitung dari modal serta margin SakuStok yang bisa diatur per merek                       |
| Publik (SEO)    | Landing, katalog tanpa harga, dokumentasi API publik                                                         |

## 5. Aturan bisnis kritis (wajib, jangan dilanggar)

Bagian ini paling penting. Kesalahan di sini langsung menyebabkan rugi uang.

1. **Saldo atomik.** Potong saldo dengan satu query bersyarat, lalu insert mutasi dalam DB transaction yang sama:
   `UPDATE balances SET amount = amount - :price WHERE user_id = :id AND amount >= :price`.
   Jika affected rows = 0, saldo tidak cukup. Dilarang pola baca saldo, cek di PHP, lalu tulis.
2. **Mutasi adalah sumber kebenaran.** Setiap perubahan saldo wajib punya baris `balance_mutations` (dengan `balance_after`). Kolom `balances.amount` hanya cache yang bisa dihitung ulang dari mutasi.
3. **Idempotency.** Unique index `(user_id, ref_id)` di `transactions`. Request ulang dengan ref_id sama mengembalikan transaksi yang sudah ada, tidak membuat transaksi baru dan tidak memotong saldo lagi.
4. **State machine ketat.** Status hanya `pending -> success` atau `pending -> failed`. Update dari status final ditolak, dicatat, dan ditandai untuk review manual. Gunakan update bersyarat `WHERE status = 'pending'`.
5. **Timeout bukan gagal.** Jika pemasok timeout, error jaringan, atau status tidak jelas, transaksi tetap `pending` dan dicek poller. Failover ke seller atau pemasok lain hanya boleh jika pemasok sebelumnya jelas menyatakan gagal, dan hanya ke paket yang kesetaraannya sudah dinyatakan admin.
6. **Refund otomatis.** Transaksi `failed` menghasilkan mutasi `refund` dalam DB transaction yang sama dengan perubahan status. Refund hanya sekali per transaksi.
7. **Normalisasi respons.** Respons pemasok tidak pernah diteruskan mentah. Buang kontak dan identitas seller maupun pemasok (field Telegram, WhatsApp, nama seller). Pesan galat diganti kode milik platform. Respons asli hanya disimpan di `transaction_attempts` untuk admin.
8. **Callback idempotent.** Callback TriPay dan Digiflazz wajib diverifikasi signature-nya dan aman jika datang dua kali.
9. **Deposit kedaluwarsa.** Deposit `unpaid` yang mencapai `expired_at` menjadi `expired`. Pengecualian hanya untuk bukti Binance yang sudah masuk sebelum tenggat dan menunggu keputusan admin. Pembayaran telat ditandai untuk tinjauan tanpa kredit otomatis.
10. **Koreksi saldo manual** wajib disertai alasan dan tercatat di `audit_logs`.
11. **Level H2H.** Harga Basic berlaku di panel. Pesanan API produksi memakai level member saat saldo dipotong. Sukses API pertama menaikkan Basic ke Spesial. Order panel yang memotong saldo member Spesial memerlukan persetujuan dan mencabut level dalam transaksi basis data yang sama. Hanya admin dengan alasan tercatat dapat memulihkannya. Pengembalian saldo, pemrosesan ulang dan callback terlambat tidak memulihkan level.
12. **Harga H2H.** Admin mengatur persentase Basic dan Spesial untuk semua produk atau per merek. Tarif merek didahulukan. Harga jual adalah modal ditambah persentase, dibulatkan ke atas ke rupiah penuh, tanpa tambahan minimum. SKU yang belum punya persentase mempertahankan tambahan rupiah lamanya sampai admin menyimpan tarif. Tarif merek hanya bisa dihapus bila tarif semua produk sudah ada, dan merek yang berganti nama memakai persentase terakhirnya, supaya harga tidak jatuh ke modal. Harga Spesial maksimal sama dengan Basic. SKU yang dikunci memakai harga manual yang tidak boleh di bawah modal. Anggaran seller harus menjaga tarif ini.
13. **Akun pemasok bersama.** Bila jalurnya dipakai, akun Digiflazz dan VIP Payment dipakai bersama Omnisaku. Pisahkan saldo member, mutasi, identitas pesanan pemasok, dan harga kanal. Dalam mode bersama gunakan salinan katalog Omnisaku yang terverifikasi. Tolak pesanan baru bila katalog kedaluwarsa dan tetap proses penyelesaian pesanan lama.
14. **Konfirmasi deposit.** Rincian yang disetujui member mengikat metode, nominal, biaya, kode unik, lingkungan dan akun. Terapkan sekali dalam batas waktunya. Tolak perubahan atau pemakaian ulang. Saldo bersih dihitung dalam rupiah bulat dan tidak bisa ditarik tunai. Biaya merchant tidak dipotong lagi dari saldo member.
15. **Binance Pay manual.** Metode nonaktif secara bawaan. Hanya akun yang disetujui dapat memperoleh penawaran dari sumber kurs yang masih segar. Nominal USDT dikunci saat penerbitan. Bukti tepat waktu tetap memakai kuota dan belum menghasilkan saldo. Kredit memerlukan dua admin berbeda yang memeriksa riwayat penerima dan mencocokkan ID penerimaan. Satu bukti dan satu penerimaan hanya boleh dipakai sekali. Callback TriPay tidak memproses tagihan manual.
16. **Transfer dan voucher.** Izin Premium diberikan admin secara terpisah dari level harga. Pengirim wajib mengonfirmasi nominal dan downline langsung yang aktif serta terverifikasi, menggunakan PIN dan OTP bila 2FA aktif. Transfer mendebit dan mengkredit tepat sekali. Voucher mendebit saldo saat penerbitan dan hanya dapat ditukar oleh penerima dalam 24 jam. Pembatalan atau kedaluwarsa mengembalikan dana sekali. Penggunaan dan pengembalian dana saling meniadakan.
17. **Urutan pemasok.** Bila Omnisaku menjadi sumber utama, semua pesanan baru dikirim ke Omnisaku dan pemasok lama hanya menyelesaikan pesanan yang sudah ada. Bila Digiflazz sumber utamanya, Digiflazz selalu didahulukan, juga saat VIP Payment lebih murah. VIP Payment hanya dipakai bila tidak ada seller Digiflazz yang layak atau Digiflazz jelas menyatakan gagal. VIP tidak mengenali referensi SakuStok, jadi satu upaya dikirim paling banyak sekali dan sesudahnya hanya dibaca statusnya. Kode VIP yang berganti paket ditahan sampai admin mencocokkannya. Kode Omnisaku tidak pernah dipakai ulang untuk paket lain.
18. **Produk Omnisaku.** Modal Omnisaku dipakai apa adanya tanpa margin antaraplikasi. Harga jual diatur di panel SakuStok. Pesanan mengirim ulang wilayah dan versi isian persis seperti katalog, dengan modal sebagai batas harga. Pengembalian penuh ke member memerlukan penolakan kiriman pertama atau bukti bahwa Omnisaku sudah mengembalikan seluruh modal. Pengembalian sebagian mengikuti aturan 20. Kode token atau voucher yang menyusul sesudah sukses diteruskan sekali kepada pembeli. Data akun produk digital dibaca langsung saat pemilik membukanya dan tidak pernah masuk basis data, log, webhook, SN atau CSV.
19. **Paket yang belum pasti tidak dijual.** Paket Omnisaku dengan kategori atau format tujuan yang tidak dikenal, saldo e-money, serta paket Mobile Legends dan Magic Chess tanpa wilayah tidak menjadi produk. Satu baris yang melanggar kontrak membatalkan seluruh sinkronisasi, dan harga terakhir dipertahankan.
20. **Layanan per 1.000.** Harga jual dan modal masing-masing dihitung dari tarif per 1.000 dikali `quantity`, dibagi 1.000 dan dibulatkan ke atas ke rupiah penuh. `max_price` membatasi total. Periksa syarat SKU dan batas jumlah sebelum debit. Jumlah dan `extra_data` yang dinormalisasi ikut mengikat `ref_id`. Simpan isi tambahan terenkripsi, jangan tampilkan dalam respons, log, webhook, SN atau CSV. `partial` tanpa bukti modal kembali tidak menghasilkan kredit. Setelah pengembalian sebagian terverifikasi, status member `success` dan saldo bertambah sekali melalui `partial_refund`, sebesar pembulatan ke bawah dari harga bruto member × modal kembali / modal bruto. Jangan memakai jumlah yang belum terkirim. Kredit dan pencatatan pengembalian harus atomik. Bukti yang datang sesudah sukses tidak mengubah status akhir; kirim webhook lanjutan. Jangan gabungkan pengembalian sebagian dan penuh.

### Pengujian aturan bisnis

Gunakan kelas di `tests/Feature` berikut saat mengubah alur terkait. Jalankan pengujian konkurensi pada basis data InnoDB khusus pengujian yang boleh dihapus. SQLite melewati pengujian yang memerlukan penguncian baris.

| Aturan | Perilaku yang diperiksa                                               | Kelas pengujian utama                                                                                |
| ------ | --------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| 1–3    | Saldo, urutan mutasi dan pesanan dengan referensi sama                | `H2hTest`, `LedgerInspectionTest`, `WalletRaceTest`                                                  |
| 4–6    | Respons terlambat, pergantian seller dan pengembalian saldo satu kali | `SupplierRaceTest`, `DigiflazzBoundaryTest`, `TransactionConcurrencyTest`, `RefundAuthorizationTest` |
| 7–8    | Respons aman, validasi callback dan pemberitahuan berulang            | `H2hTest`, `SupplierRaceTest`, `TripayReconcileTest`, `TripayRaceTest`                               |
| 9–10   | Tenggat, kuota dan audit koreksi saldo                                | `DepositExpiryTest`, `DepositQuotaAndActivationTest`, `WalletRaceTest`, `LedgerInspectionTest`       |
| 11–13  | Level, harga dan pemisahan transaksi dengan akun Digiflazz bersama    | `H2hMemberLevelTest`, `AdminMarginTest`, `SharedCatalogExportTest`, `SharedDigiflazzAccountTest`     |
| 14     | Rincian biaya, konfirmasi dan pembaruan status deposit                | `DepositBreakdownTest`, `TripayRaceTest`, `MemberBrowserTest`                                        |
| 15     | Kurs, bukti pembayaran dan verifikasi ganda                           | `BinanceDepositTest`, `BinanceDepositRaceTest`, `MemberBrowserTest`                                  |
| 16     | Hak Premium, penerima dan pengembalian voucher                        | `MemberTransfersTest`, `WalletRaceTest`, `LedgerInspectionTest`                                      |
| 17     | Urutan pemasok, perpindahan dan kode yang berganti paket              | `VipSupplierTest`, `ProductMonitorTest`, `OmnisakuCatalogTest`                                       |
| 18–19  | Modal, wilayah, pesanan, pengembalian dana dan kerahasiaan data       | `OmnisakuCatalogTest`, `OmnisakuDigitalTest`, `ResellerApiTest`                                      |
| 20     | Tarif, jumlah, isian tambahan dan pengembalian sebagian satu kali     | `SocialOrderTest`, `ClientCatalogTest`, `ApiDocumentationTest`                                       |

## 6. Kebutuhan fungsional

### Akun

- FR-01 Pendaftaran wajib diverifikasi email (atau OTP WA) sebelum bisa deposit.
- FR-02 Percobaan login dibatasi. Login dari perangkat baru memicu notifikasi.
- Admin yang sudah masuk dengan 2FA dapat membuat akun admin langsung dengan nama, email, sandi baru dan konfirmasi sandi sendiri. Akun lama tidak dapat ditimpa. Kode yang sudah dikirim sebelum perubahan tetap bisa dipakai satu kali untuk mengatur sandi pertama sampai tenggat aslinya. Pengecualian login dengan sandi hanya berlaku untuk penerima yang ditentukan secara terpisah. Tindakan yang membutuhkan kode autentikator tetap terlindungi. Lihat [akses admin](akses-admin.md), `AdminAccountTest`, `AdminInvitationTest` dan `AdminPasswordLoginTest`.
- Dashboard admin dan member memperbarui notifikasi setiap lima detik ketika aktif. Email operasional mengikuti preferensi setiap admin. Kegagalan dan pengulangan notifikasi tidak boleh mengubah saldo, status pesanan, atau pemberian kredit. Lihat `AdminNotificationsTest`, `MemberInsightsTest` dan `TripayChannelsTest`.
- FR-03 2FA TOTP opsional bagi member. Pendaftaran admin mengikuti [kebijakan akses](akses-admin.md). Penundaan pemasangan tidak membebaskan akun yang sudah mengaktifkan 2FA dari verifikasi kode.
- FR-04 Admin bisa membekukan akun. Akun beku tidak bisa transaksi maupun memanggil API.

### Saldo dan deposit

- FR-10 Setiap perubahan saldo punya baris mutasi dalam DB transaction yang sama.
- FR-11 Pemotongan saldo atomik dengan syarat saldo cukup.
- FR-12 Callback deposit diverifikasi signature dan tahan callback ganda.
- FR-13 Minimal deposit diatur admin.
- FR-14 Koreksi saldo manual wajib alasan dan masuk audit log.
- FR-15 QRIS dan VA tampil di panel. Setelah callback terverifikasi, status dan saldo diperbarui otomatis. Tombol pemeriksaan hanya membaca status.
- FR-16 Ketentuan, total pembayaran, potongan dan saldo masuk ditampilkan sebelum konfirmasi. Lihat [panduan deposit](deposit.md).
  Simulasi untuk verifikasi merchant menggunakan callback dan tabel terpisah, tanpa perubahan saldo, mutasi, atau pesanan. Cakupan ada di `TripaySandboxTest`.
- FR-17 Untuk [Binance Pay terbatas](binance-pay.md), tampilkan USDT, kurs efektif, batas waktu, tujuan pembayaran dan status verifikasi.
- FR-18 Jurnal transfer dan voucher mengikat pengirim, penerima, permintaan dan nominal. Lihat [akses Premium](menu-reseller.md#hak-akses-premium).

### Transaksi

- FR-20 Status hanya pending ke success atau failed. Perubahan dari status final ditolak dan ditandai.
- FR-21 Transaksi gagal otomatis menghasilkan mutasi refund.
- FR-22 Kombinasi member dan ref_id unik. Request ulang mengembalikan transaksi yang sama.
- FR-23 Cek nickname game tersedia langsung (sinkron) dengan cache.
- FR-24 Riwayat transaksi bisa difilter dan diekspor CSV. Untuk layanan per 1.000, tampilkan jumlah pesanan, jumlah terkirim bila diketahui, dan dana kembali. Laporan pendapatan dan modal memperhitungkan pengembalian sebagian.

### Produk, harga, engine

- FR-30 Produk memakai SKU internal yang dipetakan ke satu atau beberapa kode produk pemasok.
- FR-31 Harga jual disimpan per tier, dihitung dari harga modal plus margin.
- FR-32 Katalog sumber utama disinkronkan terjadwal. Paket baru dari Omnisaku langsung mendapat SKU dengan margin bawaan. Produk tanpa seller aktif otomatis nonaktif. Pesanan baru ditutup bila katalog tidak diperbarui selama 45 menit.
- FR-33 Paket gim disimpan bersama wilayah akunnya. Panel, katalog, API dan CSV tidak mencampur wilayah. Paket Mobile Legends dan Magic Chess yang wilayahnya belum pasti tidak digabung dengan paket Indonesia. Pada gim lain, paket tanpa wilayah tampil sebagai Reguler.
- FR-34 Memilih layanan langsung menampilkan nominalnya. Filter berjalan saat pilihan berubah, tanpa tombol. Nominal yang sama hanya tampil sekali di halaman beli, yaitu SKU termurah yang dapat dipesan.
- FR-35 Setiap SKU memiliki rincian paket dan format tujuan, misalnya User ID + Zone ID untuk Mobile Legends. Nominal utama dan bonus ditampilkan untuk semua gim. Rincian yang tertulis pada SKU itu selalu didahulukan. Paket yang hanya menulis total memakai rincian paket setara dari Omnisaku, yaitu gim, wilayah, satuan dan total yang sama. Bonus yang belum diketahui tidak ditebak dan tidak ditulis sebagai nol. Paket bersyarat, berpengali, pass dan bundel tidak disatukan dengan nominal reguler, dan satuan berbeda tidak dijumlahkan. Katalog publik dan daftar harga menampilkan setiap SKU. Pilihan beli menyatukan nominal setara mengikuti FR-34, kecuali rincian bonusnya berbeda.
- FR-36 Layanan sosial media dikelompokkan menurut platform dan jenis. Jangan gabungkan layanan dengan nama serupa. Tampilkan tarif per 1.000, jumlah minimum dan maksimum, petunjuk isian, dan total sebelum konfirmasi pesanan. Baca katalog besar secara bertahap.
- FR-40 Router memilih seller berdasarkan urutan pemasok, prioritas, harga modal, dan status aktif.
- FR-41 Failover hanya pada gagal yang pasti. Timeout tetap pending.
- FR-42 Poller memeriksa transaksi pending berkala dan menandai yang terlalu lama (lebih dari 15 menit) untuk ditinjau. Produk digital yang sudah diterima Omnisaku ikut ditandai, tetapi tidak mengubah status layanan publik menjadi terganggu.
- FR-43 Respons pemasok dinormalisasi. Respons asli hanya untuk admin.

### Kurasi seller

- FR-60 Satu SKU berisi tepat satu paket Omnisaku. Pada jalur Digiflazz, setiap SKU dipetakan ke beberapa kode produk yang masing-masing terkunci ke satu seller. Pergantian seller dilakukan router platform, bukan dengan mengubah pengaturan di panel Digiflazz. Kode VIP Payment ditambahkan satu per satu setelah admin menyatakan merek, nominal, wilayah dan format tujuannya sama.
- FR-61 Pada jalur Digiflazz, agent kurasi memberi skor seller dari harga modal, success rate, waktu proses, dan rating.
- FR-62 Agent hanya memakai API resmi Digiflazz. Tidak ada scraping atau otomatisasi panel web (S&K Digiflazz pasal 2.11).
- FR-63 Setiap perubahan urutan seller tercatat dan bisa dikembalikan.
- FR-64 Admin bisa mengunci SKU dari perubahan otomatis dan memblokir seller tertentu.
- FR-65 Harga jual dihitung ulang otomatis dari modal dan persentase margin. Perubahan margin diterapkan bertahap di antrean `sync` tanpa menahan pesanan.
- FR-66 Kontak dan identitas seller tidak pernah diteruskan ke member.
- FR-67 Monitoring produk menampilkan pemasok yang melayani tiap SKU, margin, dan alasan pasti bila SKU tidak dapat dijual.

### Admin

- FR-50 Dashboard operasional: transaksi per status, pending tertahan, kondisi sumber produk.
- FR-51 Rekonsiliasi harian: ledger dibandingkan mutasi saldo pemasok, selisih ditandai.
- FR-52 Semua aksi admin tercatat di audit log, termasuk unduhan data transaksi dan deposit. Log audit menampilkan nama tindakan serta nilai sebelum dan sesudah, dengan saringan jenis, admin, dan tanggal.
- FR-53 Halaman log menampilkan setiap sumber pencatatan dan jumlah 24 jam terakhir, tanpa isi permintaan, tujuan, kunci, atau isi tiket.
- FR-54 Menu admin selalu terbuka dan setiap tugas produk punya halaman sendiri: daftar, margin, kategori, seller, arsip, dan katalog pemasok.

## 7. Spesifikasi API H2H

REST JSON, versi di path (`/api/v1`). Subdomain produksi: `api.sakustok.id`.

### Autentikasi

Header wajib:

- `X-API-Key`: API key member.
- `X-Timestamp`: Unix epoch detik. Ditolak jika selisih lebih dari 300 detik.
- `X-Signature`: `hex(HMAC_SHA256(secret, timestamp + "." + raw_body))`. Untuk GET, raw_body string kosong.

Mode `production` hanya menerima IP yang terdaftar di whitelist. Mode `sandbox` tampil sebagai Development di panel dan dokumentasi, memakai key terpisah, tidak memotong saldo deposit, dan punya SKU `DEV-*` yang menghasilkan sukses, gagal, pending, atau koneksi terputus. Rate limit per API key dan per IP. Semua request dan respons dicatat di `api_logs` (tanpa secret).

### Endpoint

| Metode | Endpoint                        | Fungsi                                 |
| ------ | ------------------------------- | -------------------------------------- |
| GET    | `/api/v1/balance`               | Cek saldo                              |
| GET    | `/api/v1/products`              | Produk dengan harga per pesanan        |
| GET    | `/api/v1/services`              | Layanan sosial media per 1.000         |
| POST   | `/api/v1/check-id`              | Cek nickname atau ID tujuan game       |
| POST   | `/api/v1/transactions`          | Buat transaksi dengan `ref_id` unik    |
| GET    | `/api/v1/transactions/{ref_id}` | Cek status transaksi                   |
| GET    | `/api/v1/products/{sku}`        | Harga dan format tujuan satu produk    |
| GET    | `/api/v1/categories`            | Kategori dan merek yang dapat dipesan  |
| POST   | `/api/v1/transactions/search`   | Riwayat pesanan dengan filter          |
| POST   | `/api/v1/transactions/delivery` | Buka data produk digital milik sendiri |
| POST   | `/api/v1/mutations/search`      | Riwayat mutasi saldo dengan filter     |

Filter dan referensi pada endpoint baru dikirim lewat body `POST` karena tanda tangan hanya mengikat body, bukan URL.

Kedua katalog memiliki ETag terpisah per akun dan mode. `GET /services` dibatasi 10 kali per menit per kunci. Untuk `price_unit=per_1000`, isi `quantity` dari `min_qty` sampai `max_qty`. Kirim teks `extra_data` hanya bila katalog memberikan petunjuk. Ikuti `one_line_per_unit` untuk jenis yang memerlukan satu baris per unit. Lihat [OpenAPI](openapi.yaml) untuk format setiap kolom.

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

| Status  | Arti                                                         | Saldo                                       |
| ------- | ------------------------------------------------------------ | ------------------------------------------- |
| pending | Sedang diproses                                              | Sudah terpotong                             |
| success | Berhasil. SN kosong bila layanannya tidak memberi nomor seri | Harga bruto dikurangi dana kembali bila ada |
| failed  | Gagal dengan alasan                                          | Dikembalikan otomatis                       |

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

- Dikirim saat status final ke `webhook_url` member. Webhook lanjutan dapat membawa nomor seri atau pengembalian sebagian. Deduplikasi berdasarkan ID event; jumlah `refunded_amount` bersifat kumulatif. `delivered_quantity` boleh `null` bila jumlah terkirim belum diketahui.
- Header `X-SakuStok-Signature: hex(HMAC_SHA256(secret, raw_body))` dan `X-SakuStok-Event: transaction.updated`.
- Retry dengan exponential backoff sampai member membalas HTTP 2xx (misalnya 1, 5, 15, 60 menit, lalu 6 jam, maksimal 8 percobaan).
- Semua percobaan tercatat di `webhook_deliveries`, tampil di panel member, dan bisa dikirim ulang manual.
- Percobaan pertama paling lambat 5 detik setelah status final.

## 8. Integrasi pemasok

### Digiflazz

Verifikasi ulang detail berikut dengan dokumentasi resmi: https://developer.my.digiflazz.com

- Base URL `https://api.digiflazz.com/v1`.
- `POST /cek-saldo`, sign `md5(username + apikey + "depo")`.
- `POST /price-list`, sign `md5(username + apikey + "pricelist")`, body `cmd: prepaid` atau `pasca`.
- `POST /transaction`, sign `md5(username + apikey + ref_id)`. Field: `buyer_sku_code`, `customer_no`, `ref_id`, `testing` (true untuk mode uji).
- Cek status transaksi dengan memanggil `/transaction` lagi memakai `ref_id` yang sama.
- Callback webhook Digiflazz: verifikasi header `X-Hub-Signature` berisi `sha1=` + `HMAC_SHA1(secret, raw_body)`.
- `ref_id` ke Digiflazz dibuat per percobaan (per attempt), bukan ref_id member, supaya failover ke seller lain tidak bentrok.
- Kredensial Digiflazz disimpan terenkripsi atau di `.env`, tidak pernah di repository.
- Sediakan driver `mock` (`H2H_DRIVER=mock`) untuk pengembangan lokal tanpa kredensial, dengan SKU `DEV-*` yang menghasilkan sukses, gagal, pending, dan timeout.

### Pemasok lain

- VIP Payment: `POST` form ke `https://vip-reseller.co.id/api`, endpoint `game-feature` dan `prepaid`, sign `md5(API ID + API key)`. Status dibaca dengan `trxid` dari VIP. SakuStok tidak menerima webhook akun bersama ini.
- Omnisaku: API privat H2H v1 untuk gim, PPOB, produk digital, dan sosial media dengan HMAC-SHA256, nonce sekali pakai, dan kunci uji serta kunci nyata yang terpisah. Kuncinya bukan kunci Digiflazz atau VIP. Dipilih sebagai sumber utama dengan `H2H_DRIVER=omnisaku`. Pesanan sosial media memakai referensi, jumlah, dan isi yang sama pada pengiriman ulang yang diizinkan.
- Keduanya mati secara bawaan, dan pesanan nyata Omnisaku punya saklar sendiri. Konfigurasi, urutan aktivasi dan cara menguji ada di [alur H2H bersama Omnisaku](h2h-omnisaku.md).

## 9. Model data

| Tabel                | Fungsi                          | Kolom utama                                                                                                                                                                                                                             |
| -------------------- | ------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| users                | Akun member dan admin           | name, email, phone, role (member, admin), h2h_level, status (active, frozen), two_factor_secret                                                                                                                                         |
| api_credentials      | Kunci API                       | user_id, mode (production, sandbox), api_key_hash, api_key_prefix, secret (encrypted), ip_whitelist (json), webhook_url, last_used_at                                                                                                   |
| balances             | Saldo terkini (cache)           | user_id (unique), amount (bigint, rupiah)                                                                                                                                                                                               |
| balance_mutations    | Jejak saldo                     | user_id, type (deposit, purchase, refund, partial_refund, adjustment, transfer dan voucher), amount (signed), balance_after, reference_type, reference_id, note                                                                         |
| deposits             | Tagihan deposit                 | user_id, amount (saldo bersih), fee, admin_fee, unique_code, deduction, merchant_fee, quote_id, terms_accepted_at, method, gateway_ref, invoice_mac, payment_data, manual_submitted_at, manual_approval_id, status, paid_at, expired_at |
| member_transfers     | Pengiriman saldo dan voucher    | sender_id, recipient_id, request_id, amount, kind, status, code_hash, source_mac, expires_at, completed_at                                                                                                                              |
| categories           | Kategori produk                 | name, slug, type (game, pulsa, data, voucher, ppob, social, streaming, digital, sandbox)                                                                                                                                                |
| products             | SKU internal                    | sku (unique), name, brand, region, nominal (json: base, bonus, total, unit, source), category_id, status (active, inactive, disturbed), locked, needs_zone, service, min_qty, max_qty, extra_input                                      |
| product_prices       | Harga jual per tier             | product_id, tier (default `public`), price, min_margin, markup_bps, special_bps, special_price                                                                                                                                          |
| h2h_brand_markups    | Tarif H2H per merek             | environment, brand, basic_bps, special_bps                                                                                                                                                                                              |
| catalog_changes      | Perubahan harga dan layanan     | product_id, previous_price, price, previous_special_price, special_price, previous_status, status, created_at                                                                                                                           |
| supplier_products    | SKU ke kode pemasok             | product_id, supplier (digiflazz, vip, omnisaku), buyer_sku_code, seller_name, cost, terms (json), priority, is_active, is_blocked                                                                                                       |
| seller_scores        | Skor seller                     | supplier_product_id, success_rate, avg_final_seconds, rating, scored_at                                                                                                                                                                 |
| seller_order_logs    | Riwayat perubahan urutan seller | product_id, before (json), after (json), actor                                                                                                                                                                                          |
| transactions         | Transaksi member                | trx_id (unique), user_id, ref_id, product_id, destination, zone, price, cost, status, sn, message, channel (panel, api), mode, supplier_product_id, needs_review, finalized_at. Unique (user_id, ref_id)                                |
| transaction_attempts | Percobaan ke pemasok            | transaction_id, supplier_product_id, supplier_ref_id, request (json), raw_response (json), result                                                                                                                                       |
| webhook_deliveries   | Log webhook                     | transaction_id, url, attempt, http_status, response_body, next_retry_at, delivered_at                                                                                                                                                   |
| api_logs             | Log request API                 | user_id, method, path, ip, status_code, request (json), response (json), duration_ms                                                                                                                                                    |
| audit_logs           | Jejak aksi admin                | actor_id, action, subject_type, subject_id, before (json), after (json), ip. Tidak bisa diubah atau dihapus dari panel                                                                                                                  |
| settings             | Konfigurasi                     | key, value (misalnya min_deposit, default_margin)                                                                                                                                                                                       |

Untuk layanan per 1.000, `transactions` juga menyimpan `quantity`, `extra_data` (terenkripsi), `service_snapshot`, `delivered_quantity`, `refunded_amount`, dan `refunded_cost`. Semua nominal uang disimpan sebagai integer rupiah (bigint), bukan float.

## 10. Antrean dan job

| Antrean      | Job                                                                                                 |
| ------------ | --------------------------------------------------------------------------------------------------- |
| transactions | ProcessTransaction: pilih seller, kirim ke pemasok, simpan attempt, failover hanya jika gagal pasti |
| callbacks    | HandleDigiflazzCallback, HandleTripayCallback                                                       |
| poller       | PollPendingTransactions (terjadwal tiap menit), tandai pending lebih dari 15 menit                  |
| webhooks     | DispatchMemberWebhook dengan backoff                                                                |
| sync         | Sinkron katalog sumber utama (terjadwal), hitung ulang harga jual, nonaktifkan produk tanpa seller  |
| curation     | ScoreSellers dan ReorderSellers (terjadwal)                                                         |

## 11. Halaman

### Publik (SEO, dirender di server)

`/` beranda, `/keunggulan`, `/cara-kerja`, `/produk`, `/produk/{jenis}`, `/katalog/{kategori}/{merek}`, `/harga` (rincian produk tanpa harga sebelum masuk), `/docs` dan `/docs/{topik}` untuk dokumentasi API, `/login`, `/register`. Setiap menu membuka halaman tersendiri tanpa fragmen URL. Meta title, description, canonical, Open Graph, schema.org, sitemap otomatis.

### Panel member (wajib login)

Lihat [peta menu member](menu-reseller.md) untuk daftar halaman, letak API key dan syarat akses.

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
