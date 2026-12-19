# Webhook final reseller

## Penerima

Satu transaksi final menghasilkan satu event `transaction.updated`. Header tambahan `X-SakuStok-Event-Id` berisi UUID yang sama untuk seluruh upaya event itu. Nomor baris pengiriman, nomor job dan token klaim bisa berbeda. Payload tetap `{"data": ...}` dengan field publik. Verifikasi `X-SakuStok-Signature` dengan HMAC-SHA256 atas byte body asli dan secret mode yang tepat sebelum memproses data.

Header tambahan tidak ikut ditandatangani. Gunakan ID event untuk korelasi dan deduplikasi bersama identitas transaksi yang sudah diverifikasi. Simpan batasan unik pada (akun, mode, jenis event, data.trx_id) dan efek bisnis dalam satu transaksi lokal. Ini juga menangani webhook lama tanpa ID. Setelah commit, balas 2xx termasuk untuk duplikat yang cocok. Tinjau konflik data untuk kunci yang sama. Jika perlu memanggil sistem lain, teruskan kunci idempotensi yang konsisten.

Timeout, respons yang hilang, atau proses yang berhenti setelah penerima commit dapat menyebabkan pengiriman ulang. Pengirim tidak menjamin exactly-once di jaringan.

## Operasi dan kompatibilitas

- Hentikan dan pastikan semua worker lama yang memproses webhook sudah keluar. Periksa pengiriman yang sedang berlangsung, buat cadangan, lalu jalankan migrasi `2026_12_19_161111_claim_member_webhook_deliveries` bersama rilis. Jalankan kembali worker dengan kode baru. Hindari campuran versi karena worker lama mengabaikan klaim.
- Empat kolom baru nullable. Riwayat lama tetap utuh. Job lama tetap membawa `deliveryId`. Baris lama yang masih terjadwal mendapat UUID saat diklaim. Hasil sukses lama diperiksa melalui `delivered_at` atau HTTP 2xx. Respons yang hilang sebelum migrasi tidak bisa direkonstruksi. Sebelum menjalankan antrean lama, periksa seluruh upaya per transaksi. Pastikan paling banyak satu baris yang masih terjadwal, urutan upaya konsisten, dan tidak ada hasil sukses yang bertentangan atau pengiriman yang masih berlangsung. Bila baris ganda, sudah sukses atau bukti tidak lengkap, tahan job dan cocokkan dengan penerima memakai identitas transaksi, akun dan mode. UUID baru tidak membuktikan event belum pernah diterima.
- Sebelum rollback hentikan worker dan penerbit job. Gunakan kode baru untuk merekonsiliasi klaim dan retry terbuka, termasuk job tertunda, sedang direservasi, gagal dan baris tanpa job. Simpan bukti termasuk ID event. Tunda rollback bila masih ada klaim atau hasil ambigu. Jangan menjalankan ulang job usang dengan kode lama. Kolom tambahan bisa dibiarkan selama rollback kode. Migrasi turun menghapus bukti baru dan identitas deduplikasi. Kode lama kembali rentan pengiriman ganda.
- Gunakan antrean asinkron dengan dukungan delay. Reservasi job yang diulang, termasuk replay operator atas job gagal, tetap melewati pemeriksaan klaim, waktu jatuh tempo dan hasil sukses. Tiga kesempatan eksekusi job antrean terpisah dari batas delapan upaya webhook. Backoff dalam menit tetap 1, 5, 15, 60, 360, 360, 360. Replay job sukses tidak memaksa POST baru.
- Klaim mengunci singkat baris upaya transaksi, lalu commit sebelum DNS dan HTTP. Hanya pemilik token yang bisa menandai awal POST dan menyimpan hasil. Tidak ada pengambilalihan karena umur klaim. Job lain bisa selesai tanpa mengirim sementara pengirim pertama masih bekerja.
- `delivered` merekam 2xx, `failed` merekam respons non-2xx, `unknown` mencakup putus koneksi yang tetap mengikuti backoff. `blocked` berarti IP tidak lolos pemeriksaan dan `cancelled` berarti kredensial atau URL tidak lagi sesuai. `superseded` menutup retry usang setelah sukses. Jangan menyimpan body respons, secret atau signature di log.

## Pemulihan setelah gangguan

Pantau keterlambatan di panel operasi. Periksa metadata pada koneksi tepercaya.

