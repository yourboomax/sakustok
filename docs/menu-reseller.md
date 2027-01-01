# Peta menu reseller SakuStok

Pemeriksaan di Orca pada 27 Desember 2026 mencakup **37 tujuan navigasi** di akun VIPayment yang tersedia. Sebanyak **34 halaman terbuka**. Tiga menu mengalihkan pengguna ke halaman lain. Kolom terakhir menjelaskan fungsi yang tersedia di kode SakuStok. Menu yang dialihkan diberi tanda **Terbatas** karena isi formulir dan aturan internal VIPayment tidak bisa diverifikasi. Tidak ada pesanan, transfer, penukaran voucher atau pembayaran nyata selama pemeriksaan.

[Buka galeri desktop dan ponsel](pratinjau/index.html) · [Alur H2H dan pengaturan level](h2h-omnisaku.md) · [Panduan deposit](deposit.md)

## Letak API key

Klik foto profil kanan atas, pilih **Edit Profile**, lalu **Pengaturan API**. Di SakuStok, tombol **API** dan menu **Pengaturan API** juga membuka `/integrasi`. Pilih lingkungan, isi Whitelist IP untuk produksi, lalu buat kunci dengan kata sandi. Salin kunci dan secret saat pertama kali dibuat. Setelah itu panel memperlihatkan API ID dan awalan kunci. Jika hilang, terbitkan ulang dan segera perbarui integrasi toko.

**Sign** memandu pembuatan tanda tangan permintaan. **Callback URL** menerima pemberitahuan status pesanan toko. Perubahan whitelist dan callback tidak memerlukan penggantian kunci. Kunci member hanya mengakses SakuStok. Kredensial Digiflazz tetap di konfigurasi privat pemasok.

## Tujuan navigasi yang diperiksa

| No. | VIPayment                   | SakuStok                      | Fungsi dan batasan                                                         |
| --: | --------------------------- | ----------------------------- | -------------------------------------------------------------------------- |
|   1 | Home                        | `/dashboard`                  | Saldo, level, pintasan layanan, informasi dan transaksi terkini            |
|   2 | Riwayat Pulsa & PPOB        | `/riwayat?grup=ppob`          | Filter riwayat akun, ekspor CSV, detail dan beli lagi                      |
|   3 | Riwayat Game & Streaming    | `/riwayat?grup=game`          | Riwayat game dan streaming, cetak struk sukses                             |
|   4 | Riwayat Sosial Media        | `/riwayat?grup=social`        | Riwayat produk sosial berdenominasi tetap                                  |
|   5 | Deposit Baru                | `/deposit`                    | Rincian saldo bersih, ketentuan, pop-up dan pembaruan status               |
|   6 | Deposit Voucher             | `/deposit/voucher`            | **Terbatas**. Penerima menukar kode yang ditujukan ke akunnya              |
|   7 | Riwayat Deposit             | `/deposit/riwayat`            | Detail, status, tenggat dan lanjutkan tagihan yang berlaku                 |
|   8 | Update Layanan Game Feature | `/update-layanan/game`        | Perubahan harga dan ketersediaan yang sudah tercatat                       |
|   9 | Update Layanan PPOB         | `/update-layanan/ppob`        | Perubahan harga dan ketersediaan PPOB                                      |
|  10 | Daftar Harga                | `/daftar-harga`               | Filter layanan, favorit, SKU, harga Basic dan Spesial                      |
|  11 | Laporan Transaksi           | `/laporan`                    | Rentang tanggal, hasil pesanan dan biaya per layanan                       |
|  12 | Pusat Informasi             | `/pusat-informasi`            | Pengumuman dan informasi operasional                                       |
|  13 | Cara Jadi Reseller          | `/panduan/reseller`           | Langkah persiapan toko dan integrasi                                       |
|  14 | Cara Pakai Printer          | `/panduan/printer`            | Cetak struk pesanan sukses dengan kertas termal 58 mm                      |
|  15 | Persyaratan Layanan         | `/ketentuan`                  | Ketentuan akun, pembayaran dan penggunaan saldo                            |
|  16 | Pertanyaan Umum             | `/faq`                        | Jawaban untuk member dan calon reseller                                    |
|  17 | Contact                     | `/bantuan/baru` dan `/kontak` | Tiket privat member dan kontak publik                                      |
|  18 | Monitoring Pulsa & PPOB     | `/monitoring/ppob`            | Pesanan dan antrean tertunda milik toko                                    |
|  19 | Monitoring Sosial Media     | `/monitoring/social`          | Status pesanan sosial milik toko                                           |
|  20 | Monitoring Games & Lainnya  | `/monitoring/game`            | Status game dan streaming milik toko                                       |
|  21 | Cek Region MLBB             | `/alat/cek-region-mlbb`       | Pencarian memerlukan layanan yang dikonfigurasi dan diaktifkan             |
|  22 | Pembuatan Website           | `/pembuatan-website`          | Pengajuan kebutuhan situs melalui tiket. Tim menindaklanjuti secara manual |
|  23 | 2FA Premium Account         | `/alat/2fa-live`              | TOTP lokal untuk akun yang dikelola sendiri, terpisah dari 2FA login       |
|  24 | Peringkat Pulsa & PPOB      | `/peringkat/ppob`             | Produk terlaris toko bulan berjalan dalam WIB                              |
|  25 | Peringkat Game Feature      | `/peringkat/game`             | Produk game dan streaming terlaris toko                                    |
|  26 | Transfer Saldo              | `/premium/transfer`           | **Terbatas**. Member Premium dapat mengirim ke downline langsung           |
|  27 | Buat Voucher                | `/premium/voucher`            | **Terbatas**. Voucher sekali pakai untuk satu downline                     |
|  28 | Downline Saya               | `/premium/downline`           | Kode undangan, pratinjau sponsor, persetujuan bergabung dan keluar         |
|  29 | Akses Login                 | `/profile/akses-login`        | Sesi saat ini dan sesi aktif lain bila penyimpanan mendukung               |
|  30 | Mutasi                      | `/mutasi`                     | Jurnal saldo akun sendiri                                                  |
|  31 | Aktivitas Log               | `/profile/aktivitas`          | Riwayat masuk dan aktivitas API                                            |
|  32 | Edit Profile                | `/profile`                    | Identitas toko, keamanan dan akses ke Pengaturan API                       |
|  33 | Dokumentasi Profile         | `/docs#profile`               | Identitas akun dan autentikasi SakuStok                                    |
|  34 | Dokumentasi Prepaid         | `/docs#prepaid`               | Katalog, pemesanan dan pemeriksaan status                                  |
|  35 | Dokumentasi Sosial Media    | `/docs#social`                | SKU tetap. Belum ada pemesanan jumlah bebas per seribu                     |
|  36 | Dokumentasi Game Feature    | `/docs#game`                  | Tujuan dan contoh pesanan game                                             |
|  37 | Contoh callback             | `/integrasi/contoh-callback`  | Isi callback transaksi tanpa mengirim permintaan keluar                    |

