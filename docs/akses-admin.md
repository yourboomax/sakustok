## Akses administrator

Gunakan terminal privat pada instalasi aktif. Pastikan APP_URL benar dan APP_KEY unik, acak, serta tetap sama di semua replika instalasi. Saat memperbarui instalasi, jalankan php artisan config:cache lalu php artisan route:cache dan muat ulang proses aplikasi yang berjalan lama. Jalankan **php artisan admin:alamat** untuk melihat URL aktif. Jangan kirim hasilnya ke CI, log, tiket, atau obrolan. Instalasi lama memakai APP_KEY yang sudah ada tanpa variabel baru. Jangan mengganti APP_KEY untuk memutar alamat.

Untuk rotasi, simpan nilai acak baru dari pengelola sandi (32 byte) sebagai ADMIN_ENTRY_ROTATION di .env privat atau pengelola rahasia pada semua replika. Ulangi kedua perintah cache dan muat ulang proses tadi. Periksa alamat baru di terminal privat. Alamat lama harus menghasilkan 404. Rotasi tidak mencabut sesi yang sudah aktif.

Sebelum akses pertama, wajib gunakan HTTPS, APP_DEBUG=false dan sembunyikan segmen tunggal 64 digit heksadesimal dari log akses server, proxy, CDN, APM serta analitik. Jangan catat Referer atau URI mentah untuk permintaan ini. Lindungi cache konfigurasi seperti .env. Gunakan peramban privat dan jangan bagikan riwayatnya. Jalur ini melengkapi autentikasi, verifikasi email dan 2FA. Pemulihan sandi publik hanya berlaku bagi member. Pemulihan admin memerlukan operator tepercaya melalui prosedur internal.

## Verifikasi dua langkah admin

Secara bawaan, admin harus memasang autentikator sebelum membuka panel. Admin yang sudah mengaktifkan 2FA selalu harus melewati tantangan kode, termasuk saat pemasangan baru ditunda. Cookie "ingat saya" tidak menggantikan verifikasi tersebut.

- Satu kode hanya berlaku satu kali untuk seluruh tindakan (masuk, mengajukan, memutuskan). Tunggu kode berikutnya bila baru dipakai.
- Lima kode salah per akun atau dua puluh per IP dalam lima menit menahan percobaan berikutnya. Kegagalan tercatat di `security_events`.
- Kode pemulihan hanya untuk masuk atau mengganti autentikator, sekali pakai, dan tidak dapat menyetujui tindakan finansial.
- Bila autentikator dan kode pemulihan hilang: `php artisan admin:2fa-reset EMAIL --approver=EMAIL_ADMIN_LAIN --reason="..."`. Perintah meminta kode autentikator admin lain dan tercatat di audit. Panel tetap terkunci sampai autentikator baru dipasang.
- Selama penyiapan, pemilik dapat mengisi `ADMIN_2FA_REQUIRED=false` di `.env` lalu menjalankan `php artisan config:cache`. Admin yang belum memasang 2FA dapat membuka panel dengan kata sandinya. Refund, koreksi saldo, persetujuan serta perubahan email dan kata sandi admin tetap meminta kode, dan admin yang sudah memasang 2FA tetap melewati kodenya. Penundaan berakhir sendiri begitu konfigurasi pesanan lengkap atau deposit diaktifkan.
- Untuk menunda pendaftaran baru bagi admin saat menguji deposit dengan pesanan aktif, gunakan `ADMIN_2FA_REQUIRED=before_deposits` lalu muat ulang cache konfigurasi. Admin yang belum memasang autentikator masuk dengan sandi melalui pintu admin privat. Menu pemasangan disembunyikan dan kunci lama yang belum dikonfirmasi tidak dapat digunakan. 2FA member tetap opsional. Tindakan yang memerlukan kode tetap ditolak tanpa autentikator.
- Kembalikan `ADMIN_2FA_REQUIRED=true` dan muat ulang cache untuk melanjutkan pemasangan. Kewajiban juga kembali otomatis jika mode TriPay produksi dinyalakan atau saklar deposit diaktifkan. Siapkan dua admin dengan 2FA untuk persetujuan dua orang dan pemulihan.

