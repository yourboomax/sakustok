# Webhook final reseller

## Penerima

Satu transaksi final menghasilkan satu event `transaction.updated`. Header tambahan `X-SakuStok-Event-Id` berisi UUID yang sama untuk seluruh upaya event itu. Nomor baris pengiriman, nomor job dan token klaim bisa berbeda. Payload tetap `{"data": ...}` dengan field publik. Verifikasi `X-SakuStok-Signature` dengan HMAC-SHA256 atas byte body asli dan secret mode yang tepat sebelum memproses data.

Header tambahan tidak ikut ditandatangani. Gunakan ID event untuk korelasi dan deduplikasi bersama identitas transaksi yang sudah diverifikasi. Simpan batasan unik pada (akun, mode, jenis event, data.trx_id) dan efek bisnis dalam satu transaksi lokal. Ini juga menangani webhook lama tanpa ID. Setelah commit, balas 2xx termasuk untuk duplikat yang cocok. Tinjau konflik data untuk kunci yang sama. Jika perlu memanggil sistem lain, teruskan kunci idempotensi yang konsisten.

Timeout, respons yang hilang, atau proses yang berhenti setelah penerima commit dapat menyebabkan pengiriman ulang. Pengirim tidak menjamin exactly-once di jaringan.

## Operasi dan kompatibilitas

- Hentikan dan pastikan semua worker lama yang memproses webhook sudah keluar. Periksa pengiriman yang sedang berlangsung, buat cadangan, lalu jalankan migrasi `2026_12_19_161111_claim_member_webhook_deliveries` bersama rilis. Jalankan kembali worker dengan kode baru. Hindari campuran versi karena worker lama mengabaikan klaim.
- Empat kolom baru nullable. Riwayat lama tetap utuh. Job lama tetap membawa `deliveryId`. Baris lama yang masih terjadwal mendapat UUID saat diklaim. Hasil sukses lama diperiksa melalui `delivered_at` atau HTTP 2xx. Respons yang hilang sebelum migrasi tidak bisa direkonstruksi. Cocokkan retry lama yang meragukan dengan penerima sebelum melanjutkan.
- Untuk rollback hentikan worker, rekonsiliasi semua klaim dan retry terbuka, simpan bukti termasuk ID event. Kolom tambahan bisa dibiarkan selama rollback kode. Migrasi turun menghapus bukti baru dan identitas deduplikasi. Kode lama kembali rentan pengiriman ganda.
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

Bila tidak ada klaim, cek antrean dan job gagal. Jika proses terputus antara commit dan dispatch, operator dapat mengantrekan ulang ID baris jatuh tempo lewat `App\Jobs\DispatchMemberWebhook::dispatch($id)->onQueue('webhooks')` di konsol aplikasi. Jangan menyetel ulang hasil atau menambah baris manual.

Untuk klaim tertahan, pastikan pengirim **benar-benar berhenti** di semua host, termasuk proses yang terjeda. Waktu tunggu 90 detik tidak membuktikan itu. Ambil `claim_token` terkini untuk ID tersebut secara privat. Jangan memublikasikan token. Jalankan perintah lewat terminal operator tepercaya, dengan ID dan token aktual, dan catat bukti keputusan di catatan operasi.

| Kondisi | Perintah dan hasil |
| --- | --- |
| `post_started_at` kosong | `php artisan webhooks:recover ID TOKEN --sender-stopped` membuka klaim dan mengantrekan baris yang sama. |
| Penanda POST ada dan penerima mengonfirmasi event telah diterapkan | Tambahkan `--received`. Hasil `confirmed` terminal. Waktu konfirmasi disimpan tanpa mengarang status HTTP. |
| Penanda POST ada dan pengiriman ulang aman setelah rekonsiliasi | Tambahkan `--retry-unknown`. Baris lama ditutup sebagai `unknown` dan upaya berikutnya dijadwalkan dengan ID event sama jika anggaran belum habis. Pada upaya kedelapan tidak ada retry lagi. |

Penanda POST dibuat tepat sebelum memanggil transport. Penanda ini tidak membuktikan penerimaan. Jika masih ragu, biarkan klaim tertahan sampai ada keputusan. Perintah memeriksa token, menolak kombinasi opsi yang tidak sesuai, dan mencatat keputusan di `audit_logs` sebagai `webhook.sender_stopped`.

## Regresi

Jalankan `php vendor/bin/phpunit --filter 'WebhookRaceTest|H2hTest'` setelah menyiapkan kunci aplikasi uji dan dependensi. Gunakan SQLite default atau set variabel DB untuk MySQL InnoDB **khusus pengujian yang boleh dihapus seluruhnya**. Tes menjalankan migrasi ulang. Proses PHP kedua memakai koneksi sendiri ke basis data uji yang sama. Kedua transport memakai HTTP fake. Tes menahan A saat POST, memajukan jam B 91 detik atau mengambil job duplikat, serta menghentikan worker sebelum dan sesudah transport tanpa ack.
