# Pemeriksaan pengiriman yang terputus

Saat memperbarui versi, hentikan dan pastikan seluruh pengirim, poller dan penangan callback lama sudah selesai sebelum menjalankan migrasi dan mengaktifkan versi baru. Kode lama tidak mengenali izin kirim. Jangan melakukan rollback skema selama ada pengiriman aktif.

## Cek ulang Digiflazz dan callback

Menurut [Cek Status](https://developer.digiflazz.com/api/buyer/cek-status/) dan [Topup](https://developer.digiflazz.com/api/buyer/topup/), cek prabayar mengirim topup dengan referensi semula. Digiflazz memperingatkan risiko duplikasi di bawah satu menit dan transaksi baru setelah 90 hari. Kedua halaman tidak menjanjikan pemrosesan tepat sekali per Buyer dan referensi. Pertahankan jeda sejak akhir I/O, batas umur lokal 89 hari untuk cek admin dan batas 15 menit untuk poll.

Setiap pengiriman Digiflazz, termasuk POST pertama seller cadangan, memakai kunci yang sama **per pesanan** dengan penangan callback. Jika seller A sebelumnya gagal 02 lalu mengirim sukses 00 sebelum POST seller B, konflik yang telah tersimpan membatalkan POST B. Jika B sudah mulai dikirim, simpan juga hasil B. Kedua kasus memerlukan pemeriksaan manual tanpa refund otomatis.

1. Pengirim menyimpan token dan melepas transaksi DB. Sesudah Laravel menyiapkan permintaan, pengirim mengambil kunci sesi, membaca ulang token, upaya, Buyer, konflik dan umur dari basis data utama. Bila callback sudah menyimpan hasil final, cek dibatalkan sebelum mencapai transport. Pemilik token menyelesaikan pesanan memakai bukti yang tersimpan.
2. Bila pengirim memperoleh kunci dahulu, callback menunggu di luar transaksi DB. Pengirim mempertahankan kunci melewati pembacaan terakhir sampai transport melaporkan setidaknya satu byte terunggah. Callback kemudian dapat menyimpan bukti sebelum respons tiba. Bila transport tidak melaporkan progres, kunci dilepas saat keluar dari pengiriman, termasuk saat gagal. Tidak ada transaksi DB yang ditahan selama HTTP.
3. Callback mengambil kunci sebelum memasuki transaksi penerimaan, menahannya selama retry dan melepasnya sesudah komit atau kegagalan. Waktu datangnya paket ke server tidak menentukan urutan. Permintaan yang sudah mulai diunggah tidak dapat ditarik kembali.

### Bila sesi penulis berubah

- Setelah BEGIN dan saat retry transaksi, penangan callback memeriksa kepemilikan kunci sebelum menyentuh baris pesanan. Jika Laravel mengganti sesi, akhiri transaksi kosong lalu ambil ulang kunci di luar transaksi. Maksimal tiga kali pengambilan. Bila kepemilikan tetap tidak terbukti, callback gagal tanpa pengakuan sukses.
- Pengirim memeriksa kepemilikan sesudah pembacaan terakhir. Pada MySQL, PDO yang sama juga harus membuktikan bahwa pemilik kunci adalah ID koneksinya. Kegagalan pemeriksaan membatalkan pengiriman. Sesi masih dapat hilang sesudah pemeriksaan ini dan sebelum unggahan.
- Kegagalan melepas kunci saat progres atau setelah respons tidak membatalkan transfer atau menimpa hasil. Aplikasi membuang koneksi lama yang bermasalah. Bukti final yang cocok tetap diproses sesuai aturan konflik. Jika permintaan sudah diserahkan ke transport dan pelepasan gagal tanpa bukti final, pesanan tetap pending dengan `needs_review` dan `send_token`. Jangan kirim ulang atau refund. Tunggu bukti final, pastikan pengirim berhenti dan gunakan prosedur pemulihan di bawah. Jika DB tidak dapat dihubungi untuk menyimpan hasil, periksa semua token tersisa walaupun tanda tinjauan belum sempat disimpan.

### Operasi dan batas jaminan

- Tidak ada migrasi baru. Gunakan skema dengan token pengiriman. Sebelum mengganti versi atau kembali ke versi sebelumnya, hentikan pengirim, pastikan proses lama selesai, dan periksa token tertinggal. Ganti semua penangan callback dan worker secara konsisten. Versi lama dapat melewati kunci ini.
- MySQL/InnoDB dan MariaDB memerlukan satu server penulis dan koneksi sesi tetap nonpersisten dengan dukungan `GET_LOCK`. Batas tunggu 20 detik tidak menghapus kunci yang dipegang proses lain. Jika gagal mengambil kunci, permintaan gagal dan callback tidak diakui sukses. Pantau kegagalan callback, cocokkan dengan laporan pemasok dan jangan mengandalkan pengulangan dari pemasok. PostgreSQL memakai advisory lock sesi. Pool yang menukar sesi antarpernyataan tidak didukung.
- SQLite berkas memerlukan satu jalur bersama yang dapat ditulis dan mendukung `flock`. Hingga 256 berkas kunci digunakan kembali di samping DB sehingga pesanan berbeda dapat saling menunggu. Jangan hapus berkas saat layanan aktif. SQLite memori hanya untuk satu koneksi uji.
- Proses yang mati melepaskan kunci saat sesi atau berkas ditutup. Token tetap tersimpan. Kehilangan sesi secara paksa, failover DB atau partisi jaringan saat worker masih hidup dapat memutus eksklusi sebelum unggahan. Jangan memutus sesi untuk membuka kunci. Jika terjadi gangguan, hentikan pengirim dan rekonsiliasi setiap referensi yang terdampak sebelum melanjutkan. Tidak ada komit atomik bersama antara DB dan Digiflazz, dan progres unggahan tidak membuktikan penerimaan pemasok.

## Pesanan dengan izin kirim

Pemilihan upaya dan pengisian `transactions.send_token` terjadi dalam satu transaksi. Callback dapat menyimpan hasil upaya selama pengiriman. Penyelesaian pesanan, refund dan penjadwalan webhook menunggu izin dilepas. Izin tidak kedaluwarsa otomatis. Worker yang tertunda masih dapat melanjutkan POST.

Untuk pemeriksaan hanya-baca, batasi akses ke operator yang berwenang.

```sql
SELECT t.trx_id, t.send_token, t.created_at, t.needs_review, a.id, a.result
FROM transactions t
LEFT JOIN transaction_attempts a ON a.transaction_id = t.id
WHERE t.status = 'pending' AND t.send_token IS NOT NULL
ORDER BY t.id, a.id
```

1. Pastikan proses pengirim yang terkait telah **berhenti permanen** pada semua host terkait. Bila identitas pengirim tidak pasti, hentikan dan verifikasi seluruh pengirim sebelum melanjutkan. Flag CLI merupakan pernyataan operator. Usia antrean, timeout dan kehilangan koneksi DB tidak membuktikan proses mati.
2. Cocokkan referensi, Buyer, tujuan, SKU, hasil pemasok, debit dan riwayat upaya. Bila bukti final belum tersimpan, tunggu callback sah atau eskalasi untuk rekonsiliasi manual. Jangan menghapus token, mengulang topup, atau mengubah saldo.
3. Hanya sesudah verifikasi dan usia pesanan melewati 900 detik, operator dapat menjalankan `php artisan h2h:settle-stopped TRX_ID TOKEN --sender-stopped --actor=ID_ADMIN --reason="..." --otp=KODE` untuk satu pesanan. Perintah menolak token usang, konflik, debit tidak cocok dan bukti belum final. Tidak ada POST ke pemasok atau failover. Setelah berhasil, cocokkan status akhir, mutasi, satu jadwal webhook bila dikonfigurasi dan audit `transaction.sender_stopped`.

## Konflik dan upaya lama

Audit lama dengan `rejected=pending` tidak membedakan keterlambatan 03, timeout dan data yang tidak cocok. Pertahankan riwayat untuk pemeriksaan manual. Jangan menghapus konflik secara massal atau menganggap penolakan cek sebagai bukti transaksi asal gagal. Upaya live tanpa identitas Buyer terikat tidak boleh dikirim ulang.

```sql
SELECT DISTINCT t.trx_id, t.created_at
FROM transactions t JOIN audit_logs l ON l.subject_id = t.id
WHERE t.status = 'pending' AND l.subject_type = 'transaction'
  AND l.action = 'transaction.conflict'
```

Rujukan Digiflazz mengenai [cek status prabayar](https://developer.digiflazz.com/api/buyer/cek-status/) dan [kode respons serta pembentukan transaksi](https://developer.digiflazz.com/api/buyer/response-code/).

## Uji terisolasi

Jalankan `php vendor/bin/phpunit --filter SupplierRaceTest` secara serial dalam lingkungan testing. Ikuti [prasyarat isolasi tes konkurensi](webhook-reseller.md#regresi), termasuk alamat loopback TCP dan port eksplisit untuk MySQL. SQLite memori memakai satu koneksi. Untuk tes lintas proses gunakan MySQL InnoDB khusus uji yang boleh dikosongkan dan arahkan variabel DB testing ke sana. Tes menjalankan migrasi ulang dan memerlukan PHP CLI dengan `proc_open` serta akses ke daftar proses milik akun DB uji. HTTP pemasok dipalsukan dan antrean webhook hanya dicatat.

- Filter `callback_wins_before_transport` menyisipkan callback bertanda tangan sesudah pembacaan konflik dan pada `RequestSending`. Sesudah callback komit, total tetap satu POST awal dan satu debit. RC 54 menghasilkan satu refund dan RC 00 tanpa refund. Keduanya menjadwalkan satu webhook.
- Filter `sender_holds_lock` mengamati proses callback MySQL menunggu kunci sesudah SELECT terakhir. Progres unggahan nol belum membuka kunci. Sesudah progres positif, callback komit sebelum respons palsu dikembalikan. Total dua POST dengan referensi sama termasuk POST awal.
- Filter `check_interrupted_before_upload` menghentikan proses pengirim MySQL di dalam transport palsu sebelum progres. Callback kemudian dapat menyimpan bukti. Poll dan cek admin tetap dibatasi token hingga pemulihan operator.