## Konfirmasi untuk pengelolaan katalog

Admin yang telah melewati 2FA dapat memakai satu konfirmasi sandi untuk margin, prioritas dan pemetaan seller, impor, dan aksi massal selama 15 menit dalam sesi yang sama. Pratinjau tidak membutuhkan sandi dan tidak membuka akses untuk menyimpan. Menyimpan tanpa mengetik sandi lagi tidak memperpanjang batas waktu. Setelah berganti sesi, sandi, atau autentikator, konfirmasi ulang diperlukan.

Konfirmasi katalog tidak berlaku untuk koreksi saldo, pembayaran, penanganan transaksi, undangan admin, atau keamanan akun. Verifikasi sandi, OTP, dan persetujuan admin kedua tetap berlaku sesuai tindakan.

## Menambah admin di panel

Buka **Sistem → Pengguna admin** lewat sesi admin yang sudah melewati 2FA. Masukkan nama, alamat email baru khusus admin, dan sandi Anda. Mengirim undangan atau pemberitahuan tidak meminta kode autentikator lagi. Semua admin memiliki akses penuh. Akun member tidak dapat diubah menjadi admin melalui undangan.

- Selama hanya ada satu admin, hanya satu undangan boleh mendapat kode aktivasi langsung. Pengajuan lain tetap dapat dibuat. Setelah ada dua admin, setiap pengajuan baru memerlukan persetujuan admin lain dalam 24 jam. Persetujuan dan pembatalan tetap memerlukan sandi dan kode autentikator baru.
- Saat pengajuan perlu persetujuan, calon admin langsung mendapat email pemberitahuan tanpa kode atau akses. Pengiriman ini tidak mengikuti pilihan email pribadi admin. Jika belum ada pemeriksa yang siap, admin kedua harus memasang autentikator terlebih dahulu.
- Untuk pengajuan lama yang belum diberi tahu, pengaju dapat memilih **Kirim pemberitahuan** di Undangan aktif. Jika pengiriman belum terkonfirmasi, pilih **Coba kirim lagi**. Pemberitahuan tidak memperpanjang masa berlaku dan tidak memberikan izin aktivasi.
- Setelah disetujui, penerima memperoleh kode sekali pakai melalui email. Kode berlaku 24 jam, tidak masuk URL dan hanya disimpan sebagai hash. Membatalkan undangan, mengubah kata sandi atau autentikator pemberi izin, serta membekukan akun pemberi izin akan menggagalkan aktivasi.
- Penerima membuka halaman aktivasi di luar sesi lain, memakai email, kode dan sandi baru, lalu menyimpan alamat masuk privat yang terbuka setelah berhasil. Masuk dengan sandi tersebut dan daftarkan autentikator sendiri. Jangan meneruskan kode atau alamat masuk melalui obrolan.
- Jika alamat keliru, batalkan undangan aktif dan ajukan ulang. Kegagalan pengiriman kode aktivasi membatalkan kode. Kegagalan pemberitahuan awal tidak membatalkan pengajuan. Riwayat pengajuan, pengiriman email, persetujuan, pembatalan dan pembuatan akun tercatat di log audit.

Formulir undangan memakai `/register/undangan-admin`. Periksa respons pertama tanpa cookie setelah mengganti hosting atau konfigurasi proxy. Pastikan header `Cache-Control` berisi `no-store` dan proxy melewati cache untuk alamat ini. Alamat lama hanya mengarahkan ke formulir dan mengabaikan parameter URL.

## Email dan aktivitas terbaru

