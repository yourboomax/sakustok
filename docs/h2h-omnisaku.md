# SakuStok H2H dan Omnisaku

Panduan untuk pengelola SakuStok. Aturan bisnis mengikuti keputusan pemilik pada 27 dan 28 Desember 2026. Penerapan di kode dapat diuji secara lokal. Aktivasi akun pemasok, pembayaran dan transaksi produksi adalah langkah operasional tersendiri.

[Buka galeri desktop dan ponsel](pratinjau/index.html) untuk membandingkan beranda, katalog, panel member, harga, profil, pengaturan API dan contoh struk. Angka dan identitas pada galeri adalah data simulasi.

## Cara kerja untuk member

1. Buat akun, verifikasi email, lalu masuk. Akun dimulai di level **Basic**.
2. Buka **Deposit → Baru** dan ikuti petunjuk pembayaran yang tersedia. Hanya pembayaran terverifikasi yang menambah saldo. Panel dan API produksi memotong saldo deposit yang sama.
3. Buka **Daftar Harga** untuk membandingkan harga Basic dengan Spesial. Daftar publik di beranda hanya berisi kategori, nama, dan jumlah produk.
4. Untuk integrasi, klik foto profil di kanan atas, lalu **Edit Profile → Pengaturan API**. Tombol **API** di atas panel membuka halaman yang sama. Pilih **Development** untuk pengujian. Gunakan **Production** khusus untuk server toko dan isi Whitelist IP.
5. Masukkan kata sandi lalu buat kunci. Salin API key dan secret ke penyimpanan privat server toko saat keduanya ditampilkan. Sesudah itu panel hanya memperlihatkan API ID dan awalan kunci. Penerbitan ulang menonaktifkan kunci lama. Menyimpan perubahan IP dan Callback URL mempertahankan kunci.
6. Pada menu **Dokumentasi API** pelajari contoh autentikasi. API ID mengidentifikasi catatan kunci di panel. Server toko mengirim API key lengkap melalui `X-API-Key`. Kolom **Sign** memuat contoh pembuatan `X-Signature` tiap permintaan. **API Status** dan tombol mode memilih lingkungan yang sama. Berpindah lingkungan tidak menerbitkan kunci, mengubah saldo, atau menyalakan produksi.
7. Callback Tester menampilkan simulasi hasil di sesi lokal. Untuk menguji endpoint penerima toko, gunakan panduan webhook dan monitor pengiriman. Jangan membagikan kunci member, secret, atau kredensial pemasok dalam laporan kendala.

### Struk pelanggan

Di **Edit Profile → Ganti Nama & Toko**, member dapat mengisi nama toko untuk struk. Jika kosong, judulnya SakuStok. Pilih pesanan sukses di Riwayat dan gunakan **Cetak struk**. Struk memakai lebar maksimal 48 mm untuk kertas termal 58 mm. Salinan cetak menampilkan nama toko saat dicetak, waktu, ID transaksi, produk, tujuan dan nomor seri yang boleh diberikan ke member. Harga kulakan, level, referensi API dan riwayat percobaan tidak ikut dicetak. Struk hanya tersedia untuk transaksi sukses yang tidak sedang diperiksa.

## Aturan level

| Kejadian                                                          | Harga                            | Hasil                                                                                       |
| ----------------------------------------------------------------- | -------------------------------- | ------------------------------------------------------------------------------------------- |
| Akun baru                                                         | Basic                            | Tetap Basic selama belum ada transaksi API produksi yang sukses                             |
| Transaksi API produksi pertama yang sukses                        | Harga saat dipesan               | Pesanan API berikutnya memakai Spesial                                                      |
| Uji sandbox, buka menu, isi saldo, pesanan belum selesai          | Sesuai lingkungan                | Tidak mengubah level                                                                        |
| Pesanan panel ketika Spesial                                      | Basic                            | Member harus menyetujui pencabutan sebelum membayar. Level dicabut bersama pemotongan saldo |
| Pembelian panel ditolak, termasuk saldo kurang atau harga berubah | Tidak didebit                    | Level tetap                                                                                 |
| Transaksi manual yang sudah didebit lalu gagal di pemasok         | Dana dikembalikan sekali         | Pencabutan tetap berlaku                                                                    |
| Pesanan API sukses setelah pencabutan                             | Basic                            | Tetap Basic sampai admin memulihkan Spesial                                                 |
| Admin memulihkan lewat detail member                              | Berlaku untuk pesanan berikutnya | Alasan dan pelaku tercatat dalam audit                                                      |

