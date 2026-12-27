# SakuStok H2H dan Omnisaku

Panduan untuk pengelola SakuStok. Aturan bisnis mengikuti keputusan pemilik pada 27 Desember 2026. Penerapan di kode dapat diuji secara lokal. Aktivasi akun pemasok, pembayaran dan transaksi produksi adalah langkah operasional tersendiri.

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

Buka **Admin → Pengaturan → Harga H2H per merek**. Pilih merek, isi kedua tarif, lalu konfirmasi dengan kata sandi admin. Tarif dihitung dari modal pemasok dalam satuan 0,01 persen. Aturan SakuStok disimpan terpisah dari harga jual Omnisaku. Tarif awal produksi untuk Mobile Legends adalah Basic 3% dan Spesial 2%. Tarif berubah saat sinkronisasi berikutnya untuk produk yang tidak dikunci. Mengisi kedua tarif dengan nol mengembalikan penghitungan berbasis margin rupiah.

```text
tambahan = maksimum(margin minimum SKU, pembulatan ke atas(modal × poin tarif / 10.000))
harga    = modal + tambahan
```

|     Modal | Margin minimum |  Basic 3% | Spesial 2% |
| --------: | -------------: | --------: | ---------: |
| Rp100.000 |          Rp500 | Rp103.000 |  Rp102.000 |
|  Rp19.000 |            Rp0 |  Rp19.570 |   Rp19.380 |
|  Rp19.000 |          Rp500 |  Rp19.570 |   Rp19.500 |

Perubahan harga manual pada SKU menghapus nominal Spesial lama agar harga yang kedaluwarsa tidak terjual. SKU tanpa nominal Spesial memakai harga Basic. Sinkronkan kembali untuk menghitung keduanya. SKU terkunci mempertahankan pengaturan manual. Periksa harga, batas modal, serta ketersediaan kedua level sebelum membuka transaksi. API dan CSV memakai harga level yang berlaku untuk pesanan API akun tersebut. Simpan cache per akun dan lingkungan. Arti setiap kolom dijelaskan di [OpenAPI](openapi.yaml).

## Pemetaan menu

[Peta 37 tujuan navigasi dan 11 pintasan layanan](menu-reseller.md) memuat letak setiap fungsi, pembatasan pemeriksaan VIPayment dan halaman SakuStok yang sepadan. Tiga tujuan di akun referensi mengalihkan pengguna. Transfer, pembuatan dan penukaran voucher mengikuti aturan SakuStok sendiri.

- **Premium** diberikan admin terpisah dari level harga. Transfer dan voucher hanya ditujukan kepada downline langsung yang sudah menyetujui hubungan. Akses pengiriman global nonaktif secara bawaan.
- **Deposit** menawarkan rincian biaya dan persetujuan saldo yang tidak dapat ditarik. QRIS dan VA dibuka dalam pop-up SakuStok. [Panduan deposit](deposit.md) menjelaskan perhitungan dan pemantauan callback.
- **Binance Pay** merupakan metode manual terbatas. [Panduan operasional](binance-pay.md) menjelaskan prasyarat, pembaruan kurs, konfirmasi bukti oleh dua admin dan penanganan tagihan yang sudah terbit. Bawaan nonaktif.
- **Sosial Media** mendukung SKU tetap dari katalog yang dipetakan admin. Peringkat dan monitoring memakai data toko sendiri. Cek region MLBB memerlukan layanan yang diaktifkan secara terpisah. Pengajuan website masuk ke tiket bantuan.

## Satu akun Digiflazz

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

## Produk digital dari Omnisaku

SakuStok menjual produk digital milik Omnisaku. Omnisaku tetap menyiapkan dan mengirim barangnya. Modalnya sama dengan modal asli di Omnisaku, tanpa margin antaraplikasi. Harga jual ke member ditentukan di panel SakuStok.

Kuncinya terpisah dari kunci Digiflazz, VIP Payment dan kunci API member. Berkas kunci dibuat panel owner Omnisaku di folder privat server. SakuStok hanya menyimpan lokasinya dan membaca ulang berkas itu pada setiap permintaan. Jangan menyalin isinya ke `.env`, obrolan atau repositori.