Gunakan SMTP berdomain sendiri dengan TLS, nama pengirim SakuStok dan alamat no-reply. Simpan kredensial hanya di konfigurasi privat. Pemberitahuan untuk calon admin dikirim setelah pengajuan tersimpan, sedangkan kode aktivasi dikirim setelah persetujuan tersimpan. Keduanya dikirim langsung. Catatan terkirim berarti server email menerima pesan, bukan jaminan pesan masuk kotak utama. Notifikasi untuk anggota tim memakai antrean `webhooks` dengan tiga percobaan. Worker harus melayani antrean itu. Kegagalan email tidak membatalkan transaksi atau deposit.

Notifikasi admin aktif secara bawaan di produksi. Gunakan `ADMIN_NOTIFICATIONS_ENABLED=false` untuk menjeda pemberitahuan operasional baru. Perbarui cache konfigurasi dan muat ulang worker setelah perubahan. Setiap admin dapat memilih email di **Pengguna admin → Notifikasi email saya**. Email hanya diberikan ke admin aktif terverifikasi dan diperiksa kembali saat antrean berjalan. Pesanan masuk, deposit berhasil, kasus tinjauan, tiket, persetujuan dan verifikasi member memiliki pilihan tersendiri. Status pesanan berhasil dan permintaan deposit baru tampil di panel saja.

Lonceng menampilkan 12 aktivitas terbaru, termasuk empat yang juga tampil di Ringkasan. Status baca berlaku per admin. Pembaruan setiap lima detik berhenti saat tab tersembunyi atau setelah 15 menit tanpa interaksi dan dilanjutkan saat aktif kembali. Dashboard member memperbarui kabar akunnya sendiri. Tidak ada nomor tujuan, isi tiket, bukti pembayaran, sandi atau kode produk yang dikirim dalam pemberitahuan aktivitas.

## Tindakan dua admin

Refund manual, koreksi saldo, pelepasan SN, bukti alternatif, penutupan tinjauan transaksi tanpa bukti lengkap, penutupan tinjauan deposit dan penutupan alert finansial diajukan satu admin dan disetujui admin lain dalam 24 jam, masing-masing dengan kata sandi dan kode autentikator.

Bukti alternatif adalah salinan admin (`operator_transcription`), bukan data pemasok. Pengaju melampirkan artefak asli dan nomor referensi. Pemeriksa membuka artefak, memeriksa sendiri di dashboard atau tiket resmi Digiflazz, lalu mengetik ulang referensi, tujuan dan status. Jangan menyetujui bila tidak dapat memeriksa sumbernya sendiri. Transaksi dengan bukti pemasok yang bertentangan tidak dapat ditutup dua admin dan menunggu bukti resmi pemasok.

## Riwayat bukti dan basis data

Migrasi `2026_12_26_000001` membuat trigger append-only untuk bukti pemasok, jangkar, artefak dan persetujuan.

- Akun migrasi memerlukan hak `TRIGGER`. Pada MySQL dengan binary log, setel `log_bin_trust_function_creators=1` selama migrasi atau jalankan migrasi dengan akun ber-hak SUPER. Migrasi menguji hak ini lebih dulu dan berhenti tanpa mengubah tabel aplikasi bila tidak cukup.
- Migrasi juga berhenti bila tabel bukti atau persetujuan versi pengembangan sudah berisi data. Rollback ditolak bila ada data bukti, persetujuan atau snapshot webhook.
- Kunci HMAC diturunkan dari `APP_KEY`. Saat merotasi kunci, simpan kunci lama di `APP_PREVIOUS_KEYS`. Tanpa kunci lama, bukti lama dibaca sebagai tidak utuh dan refund tertahan.
- Batas: DBA dapat mematikan trigger atau menjalankan `TRUNCATE`. Perubahan dan penghapusan tetap terdeteksi tanpa `APP_KEY`, kecuali pengembalian seluruh basis data ke keadaan lama yang pernah sah. Simpan binary log dan cadangan di luar jangkauan DBA yang sama.
