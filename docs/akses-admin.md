## Akses administrator

Gunakan terminal privat pada instalasi aktif. Pastikan APP_URL benar dan APP_KEY unik, acak, serta tetap sama di semua replika instalasi. Saat memperbarui instalasi, jalankan php artisan config:cache lalu php artisan route:cache dan muat ulang proses aplikasi yang berjalan lama. Jalankan **php artisan admin:alamat** untuk melihat URL aktif. Jangan kirim hasilnya ke CI, log, tiket, atau obrolan. Instalasi lama memakai APP_KEY yang sudah ada tanpa variabel baru. Jangan mengganti APP_KEY untuk memutar alamat.

Untuk rotasi, simpan nilai acak baru dari pengelola sandi (32 byte) sebagai ADMIN_ENTRY_ROTATION di .env privat atau pengelola rahasia pada semua replika. Ulangi kedua perintah cache dan muat ulang proses tadi. Periksa alamat baru di terminal privat. Alamat lama harus menghasilkan 404. Rotasi tidak mencabut sesi yang sudah aktif.

Sebelum akses pertama, wajib gunakan HTTPS, APP_DEBUG=false dan sembunyikan segmen tunggal 64 digit heksadesimal dari log akses server, proxy, CDN, APM serta analitik. Jangan catat Referer atau URI mentah untuk permintaan ini. Lindungi cache konfigurasi seperti .env. Gunakan peramban privat dan jangan bagikan riwayatnya. Jalur ini melengkapi autentikasi, verifikasi email dan 2FA. Pemulihan sandi publik hanya berlaku bagi member. Pemulihan admin memerlukan operator tepercaya melalui prosedur internal.
