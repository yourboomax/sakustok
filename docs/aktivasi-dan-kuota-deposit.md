# Aktivasi deposit dan kuota tagihan

## Aktivasi terpisah dari order

Deposit menggunakan saklar terpisah dari pembelian. Penerbitan tagihan baru memerlukan mode aplikasi live, penanda basis data yang tidak bertentangan, TriPay live dengan identitas merchant serta kedua kunci valid tanpa spasi, saklar menyala dan minimal satu metode yang tersedia untuk member terkait. Metode TriPay memiliki pengaturan per kanal. [Binance Pay manual](binance-pay.md) terbatas untuk akun yang kelayakannya telah diperiksa dan memerlukan izin server tersendiri. Saklar bawaan mati. Kredensial order Digiflazz tidak menentukan penerbitan tagihan. Mode testing tidak menerima pembayaran nyata.

Kartu monitoring juga memeriksa riwayat pembayaran, rekonsiliasi dan jadwal. Kurangnya bukti operasional berarti belum terverifikasi. Pemeriksaan baca-saja tidak menginisialisasi penanda mode. Sebelum pembukaan, pastikan penanda yang digunakan dan hasil rekonsiliasi sesuai.

Saklar diubah admin di `GET /admin/deposit/aktivasi` (`POST /admin/deposit/aktivasi`) dengan kata sandi admin saat ini dan alasan 5–200 karakter. Rute berada di grup `can:admin`, jadi member biasa tidak bisa membukanya dan kontrolnya tidak pernah tampil di panel member. Menyalakan saklar ditolak (`503`) bila mode atau kredensial pembayaran belum siap. Setiap perubahan dicatat di `audit_logs` sebagai `deposit.activated` atau `deposit.deactivated` beserta nilai sebelum/sesudah dan alasan, tanpa rahasia.

Mematikan saklar pusat menutup semua reservasi baru. Menutup seluruh kanal TriPay menghentikan penerbitan TriPay saja. Izin Binance Pay dan jeda tagihan manual diatur terpisah. Lihat kedua status di halaman aktivasi. Status publik memakai metode TriPay yang tersedia umum. Permintaan yang sudah menyimpan tagihan dapat selesai di gateway setelah jeda. Cocokkan tagihan tersebut di riwayat dan jangan mengulangi pembuatan. Pertahankan konfigurasi pembayaran, callback dan scheduler. Untuk basis data live yang sesuai, rekonsiliasi TriPay yang sudah diaktifkan tetap memeriksa tagihan lama tanpa bergantung pada saklar atau daftar metode. Pembayaran terlambat dan refund dari gateway perlu ditinjau.

## Kuota tagihan aktif

Hanya nilai persis `0` yang menonaktifkan batas. Gunakan bilangan bulat positif untuk membatasi jumlah tagihan. Nilai kosong, negatif, pecahan, angka di luar rentang integer PHP dan format tidak sah memakai batas bawaan tiga. Setelah mengubah konfigurasi atau memperbarui dari versi lama, bangun kembali cache konfigurasi sesuai prosedur rilis dan cocokkan kuota di halaman aktivasi admin. Cache lama dapat menyimpan angka nol hasil pembacaan yang keliru.

`DEPOSIT_MAX_ACTIVE_INVOICES` (bawaan `3`, `0` = tanpa batas) membatasi jumlah tagihan `unpaid` yang belum kedaluwarsa per member, termasuk tagihan manual yang sudah menerima bukti tepat waktu dan sedang diperiksa. Sebelum membuat tagihan baru, `DepositService::create()` menutup tagihan member yang sudah lewat tenggat, mengunci baris member, lalu menghitung tagihan aktif. Bila penuh, permintaan ditolak dengan kode `29` (HTTP 429) dan pesan yang menyebut batas serta cara menyelesaikannya. Tagihan `unpaid` yang belum jatuh tempo tetap memakai kuota meskipun ditandai `needs_review`, termasuk ketika referensi gateway belum diterima. Tagihan `paid`, `expired`, `failed` dan tagihan yang mencapai tenggat tanpa bukti manual tidak memakai kuota. Bukti yang masuk sebelum tenggat tetap dihitung sampai keputusan final walau batas bayar telah lewat.

Penutupan tagihan kedaluwarsa dijalankan di luar transaksi pembuatan, jadi tetap tersimpan walau tagihan baru ditolak. Bila pembuatan di gateway gagal, tagihan tetap dicatat untuk ditinjau (`needs_review`) karena tagihan di gateway mungkin sudah tercipta. Saat kuota penuh, formulir penerbitan disembunyikan. Periksa riwayat atau hubungi admin. Jangan membayar ulang saat hasil sebelumnya belum pasti. Berakhirnya kuota tidak menghapus penanda tinjauan.

## Idempotensi

Callback TriPay berulang hanya mengkredit satu kali. Status tagihan berubah ke `paid` dan mutasi `deposit` disimpan dalam transaksi yang sama. Tagihan yang ditutup karena kedaluwarsa tidak dikreditkan. Callback `PAID` terlambat hanya menandainya `needs_review`. Pada Binance Pay, pemrosesan bukti, keputusan dua admin dan ID penerimaan yang unik mencegah penggunaan dana masuk berulang.
