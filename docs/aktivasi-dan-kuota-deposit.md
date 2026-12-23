# Aktivasi deposit dan kuota tagihan

## Aktivasi terpisah dari order

Deposit menggunakan saklar terpisah dari pembelian. Penerbitan tagihan baru memerlukan mode aplikasi live, penanda basis data yang tidak bertentangan, TriPay live dengan identitas merchant serta kedua kunci valid tanpa spasi, saklar menyala dan sedikitnya satu metode aktif. Saklar bawaan mati. Kredensial order Digiflazz tidak menentukan penerbitan tagihan. Mode testing tidak menerima pembayaran nyata.

Kartu monitoring juga memeriksa riwayat pembayaran, rekonsiliasi dan jadwal. Kurangnya bukti operasional berarti belum terverifikasi. Pemeriksaan baca-saja tidak menginisialisasi penanda mode. Sebelum pembukaan, pastikan penanda yang digunakan dan hasil rekonsiliasi sesuai.

Saklar diubah admin di `GET /admin/deposit/aktivasi` (`POST /admin/deposit/aktivasi`) dengan kata sandi admin saat ini dan alasan 5–200 karakter. Rute berada di grup `can:admin`, jadi member biasa tidak bisa membukanya dan kontrolnya tidak pernah tampil di panel member. Menyalakan saklar ditolak (`503`) bila mode atau kredensial pembayaran belum siap. Setiap perubahan dicatat di `audit_logs` sebagai `deposit.activated` atau `deposit.deactivated` beserta nilai sebelum/sesudah dan alasan, tanpa rahasia.

Mematikan saklar atau seluruh metode menutup reservasi baru. Permintaan yang sudah menyimpan tagihan dapat selesai di gateway setelah jeda. Cocokkan tagihan tersebut di riwayat dan jangan mengulangi pembuatan. Pertahankan konfigurasi pembayaran, callback dan scheduler. Untuk basis data live yang sesuai, rekonsiliasi TriPay yang sudah diaktifkan tetap memeriksa tagihan lama tanpa bergantung pada saklar atau daftar metode. Pembayaran terlambat dan refund dari gateway perlu ditinjau.

## Kuota tagihan aktif

`DEPOSIT_MAX_ACTIVE_INVOICES` (bawaan `3`, `0` = tanpa batas) membatasi jumlah tagihan `unpaid` yang belum kedaluwarsa per member. Sebelum membuat tagihan baru, `DepositService::create()` menutup tagihan member yang sudah lewat tenggat, mengunci baris member, lalu menghitung tagihan aktif. Bila penuh, permintaan ditolak dengan kode `29` (HTTP 429) dan pesan yang menyebut batas serta cara menyelesaikannya. Tagihan `paid`, `expired`, `failed`, atau yang perlu tinjauan tidak memakai kuota.

Penutupan tagihan kedaluwarsa dijalankan di luar transaksi pembuatan, jadi tetap tersimpan walau tagihan baru ditolak. Bila pembuatan di gateway gagal, tagihan tetap dicatat untuk ditinjau (`needs_review`) dan memakai kuota sampai admin menyelesaikannya, karena tagihan di gateway mungkin sudah tercipta.

## Idempotensi

Callback TriPay berulang tetap hanya mengkredit sekali: status tagihan berubah ke `paid` dan mutasi `deposit` hanya dibuat satu kali. Tagihan yang ditutup karena kedaluwarsa tidak pernah dikredit; callback `PAID` yang datang terlambat hanya menandainya `needs_review` untuk diperiksa admin.