Lonceng diperiksa terpisah dari daftar ini. Di SakuStok, buka lonceng atau `/notifikasi` untuk melihat informasi akun. Entri tersembunyi `/account/notification` pada referensi tidak dihitung. Judul kelompok, menu keluar, tombol pengiriman formulir dan pintasan produk tidak dihitung sebagai halaman terpisah.

## Pintasan produk Home

Pintasan menuju `/beli` dengan filter di bawah. Di ponsel, pilih **Jenis layanan** dari daftar. Di komputer, pilih tab layanan. Tautan `layanan=pulsa` membuka pulsa reguler, bukan seluruh paket operator. Tautan dari SKU atau **Beli lagi** mengikuti jenis produk aslinya. Buka **Daftar Harga** untuk memeriksa SKU yang siap dijual.

Untuk nomor Indonesia, panel mencocokkan awalan di peramban, tanpa mengirim nomor ke URL pencarian. Operator bisa dipilih secara manual. Awalan 0851 tidak cukup untuk membedakan by.U dan Telkomsel. Pastikan operator, tujuan, paket, dan total benar sebelum membayar.

| Pintasan            | Parameter                           |
| ------------------- | ----------------------------------- |
| Pulsa Reguler       | `layanan=pulsa&jenis=pulsa`         |
| Pulsa Transfer      | `layanan=pulsa&jenis=transfer`      |
| Pulsa Internasional | `layanan=pulsa&jenis=internasional` |
| Paket Internet      | `layanan=data&jenis=internet`       |
| SMS & Telepon       | `layanan=pulsa&jenis=sms`           |
| Masa Aktif          | `layanan=pulsa&jenis=masaaktif`     |
| Aktivasi Perdana    | `layanan=ppob&jenis=perdana`        |
| Aktivasi Voucher    | `layanan=voucher&jenis=aktivasi`    |
| Token PLN           | `layanan=ppob&jenis=pln`            |
| Saldo E-Money       | `layanan=ppob&jenis=emoney`         |
| Streaming & TV      | `layanan=streaming`                 |
| Top up Game         | `layanan=game`                      |
| Voucher produk      | `layanan=voucher`                   |
| Sosial Media        | `layanan=social`                    |

## Alat tambahan SakuStok

- Pencarian menu membuka tujuan langsung. **Favorit saya** menyaring daftar harga. **Semua transaksi** mencakup seluruh kategori.
- **Alat Reseller** menyediakan kalkulator harga jual di `/alat/kalkulator` dan pengingat saldo di `/alat/pengingat-saldo`.
- **Bantuan** di `/bantuan` memuat percakapan privat per tiket. **Monitoring → Callback** di `/integrasi/webhook` menampilkan pengiriman callback toko.
- **Playground API** di `/integrasi/playground` dan [OpenAPI](openapi.yaml) membantu mencocokkan format integrasi. Aturan autentikasi SakuStok berlaku untuk semua permintaan.
- **PIN** di `/profile/pin` melindungi transfer dan pembuatan voucher. **Keamanan dua langkah** di `/profile/dua-langkah` melindungi login.

## Hak akses Premium

Admin memberi atau mencabut Premium di detail member dengan alasan tercatat. Level Basic atau Spesial hanya mengatur harga. Pengiriman baru juga memerlukan `MEMBER_TRANSFERS_ENABLED=true` dan mode yang sesuai. Bawaan pengiriman nonaktif. Penerima harus aktif, terverifikasi dan sudah menerima undangan sebagai downline langsung. Konfirmasi mengunci tujuan dan nominal selama 10 menit, lalu memeriksa ulang hubungan dan hak akses. Pengirim wajib memakai PIN dan memasukkan OTP bila 2FA aktif.

Voucher saldo berbeda dari SKU voucher yang dibeli di katalog. Saldo ditahan saat kode diterbitkan. Kode tampil sekali, berlaku 24 jam dan hanya bisa ditukar oleh penerima yang dituju. Pembatalan dan kedaluwarsa mengembalikan dana tertahan sekali ke pengirim. Jadwal `h2h:expire-vouchers` berjalan setiap menit. Lihat [pemeriksaan saldo](rekonsiliasi-saldo.md) untuk audit mutasi.