Status internal `revoked` membedakan member yang sudah dicabut dari member Basic baru. Nominal dan level pesanan lama tidak berubah. Pengulangan referensi yang sama mengembalikan pesanan lama. Dua pesanan yang dibuat sebelum sukses pertama tetap memakai harga yang disetujui ketika didebit.

## Pengaturan harga

Buka **Admin → Atur margin**. Pilih **Semua produk** atau satu merek, isi persentase Basic dan Spesial, lalu tekan **Lihat harga baru**. Halaman menampilkan jumlah SKU yang terdampak dan contoh dari SKU termurah serta termahal. Harga baru berlaku setelah Anda menekan **Simpan margin** dengan kata sandi admin.

```
harga = modal + pembulatan ke atas(modal × poin tarif / 10.000)
```

Satu poin sama dengan 0,01 persen. Tidak ada tambahan minimum dalam rupiah.

|     Modal | Basic 3% | Spesial 2% |
| --------: | -------: | ---------: |
|   Rp2.500 |  Rp2.575 |    Rp2.550 |
|  Rp14.000 | Rp14.420 |   Rp14.280 |
| Rp100.000 | Rp103.000 |  Rp102.000 |

- Tarif merek didahulukan. Merek tanpa tarif sendiri mengikuti tarif semua produk.
- SKU yang belum punya persentase tetap memakai harga lamanya, yaitu modal ditambah tambahan rupiah yang tersimpan. Setelah tarif disimpan, tambahan itu dinolkan.
- Margin khusus merek hanya bisa dihapus bila tarif semua produk sudah diisi.
- Bila pemasok mengganti nama merek, persentase terakhir tetap dipakai sampai merek barunya diatur.
- Margin 0% berarti dijual sama dengan modal.
- Harga diperbarui lewat antrean `sync` dalam potongan sekitar lima detik. Bila worker berhenti, sinkronisasi katalog berikutnya menerapkan tarif yang sama.
- SKU dengan **Harga manual (dikunci)** tidak ikut berubah. Harganya tidak boleh di bawah modal, dan harga Spesialnya sama dengan Basic sampai SKU kembali otomatis.

## Pemetaan menu

[Peta 37 tujuan navigasi dan 11 pintasan layanan](menu-reseller.md) memuat letak setiap fungsi, pembatasan pemeriksaan VIPayment dan halaman SakuStok yang sepadan. Tiga tujuan di akun referensi mengalihkan pengguna. Transfer, pembuatan dan penukaran voucher mengikuti aturan SakuStok sendiri.

- **Premium** diberikan admin terpisah dari level harga. Transfer dan voucher hanya ditujukan kepada downline langsung yang sudah menyetujui hubungan. Akses pengiriman global nonaktif secara bawaan.
- **Deposit** menawarkan rincian biaya dan persetujuan saldo yang tidak dapat ditarik. QRIS dan VA dibuka dalam pop-up SakuStok. [Panduan deposit](deposit.md) menjelaskan perhitungan dan pemantauan callback.
- **Binance Pay** merupakan metode manual terbatas. [Panduan operasional](binance-pay.md) menjelaskan prasyarat, pembaruan kurs, konfirmasi bukti oleh dua admin dan penanganan tagihan yang sudah terbit. Bawaan nonaktif.
- **Sosial Media** menyediakan pilihan platform, jenis layanan, batas jumlah dan tarif per 1.000. Satu SKU mengikat satu layanan, bukan satu jumlah tetap. Peringkat dan monitoring memakai data toko sendiri. Cek region MLBB memerlukan layanan yang diaktifkan secara terpisah. Pengajuan website masuk ke tiket bantuan.

## Satu akun Digiflazz