1. Owner Omnisaku membuka **API Privat SakuStok** dan memilih **Generate API** satu kali. Kunci uji dan kunci nyata dibuat sekaligus, IP server diisi dari menu API Reseller, dan jalurnya langsung aktif. Tidak ada saldo atau batas belanja yang perlu disiapkan.
2. Di server SakuStok, atur `OMNISAKU_DIGITAL_MODE=sandbox` dan `OMNISAKU_DIGITAL_KEYS` ke folder kunci tersebut. Mode menentukan kunci yang dipakai: `sandbox` hanya menyentuh data buatan, sedangkan `live` memesan barang sungguhan. Folder harus berizin 0700, berkas 0600, dan keduanya milik akun sistem yang sama.
3. Jalankan `php artisan config:cache` lalu `php artisan h2h:omnisaku-check`. Perintah ini memakai paket dan target uji resmi Omnisaku. Tidak ada transaksi, saldo atau katalog SakuStok yang berubah. Semua baris harus **Lolos**.
4. Ubah `OMNISAKU_DIGITAL_MODE=live`, jalankan `php artisan config:cache` dan `php artisan h2h:sync --source=omnisaku`. Impor penawaran dari **Admin → Katalog pemasok → Omnisaku**. Produk baru nonaktif sampai Anda memeriksa nama, format tujuan dan harganya.

Untuk menghentikan pesanan baru, nonaktifkan dulu SKU digitalnya di panel SakuStok dan tunggu pesanan yang diproses selesai. Setelah itu baru atur mode ke `off` atau pilih **Matikan** di panel Omnisaku. Keduanya juga menutup pembacaan status, jadi pesanan yang belum selesai akan tertahan sampai jalurnya dibuka lagi. VIP Payment berbeda: `VIPRESELLER_ENABLED=false` hanya menutup pesanan baru.

| Kejadian                                                                 | Yang dilakukan SakuStok                                                                   |
| ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------- |
| Omnisaku menolak kiriman pertama, misalnya stok habis atau harga berubah | Dana member kembali sekali                                                                |
| Koneksi putus, galat server, atau jalur dimatikan setelah kiriman        | Tetap diproses dan statusnya dibaca memakai referensi yang sama                           |
| Omnisaku menyatakan referensi belum tercatat dalam 15 menit pertama      | Isi yang sama dikirim lagi. Referensi yang sama tidak pernah dipotong dua kali            |
| Lewat 15 menit                                                           | Ditandai untuk admin. Status layanan publik tidak berubah bila Omnisaku sudah menerimanya |
| Omnisaku menyatakan gagal                                                | Dana member kembali setelah modalnya dikembalikan penuh                                   |

Member membuka data akun lewat **Riwayat → detail pesanan → Buka data produk**, atau `POST /api/v1/transactions/delivery`. Data dibaca langsung dari Omnisaku dan tidak disimpan di SakuStok. Audit hanya mencatat siapa yang membuka, kapan, dan jumlah akunnya.

## Monitoring produk

**Admin → Monitoring → Produk dan pemasok** menampilkan kondisi setiap pemasok, jumlah SKU yang siap dijual per merek, pemasok yang sedang melayani tiap SKU, margin, dan alasan bila suatu SKU tidak dapat dijual. Halaman ini membaca data lokal dan tidak menghubungi pemasok.

## Verifikasi pengembangan

Jalankan `npm run build` lalu `/Applications/XAMPP/xamppfiles/bin/php artisan test`. Gunakan DB pengujian MariaDB atau MySQL khusus untuk suite konkurensi, dan Chrome headless untuk suite layar. Jangan arahkan tes ke basis data produksi.

Cakupan baru meliputi level, hitungan rupiah, hak pemulihan, versi formulir kredensial, pemisahan data member, perubahan katalog, peralihan mode API, penyaringan merek dan ukuran kartu setelah font selesai dimuat. Uji pula penerbitan dan kedaluwarsa voucher, callback TriPay yang dikirim ulang, perubahan kurs, dua pengaju dengan bukti identik, keputusan dua admin dan pembaruan saldo saat pop-up masih terbuka. Untuk pemulihan, cocokkan [laporan saldo](rekonsiliasi-saldo.md) sebelum membuka kembali penerimaan dana. Lihat [aset dan tipografi beranda](aset-beranda-h2h.md).
