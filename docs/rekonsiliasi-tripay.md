# Rekonsiliasi deposit TriPay

## Kontrak

Rujukan [API Developer Guide TriPay](https://tripay.co.id/developer), bagian Closed Payment (Request Transaksi dan Detail Transaksi) serta Callback, diperiksa 20 Desember 2026. Detail memakai GET https://tripay.co.id/api/transaction/detail dengan query `reference` dari gateway_ref dan Authorization Bearer API key merchant. Redirect dilarang. URL sandbox resmi memakai /api-sandbox/transaction/detail. SakuStok hanya membuka deposit nyata di live sehingga pembaca tidak mengirim kunci ke sandbox. Pengujian memakai Http::fake.

Contoh detail menampilkan reference, merchant_ref, customer_email, payment_method, expired_time dan paid_at berupa detik Unix (contoh paid_at berupa string). Tidak ada jaminan field mode, kode merchant, ID user lokal atau is_closed_payment pada detail. Identitas merchant bergantung pada kunci dan endpoint, ditambah kedua referensi unik dari tagihan closed lokal. Cocokkan email akun terverifikasi yang aktif dan kunci ulang pemilik. Perubahan email memerlukan tinjauan. Callback tetap melalui validasi event, HMAC body mentah dan is_closed_payment.

Sesuai kontrak create di TripayDriver dan contoh detail, amount adalah total tagihan, total_fee = fee_customer + fee_merchant dan amount_received = amount − total_fee. Kebijakan lokal lebih ketat. Untuk Rp50.000 dengan fee_customer Rp500, amount wajib 50500, fee_merchant 0, total_fee 500, amount_received 50000. Semua integer. Detail payment_method dan amount dipetakan ke payment_method_code dan total_amount pada penyelesaian bersama. PAID sebelum batas lokal saja yang dapat dikreditkan. UNPAID menunggu, FAILED dan EXPIRED menutup tanpa kredit. REFUND, konflik final dan bukti tidak lengkap masuk tinjauan. Konfirmasikan kontrak channel dan pembebanan biaya merchant sebelum rilis. Simulasi tidak membuktikan pembayaran produksi.

## Operasi

1. Terapkan migrasi aditif dengan `php artisan migrate` sesuai proses rilis, biarkan TRIPAY_RECONCILE=false (default). Pastikan cache lock bersama dan scheduler `php artisan schedule:run` tiap menit. Mode DB settings.trading_mode harus sudah live. Perintah tidak menginisialisasi mode.
2. Hanya di lingkungan pembayaran yang sudah disetujui, periksa syarat TradingMode::depositsEnabled termasuk DIGIFLAZZ_DRIVER=digiflazz, DIGIFLAZZ_TESTING=false, kredensial transaksi dan callback lengkap, TRIPAY_LIVE=true, TRIPAY_MERCHANT_CODE, TRIPAY_API_KEY dan TRIPAY_PRIVATE_KEY merchant yang sama. Jangan salin rahasia ke argumen atau log.
3. Jeda penjadwalan perintah ini sebelum pratinjau pertama. Setelah otorisasi aktifkan TRIPAY_RECONCILE=true dan muat ulang cache konfigurasi. Jalankan `php artisan tripay:reconcile --dry-run --limit=5`. Ini melakukan GET nyata jika aktif, tanpa mengubah deposit, ledger atau penghitung. Periksa hasil remote dan review sebelum melanjutkan jadwal atau menjalankan `php artisan tripay:reconcile`.
4. Default 10, batas 1–25 per proses, lock cache 300 detik, timeout koneksi 2 detik dan total 5 detik per GET. Tagihan berumur minimal 5 menit, jeda minimal 5 menit, maksimum 15 pemeriksaan. Timeout, 429 atau 5xx hanya dicoba ulang jika masih dalam dua pemeriksaan pertama. Setelah jatuh tempo, satu cek susulan dalam 24 jam termasuk tagihan yang sudah ditutup scheduler lokal, dengan retry terbatas bila koneksi gagal. Callback tetap dapat datang sewaktu-waktu.

## Pemulihan

Jalankan `php artisan tripay:reconcile --review --limit=25` untuk melihat jumlah kasus live, ID, status, jumlah pemeriksaan, hasil terakhir dan waktu. Laporan lokal ini tetap tersedia saat sakelar mati dan tidak menghubungi TriPay.

Cari ID deposit dan kode hasil di ringkasan CLI atau log tripay.reconcile, lalu periksa /admin/deposit?review=1. checked_at, check_count dan check_result menyimpan pemeriksaan terakhir. Untuk network atau unavailable periksa konektivitas dan kuota. Untuk invalid_response periksa izin API dan kontrak. Untuk identity, account, changed, ledger, amount, payment_time atau review-paid cocokkan tagihan merchant, waktu, pemilik, kedua referensi, biaya dan mutasi deposit. Periksa juga tagihan tanpa referensi atau lebih lama dari jendela otomatis secara manual. Jangan membuat tagihan pengganti saat status belum jelas.

Catat alasan melalui panel admin. Penyelesaian tinjauan tidak mengubah saldo dan hanya tersedia setelah status final. Bila perlu koreksi gunakan prosedur koreksi admin yang diaudit setelah memastikan tidak ada kredit ganda. Untuk menghentikan polling nonaktifkan sakelar dan segarkan cache konfigurasi, tunggu proses berjalan selesai. Callback dan expiry tetap aktif. Jika membatalkan migrasi, arsipkan hasil dahulu dan kembalikan kode yang bergantung pada kolom pemeriksaan.