Bagian ini dan bagian VIP Payment hanya berlaku bila `H2H_DRIVER=digiflazz`. Bila sumber utamanya Omnisaku, lewati keduanya.

Satu akun Buyer berarti satu saldo pemasok dan batas permintaan bersama. Setiap aplikasi tetap memiliki basis data, saldo pelanggan, margin, referensi, dan antrean sendiri. Saldo deposit member SakuStok tidak sama dengan saldo pemasok. Kunci member diterbitkan SakuStok secara terpisah.

Omnisaku menjadi satu-satunya pengambil daftar harga penuh saat mode bersama aktif. Digiflazz membatasi permintaan daftar harga melalui [kode respons 83](https://developer.digiflazz.com/api/buyer/response-code/). SakuStok membaca salinan cache harga modal bertanda tangan. Ia tidak melakukan permintaan daftar harga langsung ketika salinan tidak tersedia atau tidak lolos validasi.

- Pengirim membaca cache Laravel Omnisaku `digiflazz:price-list:v2` yang berisi `fetched_at_ms` dan `rows`. Pada salinan lokal `toko-baru` revisi `b96a95d`, `DigiflazzClient::priceList()` memang menyimpan respons daftar prabayar lengkap selama 240 detik. Jadwal sinkronisasi game dan PPOB masing-masing berjalan tiap sepuluh menit dengan selisih lima menit bila sumber aktif dan sinkronisasi diizinkan. Konfirmasikan perilaku yang sama pada versi yang dipasang. Jangan menerbitkan hasil filter toko sebagai katalog penuh.
- Gunakan [skrip penerbit](../scripts/export-omnisaku-catalog.php) dari direktori aplikasi Omnisaku yang tepercaya. Skrip memuat bootstrap aplikasi sumber dan fungsi penandatanganan SakuStok. Ia hanya membaca cache yang sudah diisi melalui alur sinkronisasi Omnisaku. Skrip tidak menjadwalkan proses sendiri.
- Siapkan direktori privat di luar kedua aplikasi dan semua webroot, hanya dapat diakses oleh akun sistem layanan terkait. Pada satu hosting dengan akun sistem yang sama, gunakan izin 0700 untuk direktori. Berkas sementara diterbitkan lewat penggantian atomik dan izin 0600. Jika server berbeda, diperlukan distribusi berkas privat yang terautentikasi. Jangan menaruh berkas di URL publik.
- Salinan memuat SKU, nama, kategori, merek, seller, modal dan ketersediaan. Tanda tangan mengikat akun Buyer dan isi salinan. Isi berkas tetap perlu dirahasiakan. Timestamp berasal dari respons awal dan tidak diperbarui hanya karena berkas disalin lagi.
- Terapkan penerbitan segera setelah Omnisaku memperbarui cache. Alternatifnya, periksa cache setiap menit selama masa berlaku 240 detik. Jangan menambah pemanggilan daftar harga langsung saat cache sudah habis. Ekspor menolak sumber berumur lebih dari lima menit. Pembaca SakuStok memeriksa setiap menit dengan jeda minimal empat menit sejak upaya sinkronisasi. Pesanan baru ditolak ketika salinan terakhir yang berhasil diimpor berumur 15 menit. Callback dan penyelesaian pesanan lama tetap berjalan jika konfigurasi transpor masih valid.

Contoh pemanggilan untuk pengelola hosting setelah menyesuaikan lokasi privat pada server.

```sh
cd /lokasi/omnisaku
/usr/local/bin/php /lokasi/sakustok/scripts/export-omnisaku-catalog.php /lokasi/privat/bersama
```

Skrip menghasilkan `prepaid.signed`. Kode keluar 0 berarti salinan diterbitkan, 3 berarti cache belum segar, 2 berarti lokasi atau argumen pemanggilan tidak sesuai, dan 1 berarti ekspor gagal. Salinan lama dipertahankan jika ekspor gagal.

### Pemeriksaan sebelum membuka layanan

1. Verifikasi migrasi, cadangan, kontrol admin, audit saldo dan pemulihan mengikuti [runbook rilis](runbook-rilis.md) serta [verifikasi instalasi](verifikasi-instalasi.md). Uji terlebih dahulu pada lingkungan yang terpisah dari transaksi nyata.
2. Atur `DIGIFLAZZ_SHARED_ACCOUNT=true`, `DIGIFLAZZ_SHARED_CATALOG` ke jalur absolut berkas privat dan `APP_URL` ke origin HTTPS SakuStok. Driver transaksi dan katalog harus `digiflazz`. Pengaturan bawaan mode bersama tetap mati.
3. Pastikan nama Buyer dan satu kunci produksi yang sama disediakan melalui konfigurasi privat kedua server. Biarkan `DIGIFLAZZ_CATALOG_KEY` kosong agar aplikasi memakai `DIGIFLAZZ_API_KEY`. Jika diisi terpisah, kedua nilai harus identik untuk membuka pesanan bersama. Jangan menyalin kunci lewat obrolan atau repositori.
4. Cocokkan IP keluar kedua server dengan pengaturan [Buyer Digiflazz](https://developer.digiflazz.com/api/buyer/persiapan/). Siapkan `DIGIFLAZZ_WEBHOOK_SECRET` sesuai konfigurasi [webhook pemasok](https://developer.digiflazz.com/api/buyer/webhook/). Pastikan penyedia mendukung tujuan callback khusus transaksi tanpa mengubah webhook utama Omnisaku. Konfirmasikan bahwa tanda tangan untuk tujuan itu cocok.
5. Gunakan referensi pemasok SakuStok berawalan `SKS-`, batas `max_price` dan `cb_url` dari origin server sesuai [kontrak transaksi Digiflazz](https://developer.digiflazz.com/api/buyer/topup/). URL pemasok berbeda dari Callback URL member. Data masukan member tidak dapat memilih callback pemasok.
6. Pantau umur salinan, jumlah produk, hasil pemetaan dan keterlambatan antrean. Bandingkan harga per level. Satu saldo pemasok masih dapat digunakan kedua toko secara bersamaan. Rekonsiliasi dan pantau kecukupan dana untuk keduanya.
7. Peralihan ke konfigurasi live dan pengaktifan metode deposit memerlukan pemeriksaan kesiapan masing-masing. Jangan mematikan pemrosesan callback tagihan atau pesanan yang sudah ada. Saat insiden, hentikan penerimaan pesanan baru sesuai runbook dan pertahankan jalur penyelesaian pesanan lama.

## VIP Payment sebagai pelengkap

Digiflazz selalu didahulukan, juga saat VIP Payment lebih murah. VIP Payment melayani pesanan hanya dalam dua keadaan: SKU tidak mempunyai seller Digiflazz yang layak, atau Digiflazz jelas menyatakan pesanan itu gagal. Timeout dan jawaban yang tidak jelas tidak pernah dipindahkan.

- Akun VIP Payment dipakai bersama Omnisaku. Webhook akun itu tetap mengarah ke Omnisaku, jadi SakuStok membaca status memakai nomor transaksi VIP.
- VIP Payment tidak mengenali referensi SakuStok. Satu upaya dikirim paling banyak sekali. Jawaban yang hilang atau tidak jelas ditinjau admin, bukan dikirim ulang.
- Setiap penawaran dipetakan satu per satu. Impor massal ditutup. Layanan yang meminta kata sandi pelanggan tidak masuk katalog.
- VIP Payment dapat memakai ulang satu kode untuk paket lain. Bila nama atau merek kode yang sudah dipetakan berganti, sinkronisasi memblokirnya dan mencatat nama lama serta baru di audit. Cocokkan paketnya di halaman produk sebelum memilih **Izinkan**.
- Pesanan baru ditutup bila katalog tidak diperbarui selama 45 menit. Pesanan lama tetap diselesaikan.

Untuk menyalakannya, isi `VIPRESELLER_API_ID` dan `VIPRESELLER_API_KEY` di `.env` server dengan nilai yang sama seperti Omnisaku, pastikan IP server ada di whitelist VIP, lalu atur `VIPRESELLER_ENABLED=true`. Jalankan `php artisan config:cache` dan `php artisan h2h:sync --source=vip`, kemudian petakan penawaran di **Admin → Katalog pemasok → VIP Payment**.

## Semua produk dari Omnisaku

Gim, voucher, pulsa, paket data, PLN, TV, produk digital dan layanan sosial media diambil dari Omnisaku. Digiflazz hanya mengirim webhook ke satu alamat dan alamat itu dipakai Omnisaku, jadi SakuStok tidak memesan langsung ke sana. Modalnya sama persis dengan modal Omnisaku, tanpa margin antaraplikasi. Harga jual masing-masing toko diatur di panelnya sendiri.

Kuncinya terpisah dari kunci Digiflazz, VIP Payment dan kunci API member. Berkas kunci dibuat panel owner Omnisaku di folder privat server. SakuStok hanya menyimpan lokasinya dan membaca ulang berkas itu pada setiap permintaan. Jangan menyalin isinya ke `.env`, obrolan atau repositori.

| Pengaturan                | Nilai                                                                                                      |
| ------------------------- | ---------------------------------------------------------------------------------------------------------- |
| `H2H_DRIVER`              | `omnisaku` menjadikan Omnisaku satu-satunya sumber. Kosong berarti memakai nama lama `DIGIFLAZZ_DRIVER`    |
| `OMNISAKU_MODE`           | `off`, `sandbox` untuk data buatan, atau `live` untuk barang sungguhan                                     |
| `OMNISAKU_KEYS`           | Jalur absolut folder kunci. Folder berizin 0700, berkas 0600, keduanya milik akun sistem yang sama         |
| `OMNISAKU_ORDERS_ENABLED` | Pesanan nyata hanya dikirim bila bernilai `true`. Katalog dan harga tetap diperbarui saat bernilai `false` |

1. Owner Omnisaku membuka **API Privat SakuStok** dan memilih **Generate API** satu kali. Kunci uji dan kunci nyata dibuat sekaligus. Tidak ada saldo atau batas belanja yang perlu disiapkan.
2. Isi empat pengaturan di atas dengan `OMNISAKU_ORDERS_ENABLED=false`, lalu jalankan `php artisan config:cache` dan `php artisan h2h:omnisaku-check`. Perintah ini memakai paket dan target uji resmi Omnisaku. Tidak ada transaksi, saldo atau katalog SakuStok yang berubah. Semua baris harus **Lolos**.
3. Jalankan `php artisan h2h:sync`. Paket yang dikenal langsung mendapat SKU aktif dengan persentase dari **Admin → Atur margin**. Jadwal berikutnya memeriksa katalog setiap 10 menit dan hanya mengolahnya bila isinya, tarif atau margin berubah.
4. Jalankan `php artisan h2h:archive-supplier digiflazz` untuk menghitung SKU yang hanya dilayani pemasok lama, lalu ulangi dengan `--force`. SKU diarsipkan, bukan dihapus, dan riwayat pesanannya tetap ada. `--restore --force` mengembalikan arsip terakhir.
5. Untuk menerima pesanan nyata, owner Omnisaku menekan **Aktifkan semua produk**, lalu atur `OMNISAKU_ORDERS_ENABLED=true`. Worker antrean harus berjalan. Bila salah satu saklar mati, pesanan baru ditolak sebelum saldo member dipotong.

### Webhook privat

`POST /api/webhooks/omnisaku` hanya menerima notifikasi bertanda tangan dari jalur live. Owner mengaktifkan pengirim dari menu **API Privat SakuStok** setelah penerima tersedia. Tidak perlu menyalin kunci. Aktivasi webhook tidak mengubah izin pembelian atau deposit.

- `webhook.test` mencatat konektivitas. Respons 200 baru diberikan setelah notifikasi tersimpan atau ID yang sama sudah diterima. Waktu atau tanda tangan yang salah menghasilkan 401, format salah 422, dan penerima yang belum siap 503.
- `order.updated` memicu pembacaan ulang status berdasarkan referensi upaya asli. Notifikasi tidak menjadi bukti pembayaran, pengiriman, atau refund. Jalur ini tidak mengirim ulang pesanan meskipun referensinya belum ditemukan.
- `catalog.updated` memicu pemeriksaan versi untuk jenis produk yang didukung. Perubahan yang berdekatan memakai satu sinkronisasi. Pemeriksaan terjadwal tetap berjalan jika tidak ada notifikasi.
- Jalankan scheduler Laravel agar kotak masuk diproses. Lihat notifikasi terakhir dan jumlah yang belum selesai di **Monitoring produk**. Catatan selesai dihapus setelah 30 hari, tanpa menyimpan isi pesan atau data akun.

### Penerjemahan katalog

- Jika koneksi terputus atau server menjawab HTTP 408, 500, 502, 503, atau 504, SakuStok mencoba membaca halaman yang sama hingga dua kali lagi setelah jeda 1 dan 2 detik. Setiap percobaan memakai nonce dan tanda tangan baru. Penutupan akses, batas laju 429, dan data yang melanggar kontrak langsung menghentikan sinkronisasi. Harga lama dipertahankan. Jika versi berubah di tengah unduhan, pembacaan jenis produk itu dimulai kembali dari halaman pertama. Aturan percobaan ulang ini hanya berlaku untuk katalog.
- Label wilayah dan awalan seperti **Paket Data** dibuang dari nama merek, jadi satu gim hanya punya satu halaman dengan pilihan wilayah. Wilayah yang hanya ditulis di nama paket, misalnya Latin America, juga dipisahkan.
- Paket Mobile Legends dan Magic Chess tanpa wilayah, saldo e-money, serta kategori atau isian yang tidak dikenal tidak dijual. Paketnya terlihat di **Admin → Katalog pemasok** sebagai tidak tersedia.
- Paket gim menyimpan nominal utama, bonus, total, dan satuannya. Rincian pada nama SKU itu didahulukan, lalu `nominal` dari katalog Omnisaku. Nilai `equivalent` berarti rinciannya berasal dari paket setara pada gim, wilayah, satuan, dan total yang sama. Nilai `null` berarti bonus belum diketahui atau bersyarat, jadi SakuStok menampilkan nama apa adanya.
- Rincian nominal hanya untuk tampilan dan pencarian. Bentuk yang keliru diabaikan tanpa menahan harga paketnya. Nama yang kemudian dilengkapi tetap paket yang sama selama `variant_id` dan `sku` tidak berubah.
- Wilayah dan versi isian dikirim kembali persis seperti katalog. Omnisaku menolak pesanan yang isiannya sudah berubah, dan dana member kembali.
- Katalog dibaca bertahap per jenis. Pada `sosmed`, hanya layanan dengan tarif `per_1000`, batas jumlah valid, dan petunjuk isian yang dikenali yang dapat dijual. Jangan menerbitkan layanan yang meminta kata sandi, OTP, kontak pribadi, atau pembuatan ulasan dan penilaian palsu.

### Layanan sosial media

`GET /api/v1/products` tetap berisi paket per pesanan agar aplikasi lama tidak salah membaca harga. `GET /api/v1/services` memuat seluruh layanan per 1.000, dengan ETag sendiri dan batas 10 permintaan per menit per kunci. `GET /api/v1/products/{sku}` dapat membaca keduanya. CSV membedakan `per_order` dan `per_1000` lewat `price_unit`. Katalog dan CSV hanya memuat petunjuk atau jenis isian, bukan isi pesanan.

Di panel dan API, pilih SKU, periksa tujuan, lalu tentukan `quantity` dari `min_qty` sampai `max_qty`. Bila katalog memberi petunjuk `extra_data`, kirim teks sesuai petunjuk, maksimal 5.000 karakter. Untuk komentar atau daftar username, jumlah baris tidak kosong harus sama dengan jumlah pesanan. Normalisasi spasi tepi dan baris kosong sebelum membandingkan pengulangan `ref_id`. Simpan teks terenkripsi dan hanya kirim ke tujuan pemrosesan pesanan; catatan percobaan menggunakan bukti autentikasi isinya, bukan teks tersebut.

Tarif Basic dan Spesial berlaku per 1.000. Modal per 1.000 tetap sama dengan sumber. Hitung total modal dan harga member secara terpisah dengan aritmetika rupiah bulat. `max_price` selalu membatasi total, bukan tarif. Contoh untuk 333 unit:

- Tarif modal Rp5.001 menghasilkan total modal Rp1.666 setelah dibulatkan ke atas.
- Tarif member Rp5.501 menghasilkan debit Rp1.832 setelah dibulatkan ke atas.
- Jika Omnisaku mengembalikan Rp400 dari modal bruto Rp1.666, member menerima Rp439, yaitu Rp1.832 × 400 / 1.666 dibulatkan ke bawah. Biaya bersih member Rp1.393. Jumlah unit tersisa bukan dasar pengembalian.

Status `partial` tanpa nilai modal kembali yang terverifikasi tidak memberi kredit. Pesanan yang belum final tetap `pending`. Bila bukti pengembalian sebagian sudah cocok dengan pesanan dan debit asal, status member `success`, dengan satu mutasi `partial_refund` dan `refunded_amount` kumulatif. Bila bukti menyusul sesudah sukses, status tidak berubah dan webhook lanjutan dikirim. Penerima harus membedakan ID event dan ID transaksi agar saldo tidak dikreditkan dua kali. `delivered_quantity` yang belum diketahui tetap `null`.

### Penyelesaian pesanan

Untuk menghentikan pesanan baru, atur `OMNISAKU_ORDERS_ENABLED=false`. Status pesanan yang sudah dikirim tetap dibaca. Jangan mengubah `OMNISAKU_MODE` ke `off` atau memilih **Matikan** di panel Omnisaku sebelum pesanan yang diproses selesai, karena keduanya juga menutup pembacaan status.

| Kejadian                                                                 | Yang dilakukan SakuStok                                                                   |
| ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------- |
| Omnisaku menolak kiriman pertama, misalnya stok habis atau harga berubah | Dana member kembali sekali                                                                |
| Koneksi putus, galat server, atau jalur dimatikan setelah kiriman        | Tetap diproses dan statusnya dibaca memakai referensi yang sama                           |
| Omnisaku menyatakan referensi belum tercatat dalam 15 menit pertama      | Isi yang sama dikirim lagi. Referensi yang sama tidak pernah dipotong dua kali            |
| Lewat 15 menit                                                           | Ditandai untuk admin. Status layanan publik tidak berubah bila Omnisaku sudah menerimanya |
| Omnisaku menyatakan gagal                                                | Dana member kembali setelah modalnya dikembalikan penuh                                   |
| Sukses, tetapi token atau kode voucher belum ada                         | Kode ditunggu dan dikirim lewat webhook kedua. Lewat satu jam ditandai untuk admin        |

Member membuka data akun produk digital lewat **Riwayat → detail pesanan → Buka data produk**, atau `POST /api/v1/transactions/delivery`. Data dibaca langsung dari Omnisaku dan tidak disimpan di SakuStok. Audit hanya mencatat siapa yang membuka, kapan, dan jumlah akunnya.

## Monitoring produk

**Admin → Monitoring → Produk dan pemasok** menampilkan kondisi setiap pemasok, jumlah SKU yang siap dijual per merek, pemasok yang sedang melayani tiap SKU, margin, dan alasan bila suatu SKU tidak dapat dijual. Halaman ini membaca data lokal dan tidak menghubungi pemasok.

## Verifikasi pengembangan

Jalankan `npm run build` lalu `/Applications/XAMPP/xamppfiles/bin/php artisan test`. Gunakan DB pengujian MariaDB atau MySQL khusus untuk suite konkurensi, dan Chrome headless untuk suite layar. Jangan arahkan tes ke basis data produksi.

Cakupan baru meliputi level, hitungan rupiah, hak pemulihan, versi formulir kredensial, pemisahan data member, perubahan katalog, peralihan mode API, penyaringan merek dan ukuran kartu setelah font selesai dimuat. Uji pula penerbitan dan kedaluwarsa voucher, callback TriPay yang dikirim ulang, perubahan kurs, dua pengaju dengan bukti identik, keputusan dua admin dan pembaruan saldo saat pop-up masih terbuka. Untuk pemulihan, cocokkan [laporan saldo](rekonsiliasi-saldo.md) sebelum membuka kembali penerimaan dana.