```sql
SELECT id, transaction_id, event_id, attempt, next_retry_at, updated_at,
       post_started_at, claim_token IS NOT NULL AS claimed
FROM webhook_deliveries
WHERE next_retry_at IS NOT NULL AND next_retry_at <= CURRENT_TIMESTAMP
ORDER BY next_retry_at;
```

### Baris jatuh tempo tanpa job

Jika proses mati antara commit dan dispatch, periksa koneksi antrean aplikasi dan worker, nama antrean `webhooks`, job tertunda, yang direservasi dan gagal. Cocokkan `deliveryId` secara privat tanpa menyalin payload ke log. Pastikan jam DB dan jam aplikasi sejalan. Tahan worker selama pemeriksaan bila perlu. Jangan mengantrekan ulang jika job masih ada.

Untuk satu baris jatuh tempo yang belum diklaim, pastikan tidak ada penanda POST, upaya aktif lain, status sukses sebelumnya atau bukti ambigu. Periksa juga prasyarat data lama di atas. Gunakan ID **baris webhook** sebagai `$id` di konsol aplikasi tepercaya, di luar transaksi, dengan antrean asinkron yang benar. Kirim segera melalui bus agar tidak bergantung pada waktu penghancuran objek `PendingDispatch`.

```php
$jobId = \Illuminate\Support\Facades\Bus::dispatch(
    (new \App\Jobs\DispatchMemberWebhook($id))->onQueue('webhooks')
);
```

Pada driver database, cek ID job yang dikembalikan pada tabel antrean yang dikonfigurasi. Sebelum worker mengambilnya, `queue` harus `webhooks`, `attempts` nol dan `reserved_at` kosong. Pada driver lain gunakan alat pemantauan antrean yang sesuai. Setelah worker berjalan, periksa hasil di baris pengiriman dan jadwal retry. Bila job sudah hilang, periksa hasil, klaim dan job gagal sebelum mengambil tindakan lain. Jangan menyetel ulang hasil atau menambah baris manual.

### Klaim tertahan

Untuk klaim tertahan, pastikan pengirim **benar-benar berhenti** di semua host, termasuk proses yang terjeda. Waktu tunggu 90 detik tidak membuktikan itu. Ambil `claim_token` terkini untuk ID tersebut secara privat. Jangan memublikasikan token. Jalankan perintah lewat terminal operator tepercaya, dengan ID dan token aktual, dan catat bukti keputusan di catatan operasi.

| Kondisi | Perintah dan hasil |
| --- | --- |
| `post_started_at` kosong | `php artisan webhooks:recover ID TOKEN --sender-stopped` membuka klaim dan mengantrekan baris yang sama. |
| Penanda POST ada dan penerima mengonfirmasi event telah diterapkan | Tambahkan `--received`. Hasil `confirmed` terminal. Panel anggota menampilkan waktu konfirmasi UTC tanpa mengarang status HTTP. |
| Penanda POST ada dan pengiriman ulang aman setelah rekonsiliasi | Tambahkan `--retry-unknown`. Baris lama ditutup sebagai `unknown` dan upaya berikutnya dijadwalkan dengan ID event sama jika anggaran belum habis. Pada upaya kedelapan tidak ada retry lagi. |

Penanda POST dibuat tepat sebelum memanggil transport. Penanda ini tidak membuktikan penerimaan. Jika masih ragu, biarkan klaim tertahan sampai ada keputusan. Perintah memeriksa token, menolak kombinasi opsi yang tidak sesuai, dan mencatat keputusan di `audit_logs` sebagai `webhook.sender_stopped`.

## Regresi

Jalankan `php vendor/bin/phpunit --filter 'RaceIsolationTest|WebhookRaceTest|SupplierRaceTest|H2hTest'` setelah menyiapkan kunci aplikasi uji dan dependensi. Gunakan lingkungan testing tanpa cache konfigurasi, `DB_URL`, `DB_QUEUE_CONNECTION` atau `DB_QUEUE_TABLE`. Gunakan SQLite default atau tetapkan `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT`, `DB_DATABASE` dan akun lokal untuk MySQL InnoDB **khusus pengujian yang boleh dihapus seluruhnya**. Tes menjalankan migrasi ulang. Proses PHP kedua memakai koneksi sendiri ke basis data uji yang sama. Kedua transport memakai HTTP fake. Tes menahan A saat POST, memajukan jam B 91 detik atau mengambil job duplikat, serta menghentikan worker sebelum dan sesudah transport tanpa ack.
