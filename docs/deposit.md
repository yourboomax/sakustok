# Deposit saldo SakuStok

[Contoh QRIS](pratinjau/index.html#bayar) · [Virtual Account](pratinjau/index.html#va) · [Binance Pay manual](binance-pay.md) · [Rekonsiliasi TriPay](rekonsiliasi-tripay.md)

## Alur member

1. Buka **Deposit → Baru** dengan akun member aktif yang emailnya sudah terverifikasi. Pilih metode lalu masukkan nominal. Halaman meminta rincian dari server. Tahap ini belum menerbitkan tagihan.
2. Periksa biaya, total bayar dan saldo masuk. Saldo digunakan untuk belanja dan **tidak dapat ditarik tunai**. Member menyetujui rincian dan ketentuan sebelum membuat tagihan.
3. QRIS menampilkan QR dinamis yang dapat diunduh. BRI dan BNI Virtual Account menampilkan nomor yang dapat disalin lengkap dengan nol di depan. Pembayaran berlangsung di aplikasi bank atau dompet member. Pop-up SakuStok tetap terbuka selama pemeriksaan.
4. Setelah membayar, tunggu pembaruan otomatis. **Saya sudah bayar** hanya memeriksa status di SakuStok. Saat hasil pembayaran terverifikasi, saldo dan riwayat ikut diperbarui. Jika pembayaran belum jelas, kirim tiket dengan referensi tagihan dan jangan membayar dua kali.
5. Untuk meneruskan tagihan, buka **Deposit → Riwayat**. Menutup pop-up tidak membatalkan tagihan. **Bayar** membuka kembali instruksi yang sama. Jika peramban tidak mendukung dialog, rincian tetap tersedia di SakuStok.

[Voucher internal](menu-reseller.md#hak-akses-premium) menukar saldo yang telah ditahan saat penerbitan. Jalur ini terpisah dari pembayaran QRIS, VA dan verifikasi manual.

## Simulasi untuk verifikasi merchant TriPay

Daftar metode berasal dari kanal aktif merchant TriPay Sandbox melalui `merchant/payment-channel`. Daftar tarif umum bisa memuat kanal yang belum diaktifkan. **Jangan transfer uang.** Tagihan tersimpan di `tripay_sandbox_invoices` dan tidak menambah saldo, membuat mutasi, membuka deposit produksi, atau meneruskan pesanan ke pemasok.

SakuStok menyimpan daftar kanal per merchant selama satu menit. Nominal di luar batas kanal tidak bisa dipilih. Saat penerbitan, server memeriksa ulang kanal dan kalkulator tarif. Perubahan biaya atau metode memerlukan persetujuan baru. Tagihan lama tetap memakai kode dan nama kanal saat diterbitkan, termasuk Mandiri VA sebelum migrasi 000018.

QRIS memakai kode kanal asli, termasuk `QRIS2`. Kalkulator Sandbox dapat menempatkan sebagian biaya pada pelanggan. Jumlah tersebut hanya ditampilkan pada simulasi. Pengaman biaya QRIS produksi tetap berlaku. Kode QR dinamis diperiksa terhadap nominal total dan checksum sebelum digambar di peramban.

Jika kolom QR kosong atau berisi penanda resmi `SANDBOX MODE`, pilih **Lihat QRIS di TriPay**. Tombol ini hanya muncul bila detail tagihan mengonfirmasi alamat checkout resmi dengan referensi Sandbox yang sama persis. QR yang rusak atau berbeda nominal tetap ditahan. Untuk virtual account, salin nomor VA yang tampil pada tagihan.

1. Operator mengisi `TRIPAY_SANDBOX_MERCHANT_CODE`, `TRIPAY_SANDBOX_API_KEY` dan `TRIPAY_SANDBOX_PRIVATE_KEY` dari merchant Sandbox di lingkungan privat. Gunakan `TRIPAY_SANDBOX_ENABLED=true`, biarkan `TRIPAY_LIVE=false`, jalankan migrasi dan muat ulang konfigurasi. Jangan gunakan kunci ini di kolom produksi.
2. Di dasbor **Sandbox → Merchant**, arahkan callback ke `/api/tripay/callback` pada alamat HTTPS aplikasi. Biarkan validasi konsistensi nominal aktif. Endpoint produksi tetap `/api/callbacks/tripay` dan menggunakan kunci berbeda.
3. Member aktif dengan email terverifikasi membuka **Isi saldo**. Untuk peninjau tanpa akun, operator dapat menerbitkan tautan sementara dari konsol privat dengan `URL::temporarySignedRoute('tripay.sandbox.invite', now()->addDays(7))`. Bagikan tautan secara privat. Setiap sesi hanya dapat melihat simulasi miliknya dan undangan tidak memberikan akses ke panel member.
4. Pilih metode dan nominal, periksa biaya dan setujui rincian dalam lima menit. Pilih **Buat tagihan**. Di **Sandbox → Transaksi**, gunakan simulator sebelum tenggat yang tertera di tagihan. Kembali ke SakuStok, lalu pilih **Cek status**. Status pembayaran dan penerimaan notifikasi bertanda tangan ditampilkan terpisah.
5. Bila penerbitan belum terkonfirmasi, pilih **Cari tagihan**. SakuStok membaca daftar dan detail transaksi Sandbox berdasarkan referensi awal. Bila tidak ada tepat satu kecocokan, tagihan tetap ditahan. Jangan membuat ulang tagihan secara manual.
6. Untuk menutup akses, ubah `TRIPAY_SANDBOX_ENABLED=false` dan muat ulang konfigurasi. Aktivasi mode produksi juga menutup halaman ini. Notifikasi sah untuk tagihan yang telanjur terbit tetap terbatas pada tabel simulasi.

SakuStok meminta masa berlaku satu jam. Khusus Sandbox, jika waktu terbitan TriPay lebih panjang hingga dua menit, detail harus mengonfirmasi ulang waktu, referensi, alamat callback dan kembali, nomor VA, metode, nominal, biaya, dan status. Tenggat terkonfirmasi kemudian disimpan dan harus cocok persis pada pemeriksaan berikutnya. Pencocokan waktu deposit produksi tidak berubah.

## Tarif dan saldo bersih TriPay

Di **Admin → Pengaturan → Tarif layanan deposit**, masukkan biaya admin Rp0–Rp10.000, potongan 0–10% dengan maksimal dua angka desimal dan pilihan kode unik. Satu tarif berlaku untuk semua metode TriPay. Pilihan **Contoh 0,7% + kode unik** mengisi formulir. Penyimpanan memerlukan kata sandi dan alasan. Sebelum dikonfigurasi, kedua tarif bernilai nol dan kode unik mati. Perubahan dicatat di `deposit.tariff.updated` dan hanya berlaku untuk tagihan baru.

| Perhitungan | Contoh nominal Rp100.000 |
| --- | ---: |
| Nominal yang dipilih | Rp100.000 |
| Biaya admin tetap | Rp0 |
| Biaya kanal untuk pelanggan | Rp0 |
| Contoh kode unik | Rp458 |
| **Total bayar** | **Rp100.458** |
| Potongan layanan 0,7% dari nominal | Rp700 |
| **Saldo masuk** | **Rp99.300** |

- Total bayar adalah nominal ditambah admin, kode unik dan biaya kanal pelanggan. Kode Rp1–Rp999 dipilih sesuai ketersediaan. Rp458 hanya contoh. Kode unik tidak menambah saldo. Saat konfirmasi, kombinasi lingkungan, metode dan total pembayaran berkode harus unik untuk tagihan yang masih dicadangkan.
- Saldo masuk adalah nominal dikurangi potongan layanan. Perhitungan memakai rupiah bulat, dengan pecahan setengah rupiah dibulatkan ke atas. Jumlah ini disimpan pada `deposits.amount` dan menjadi nilai mutasi deposit yang terverifikasi.
- Biaya merchant terpisah dari potongan member. [Bank Indonesia menjelaskan pembebanan MDR QRIS kepada merchant](https://www.bi.go.id/id/publikasi/ruang-media/cerita-bi/Pages/mdr-qris.aspx). Aplikasi menolak QRIS dengan biaya kanal pelanggan. Periksa kepatuhan struktur tarif dan perjanjian merchant sebelum menggunakan tarif apa pun. Rincian internal hanya untuk admin.
- Biaya diperiksa lewat kalkulator TriPay sebelum konfirmasi, kemudian dicocokkan lagi dengan tagihan, callback dan detail rekonsiliasi. Total maksimal Rp10.000.000. Jika tarif, nominal, identitas, masa berlaku atau ketersediaan kode berubah, minta rincian baru.

## Metode untuk tagihan baru

**Admin → Pengaturan → Metode deposit** mengatur metode yang diizinkan untuk tagihan baru. Di produksi, panel memadukan izin tersebut dengan kanal aktif dari `GET /api/merchant/payment-channel` TriPay. Hanya metode yang dikenali di `TripayChannels` dengan tipe dan batas nominal valid yang tampil. Daftar disimpan selama satu menit per konfigurasi merchant. Konfirmasi memeriksa ulang kanal dan biaya sebelum reservasi, lalu memeriksa ulang akun, persetujuan serta tarif di dalam transaksi. Gangguan gateway menghentikan penerbitan tanpa menghalangi akses ke riwayat.

- Tiga belas virtual account menampilkan nomor bank yang dapat disalin, termasuk nol di depan.
- QRIS dan QRIS by ShopeePay yang masih mengenakan biaya pelanggan ditandai belum tersedia. Setelah biaya pelanggan menjadi nol, keduanya dapat dipilih saat diizinkan admin. Kode QR wajib lolos validasi nominal dan CRC.
- Alfamart, Indomaret, dan Alfamidi memakai kode kasir. Biaya kasir Rp3.000 terpisah dari total tagihan TriPay. Jumlah tunai di kasir ditampilkan sebelum konfirmasi dan tidak menambah saldo.
- OVO, DANA, dan ShopeePay memakai nomor profil. Gerai juga memakai nomor ini. Rincian menampilkan empat digit terakhir dan perubahan nomor membatalkan persetujuan. Gunakan ponsel untuk ShopeePay. Untuk OVO, periksa notifikasi aplikasi. Tombol dompet digital membuka checkout resmi melalui rute lokal yang memeriksa ulang hak akses, status dan kecocokan referensi tagihan.

Pengaturan metode dicatat di log audit. Perubahan memerlukan kata sandi dan tercatat di `deposit.methods.updated`. Menonaktifkan metode menghentikan penerbitan baru untuk metode itu. Callback dan penyelesaian tagihan lama tetap memakai ketentuan asal.

Aktivasi deposit global, mode basis data dan aplikasi, kesiapan akun serta konfigurasi merchant tetap diperiksa. Server produksi memerlukan mode live yang sesuai dan konfigurasi TriPay lengkap. Pengujian hanya memakai basis data terpisah dengan respons tiruan. [Binance Pay](binance-pay.md) mempunyai pengaturan akses, tujuan, kurs dan pemeriksaan manual tersendiri.

## Masa berlaku tagihan

- Rincian awal berlaku maksimal lima menit. Satu konfirmasi memakai satu `quote_id`. Server memeriksa ulang member, metode, lingkungan, nominal, ketentuan dan tarif saat mengunci kuota. Setelah tagihan terbit, rincian tersimpan berlaku sampai batas pembayaran.
- `DEPOSIT_EXPIRY_MINUTES` mengatur masa berlaku TriPay untuk tagihan baru. Rentangnya 10–1440 menit, dengan bawaan 60 menit bila nilainya tidak valid. Batas tampil dalam WIB. `DEPOSIT_MAX_ACTIVE_INVOICES` membatasi tagihan aktif per member, dengan bawaan tiga dan nilai eksplisit nol untuk tanpa batas.
- Tagihan terlambat tidak menerima kredit otomatis. Bukti manual tepat waktu menunggu verifikasi dan tetap memakai kuota sampai ada keputusan. Perubahan kurs atau pengaturan durasi tidak mengubah tagihan yang sudah ada.

## Melanjutkan pembayaran

`GET /deposit/{deposit}/lanjutkan` memeriksa ulang pemilik, status akun, mode, integritas, status dan tenggat. Peramban menerima data terpilih untuk pop-up atau diarahkan ke detail lokal. Kode QR dan VA disimpan terenkripsi. QR diperiksa terhadap struktur, jenis dinamis, rupiah, negara, nominal dan CRC. Tagihan baru dengan kode yang tidak dapat diverifikasi ditahan untuk tinjauan. Jangan menebak kode yang hilang pada tagihan lama.

`GET /deposit/status` membaca tagihan milik akun yang sedang masuk. Saat aktif, halaman memeriksa setiap lima detik, kemudian setiap 15 detik setelah sepuluh menit. Pemeriksaan berhenti sementara saat tab tersembunyi dan melambat saat ada gangguan. Status dan tombol pemeriksaan tidak memanggil API pembayaran. Hanya dompet digital yang menawarkan tautan lokal ke checkout. Tujuan pengalihan harus persis `https://tripay.co.id/checkout/{referensi}` dari tagihan yang sah.

## Verifikasi dan pemulihan

`POST /api/callbacks/tripay` memeriksa event dan HMAC atas body mentah, referensi, metode, rincian biaya, nominal, pemilik, waktu dan tagihan tertutup. Status dibayar dan mutasi tunggal disimpan dalam satu transaksi. Callback ganda tidak menggandakan saldo. Pembayaran telat, refund, data berbeda atau respons pembuatan yang meragukan memerlukan tinjauan. Jangan mengulang POST pembuatan saat hasil awal belum pasti.

Inventarisasi tagihan sebelum rilis dan periksa migrasi `2026_12_27_000008` sampai `000010` beserta prasyaratnya. Pertahankan bukti lama dan material enkripsi saat pemulihan. Jangan menghapus kolom yang telah memuat bukti pembayaran. Verifikasi [jurnal saldo](rekonsiliasi-saldo.md), jadwal penutupan tagihan dan [rekonsiliasi opsional](rekonsiliasi-tripay.md). Seluruh uji lokal menggunakan pembayaran simulasi. Konfirmasikan dukungan kanal, struktur biaya dan callback melalui [kontrak TriPay](https://tripay.co.id/developer) sebelum aktivasi yang disetujui.
