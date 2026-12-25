# Webhook transaksi reseller

## Mencoba lewat Integrasi API H2H

1. Masuk dengan email terverifikasi dan pilih **Playground sandbox**. Cek saldo tetap Rp1.000.000 dan lihat produk contoh. Semua contoh memakai data bawaan tanpa membaca kunci, URL, pesanan, atau saldo akun.
2. Jalankan transaksi sukses, gagal atau pending. Simulasi langsung menunjukkan hasil skenario. API yang memakai antrean dapat mengembalikan pending dahulu. Tekan **Cek status** untuk memakai referensi yang sama. Lima referensi terakhir tersedia per akun dan sesi. Pending tetap pending dan tidak menghasilkan webhook final.
3. Salin contoh permintaan, respons atau webhook final. Placeholder hanya untuk dokumentasi. Hitung tanda tangan di server sendiri sesuai panduan API. Playground dan transaksi API sandbox tidak mengirim webhook ke luar.
4. Buka **Monitor webhook** untuk melihat percobaan akun di luar playground. Ringkasan menghitung seluruh hasil sesuai mode, waktu pembuatan dan potongan referensi. Filter hasil mempersempit daftar. Waktu ditampilkan dalam WIB. Tanda garis pada HTTP berarti tidak ada kode yang tercatat.
5. Cocokkan percobaan berdasarkan mode dan referensi. **Kirim ulang sekarang** memajukan jadwal terakhir dan dapat mengirim ke URL terdaftar. Gunakan hanya setelah memastikan penerima siap menangani duplikat. Pengiriman yang sudah jatuh tempo, diklaim, dimulai, atau diterima tidak dapat dimajukan. Hubungi dukungan jika antrean tertahan.

## Pemeriksaan admin

Di detail transaksi, bagian **Webhook member** menunjukkan ID event, nomor percobaan, HTTP, hasil, waktu mulai POST, penerimaan dan jadwal dalam WIB. Hanya delapan karakter awal token klaim panjang yang terlihat. Gunakan ID event untuk mencocokkan catatan tanpa membagikan URL atau token lengkap.

**Perlu kirim ulang** menyaring kegagalan HTTP terakhir pada riwayat yang masih tersedia. Bukti penerimaan, klaim aktif, jadwal kirim atau percobaan yang digantikan menutup kandidat. Periksa hasil ambigu di **Semua percobaan**. Konfirmasikan log penerima, terutama untuk data lama yang telah melewati masa retensi. Filter ini hanya membaca data dan tidak mengirim permintaan.

Riwayat dikelompokkan per event. Kegagalan event kedua tetap terlihat walau event pertama sudah diterima. **Kirim ulang event ini** (kata sandi, alasan, tercatat di audit) mengirim ulang satu event dengan ID dan isi yang sama, juga setelah delapan percobaan habis. Event yang sudah diterima tidak dapat dikirim ulang, dan event lain tidak ikut terkirim.

## Penerima

Status final menghasilkan satu event `transaction.updated`. Transaksi yang sama dapat menghasilkan event berikutnya bila datanya diperbarui sesudah final, misalnya SN yang sempat ditahan lalu diverifikasi. Setiap event punya UUID sendiri di header `X-SakuStok-Event-Id`, yang tetap sama untuk seluruh upaya event itu, termasuk kirim ulang oleh admin. Isi event dibekukan saat event dibuat. Nomor baris pengiriman, nomor job dan token klaim bisa berbeda. Payload tetap `{"data": ...}` dengan field publik. Verifikasi `X-SakuStok-Signature` dengan HMAC-SHA256 atas byte body asli dan secret mode yang tepat sebelum memproses data.

**Deduplikasi wajib memakai `X-SakuStok-Event-Id`, bukan hanya `data.trx_id`.** Penerima yang membuang webhook kedua dengan `trx_id` sama akan kehilangan pembaruan SN. Aturan yang disarankan, dalam satu transaksi lokal:

1. Simpan batasan unik pada (akun, mode, ID event). ID yang sudah tersimpan berarti duplikat: jangan proses lagi, balas 2xx.
2. Event baru untuk `data.trx_id` yang sudah dikenal adalah pembaruan data. Efek keuangan (potong stok, kredit pelanggan, refund) tetap hanya sekali per `trx_id` dan status final.
3. Isi SN bila sebelumnya kosong. Jangan mengganti SN yang sudah ada dengan nilai kosong: urutan kedatangan tidak dijamin, sehingga percobaan ulang event pertama dapat tiba sesudah event kedua.
4. Bila ragu, panggil cek status dengan `ref_id` yang sama. Jawabannya selalu keadaan terbaru.

Header ID event tidak ikut ditandatangani. Karena itu efek keuangan tidak boleh bergantung pada ID event saja (aturan 2). Webhook lama tanpa ID event dideduplikasi dengan `trx_id` dan status. Setelah commit, balas 2xx termasuk untuk duplikat yang cocok. Tinjau konflik data untuk kunci yang sama. Jika perlu memanggil sistem lain, teruskan kunci idempotensi yang konsisten.

