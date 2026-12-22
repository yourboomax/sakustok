# Deposit TriPay

Deposit closed-payment dibuka melalui browser member terverifikasi. Mode live ditetapkan hanya ketika `DIGIFLAZZ_DRIVER=digiflazz`, `DIGIFLAZZ_TESTING=false`, `TRIPAY_LIVE=true`, dan kredensial TriPay lengkap; semua syarat diperiksa sebelum membuat tagihan. `mock` lokal memberi saldo simulasi di basis data terpisah, tanpa koneksi pembayaran. Jangan gunakan saldo atau database demo pada mode live.

Urutan callback di `POST /api/callbacks/tripay`: verifikasi HMAC-SHA256 atas body mentah melalui `X-Callback-Signature` dan event, cocokkan referensi/metode/nominal/fee, pastikan pembayaran tertutup dan belum kedaluwarsa, lalu transaksikan perubahan status dan ledger. Callback berulang tidak menambah saldo lagi. Pembayaran telat, refund, dan callback konflik ditahan untuk review. Biaya pelanggan dibebankan di atas deposit supaya nominal bersih masuk ke ledger sama dengan saldo yang dikreditkan. Autentikasi, validasi, idempotensi dan kedaluwarsa wajib diuji sebelum penggunaan production.

Untuk penggunaan nyata, konfirmasikan field, penandatanganan, channel, biaya, expiry, status, dan URL webhook dengan kontrak resmi di akun merchant. Data uji tidak mewakili keberhasilan pembayaran live.

## Metode untuk tagihan baru

Di **Admin → Pengaturan → Metode deposit**, pilih status setiap metode, masukkan kata sandi admin, lalu tekan **Simpan metode deposit**. Kode dan nama metode mengikuti `h2h.tripay.methods` di `config/h2h.php`. Secara bawaan semua metode terdaftar aktif. Panel hanya dapat menonaktifkan atau memulihkan metode tersebut. Perubahan tersimpan bersama catatan sebelum dan sesudah di log audit `deposit.methods.updated`.

Pengaturan ini tidak menyalakan saklar aktivasi deposit atau mengubah kredensial dan harga. Jika semua metode nonaktif, member tidak bisa membuat tagihan baru. Tagihan yang sudah terbit tetap mengikuti metode dan tenggat asal untuk pembayaran lanjutan, callback, dan rekonsiliasi.

## Masa berlaku tagihan

Atur `DEPOSIT_EXPIRY_MINUTES` di `.env` untuk menentukan masa berlaku tagihan baru. Contohnya, `DEPOSIT_EXPIRY_MINUTES=30` memberi waktu 30 menit sejak tagihan dibuat. Gunakan bilangan bulat 10–1440 menit. Jika nilai kosong, tidak valid, atau di luar rentang, aplikasi memakai 60 menit. Jika konfigurasi di-cache, bangun ulang cache dengan `php artisan config:cache` setelah perubahan.

Tenggat yang dikirim ke TriPay tetap tersimpan pada setiap tagihan. Perubahan konfigurasi tidak mengubah tagihan lama. Halaman deposit dan riwayat menampilkan sisa waktu beserta batas pembayaran dalam WIB. Saat tenggat tercapai, tautan **Bayar** hilang dan tagihan berhenti memakai kuota `DEPOSIT_MAX_ACTIVE_INVOICES`. Pembayaran terlambat memerlukan tinjauan admin dan tidak menambah saldo otomatis.

## Melanjutkan pembayaran

Tautan halaman bayar disimpan pada `deposits.checkout_url` saat tagihan dibuat. Di riwayat deposit, tagihan `unpaid` yang belum kedaluwarsa menampilkan tautan **Bayar** ke `GET /deposit/{deposit}/lanjutkan`. Rute ini hanya mengalihkan member pemilik tagihan ke halaman bayar yang sama; tidak ada tagihan baru, tidak ada perubahan saldo, dan penyelesaian dilakukan melalui callback atau [rekonsiliasi terjadwal opsional](rekonsiliasi-tripay.md). Tagihan yang sudah dibayar, kedaluwarsa, ditahan review, dibuat di mode lain, atau dimiliki akun lain ditolak. Hanya tautan `https://tripay.co.id/` yang pernah diterima driver yang boleh dialihkan.
