# Pemeriksaan pengiriman yang terputus

Saat memperbarui versi, hentikan dan pastikan seluruh pengirim, poller dan penangan callback lama sudah selesai sebelum menjalankan migrasi dan mengaktifkan versi baru. Kode lama tidak mengenali izin kirim. Jangan melakukan rollback skema selama ada pengiriman aktif.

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
3. Hanya sesudah verifikasi dan usia pesanan melewati 900 detik, operator dapat menjalankan `php artisan h2h:settle-stopped TRX_ID TOKEN --sender-stopped` untuk satu pesanan. Perintah menolak token usang, konflik, debit tidak cocok dan bukti belum final. Tidak ada POST ke pemasok atau failover. Setelah berhasil, cocokkan status akhir, mutasi, satu jadwal webhook bila dikonfigurasi dan audit `transaction.sender_stopped`.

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

Jalankan `php vendor/bin/phpunit --filter SupplierRaceTest` dalam lingkungan testing. SQLite memori memakai satu koneksi. Untuk balapan dua koneksi, gunakan database MySQL khusus uji yang boleh dikosongkan dan arahkan variabel DB testing ke sana. Tes menjalankan migrasi ulang, menunda pengirim pada peristiwa komit, lalu memproses callback bertanda tangan melalui koneksi kedua. HTTP pemasok dipalsukan dan antrean webhook hanya dicatat.
