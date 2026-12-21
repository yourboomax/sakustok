# Aktivasi deposit dan kuota tagihan

## Aktivasi terpisah dari order

Deposit punya saklar sendiri, tidak lagi menempel pada kesiapan pembelian produk. `TradingMode::depositGatewayReady()` hanya memeriksa mode dan kredensial TriPay; `TradingMode::depositActivated()` membaca saklar `settings.deposits_activation` (nilai `on`/`off`, bawaan **mati** bila belum pernah diatur). Deposit terbuka hanya bila keduanya benar.

Saklar diubah admin di `GET /admin/deposit/aktivasi` (`POST /admin/deposit/aktivasi`) dengan kata sandi admin saat ini dan alasan 5–200 karakter. Rute berada di grup `can:admin`, jadi member biasa tidak bisa membukanya dan kontrolnya tidak pernah tampil di panel member. Menyalakan saklar ditolak (`503`) bila mode atau kredensial pembayaran belum siap. Setiap perubahan dicatat di `audit_logs` sebagai `deposit.activated` atau `deposit.deactivated` beserta nilai sebelum/sesudah dan alasan, tanpa rahasia.

Mematikan saklar hanya menutup pembuatan tagihan baru. Callback untuk tagihan yang sudah terbit tetap diproses dan diselesaikan seperti biasa.

## Kuota tagihan aktif

`DEPOSIT_MAX_ACTIVE_INVOICES` (bawaan `3`, `0` = tanpa batas) membatasi jumlah tagihan `unpaid` yang belum kedaluwarsa per member. Sebelum membuat tagihan baru, `DepositService::create()` menutup tagihan member yang sudah lewat tenggat, mengunci baris member, lalu menghitung tagihan aktif. Bila penuh, permintaan ditolak dengan kode `29` (HTTP 429) dan pesan yang menyebut batas serta cara menyelesaikannya. Tagihan `paid`, `expired`, `failed`, atau yang perlu tinjauan tidak memakai kuota.

Penutupan tagihan kedaluwarsa dijalankan di luar transaksi pembuatan, jadi tetap tersimpan walau tagihan baru ditolak. Bila pembuatan di gateway gagal, tagihan tetap dicatat untuk ditinjau (`needs_review`) dan memakai kuota sampai admin menyelesaikannya, karena tagihan di gateway mungkin sudah tercipta.

## Idempotensi

Callback TriPay berulang tetap hanya mengkredit sekali: status tagihan berubah ke `paid` dan mutasi `deposit` hanya dibuat satu kali. Tagihan yang ditutup karena kedaluwarsa tidak pernah dikredit; callback `PAID` yang datang terlambat hanya menandainya `needs_review` untuk diperiksa admin.