Timeout, respons yang hilang, atau proses yang berhenti setelah penerima commit dapat menyebabkan pengiriman ulang. Pengirim tidak menjamin exactly-once di jaringan.

## Operasi dan kompatibilitas

- Hentikan dan pastikan semua worker lama yang memproses webhook sudah keluar. Periksa pengiriman yang sedang berlangsung, buat cadangan, lalu jalankan migrasi `2026_12_19_161111_claim_member_webhook_deliveries` bersama rilis. Hindari campuran versi karena worker lama mengabaikan klaim.
- Empat kolom baru nullable. Riwayat lama tetap utuh. Job lama tetap membawa `deliveryId`. Baris lama yang masih terjadwal mendapat UUID saat diklaim. Hasil sukses lama diperiksa melalui `delivered_at` atau HTTP 2xx. Respons yang hilang sebelum migrasi tidak bisa direkonstruksi. Sebelum menjalankan antrean lama, periksa seluruh upaya per transaksi. Pastikan paling banyak satu baris yang masih terjadwal, urutan upaya konsisten, dan tidak ada hasil sukses yang bertentangan atau pengiriman yang masih berlangsung. Bila baris ganda, sudah sukses atau bukti tidak lengkap, tahan job dan cocokkan dengan penerima memakai identitas transaksi, akun dan mode. UUID baru tidak membuktikan event belum pernah diterima.
- Jalankan kembali worker dengan kode baru hanya setelah rekonsiliasi selesai. Bila masih ada kasus ambigu, pastikan job terkait tetap ditahan sebelum melanjutkan antrean lain.
- Sebelum rollback hentikan worker dan penerbit job. Gunakan kode baru untuk merekonsiliasi klaim dan retry terbuka, termasuk job tertunda, sedang direservasi, gagal dan baris tanpa job. Simpan bukti termasuk ID event. Tunda rollback bila masih ada klaim atau hasil ambigu. Jangan menjalankan ulang job usang dengan kode lama. Kolom tambahan bisa dibiarkan selama rollback kode. Migrasi turun ditolak bila ada transaksi dengan lebih dari satu event atau snapshot isi event, karena datanya akan hilang. Kode lama kembali rentan pengiriman ganda.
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

Jalankan `php vendor/bin/phpunit --filter 'RaceDatabaseTest|RaceIsolationTest|WebhookRaceTest|SupplierRaceTest|H2hTest'` secara serial setelah menyiapkan kunci aplikasi uji dan dependensi. Gunakan lingkungan testing tanpa cache konfigurasi, `DB_URL`, `DB_QUEUE_CONNECTION` atau `DB_QUEUE_TABLE`.

- SQLite default memakai berkas sementara untuk webhook dan memori untuk pemasok. Untuk menguji kedua worker lintas proses, siapkan MySQL InnoDB lokal **khusus tes yang boleh dikosongkan seluruhnya**. Verifikasi instans, port, direktori data dan nama skema terlebih dahulu. Tetapkan `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1` (atau `::1` untuk IPv6), `DB_PORT`, `DB_DATABASE` dan akun uji secara eksplisit di lingkungan proses. Jangan gunakan `localhost`, soket, konfigurasi baca/tulis terpisah atau opsi PDO tambahan. Nama host lokal dapat memilih soket dan mengarah ke instans yang berbeda dari TCP.
- Jangan gunakan `--parallel`, `LARAVEL_PARALLEL_TESTING` atau `TEST_TOKEN`. Pengaman menolak penanda itu saat tes konkurensi mulai, sebelum menyiapkan berkas atau koneksi. Runner Laravel dapat mengelola skema bersufiks pada tahap tersendiri sebelum kelas tes dijalankan. Perlindungan ini hanya berlaku untuk tes konkurensi webhook dan pemasok beserta proses anak dan tes sentinel. Tes lain, termasuk `H2hTest`, tetap memerlukan lingkungan terisolasi. Pengaman tidak dapat memastikan bahwa skema lokal yang dipilih memang boleh dihapus.
- `RaceIsolationTest` membuat sentinel SQLite B dan menjalankan dua skenario terlindungi pada A dengan variabel warisan yang menunjuk B. A mengikuti driver uji aktif. Pada MySQL, proses anak pemasok dan webhook memeriksa identitas instans induk. Tes memeriksa hash B dan seluruh isi tabel `jobs` serta `sentinel_jobs`, termasuk `attempts` dan `reserved_at`.
- Kedua transport memakai HTTP fake. Tes webhook menahan pengirim saat POST, memajukan jam pekerja lain 91 detik atau mengambil job duplikat, serta menghentikan worker sebelum dan sesudah transport tanpa ack.
