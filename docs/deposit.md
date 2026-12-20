# Deposit TriPay

Deposit closed-payment dibuka melalui browser member terverifikasi. Mode live ditetapkan hanya ketika `DIGIFLAZZ_DRIVER=digiflazz`, `DIGIFLAZZ_TESTING=false`, `TRIPAY_LIVE=true`, dan kredensial TriPay lengkap; semua syarat diperiksa sebelum membuat tagihan. `mock` lokal memberi saldo simulasi di basis data terpisah, tanpa koneksi pembayaran. Jangan gunakan saldo atau database demo pada mode live.

Urutan callback di `POST /api/callbacks/tripay`: verifikasi HMAC-SHA256 atas body mentah melalui `X-Callback-Signature` dan event, cocokkan referensi/metode/nominal/fee, pastikan pembayaran tertutup dan belum kedaluwarsa, lalu transaksikan perubahan status dan ledger. Callback berulang tidak menambah saldo lagi. Pembayaran telat, refund, dan callback konflik ditahan untuk review. Biaya pelanggan dibebankan di atas deposit supaya nominal bersih masuk ke ledger sama dengan saldo yang dikreditkan. Autentikasi, validasi, idempotensi dan kedaluwarsa wajib diuji sebelum penggunaan production.

Untuk penggunaan nyata, konfirmasikan field, penandatanganan, channel, biaya, expiry, status, dan URL webhook dengan kontrak resmi di akun merchant. Data uji tidak mewakili keberhasilan pembayaran live.

## Melanjutkan pembayaran

Tautan halaman bayar disimpan pada `deposits.checkout_url` saat tagihan dibuat. Di riwayat deposit, tagihan `unpaid` yang belum kedaluwarsa menampilkan tautan **Bayar** ke `GET /deposit/{deposit}/lanjutkan`. Rute ini hanya mengalihkan member pemilik tagihan ke halaman bayar yang sama; tidak ada tagihan baru, tidak ada perubahan saldo, dan penyelesaian dilakukan melalui callback atau [rekonsiliasi terjadwal opsional](rekonsiliasi-tripay.md). Tagihan yang sudah dibayar, kedaluwarsa, ditahan review, dibuat di mode lain, atau dimiliki akun lain ditolak. Hanya tautan `https://tripay.co.id/` yang pernah diterima driver yang boleh dialihkan.
