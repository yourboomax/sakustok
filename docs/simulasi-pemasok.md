# Membandingkan pemasok per SKU

Sebagai admin terverifikasi, buka **Produk dan harga → Bandingkan pemasok** di `/admin/pemasok`. Cari sebagian SKU atau nama dan pilih status produk. Setiap halaman memuat 30 produk di lingkungan transaksi saat ini. Buka produk untuk melihat pemetaan seller. Tautan kembali mempertahankan pencarian dan halaman.

Pilih **Biaya terendah**, **Tercepat** atau **Paling andal**. Dua baris layak teratas menjadi utama dan cadangan simulasi. Jika seri, biaya total terendah, nomor prioritas terkecil dan ID terkecil menentukan urutan. Prioritas aktif tetap terlihat di setiap kartu. Mengganti strategi hanya mengirim GET. Tidak ada tombol penerapan, panggilan pemasok, pesanan, perubahan harga atau pengalihan transaksi.

## Membaca hasil

- Sumber dan ID mengacu pada pemetaan seller di produk. Biaya total adalah modal tersimpan per unit. Model tidak menyediakan komponen biaya tambahan. Margin rupiah adalah harga publik dikurangi modal.
- Tersedia berarti produk aktif, harga dan biaya positif, seller aktif tanpa blokir, margin setidaknya sebesar minimum publik (paling rendah nol). Pemetaan sandbox dikecualikan. Akses transaksi global terlihat di header.
- Untuk simulasi, perubahan seller atau konfirmasi penawaran tersedia dengan biaya yang sama harus terjadi dalam 24 jam terakhir. Waktu perubahan seller juga dapat mencerminkan suntingan admin. Ini indikator kesegaran lokal, tanpa pemeriksaan stok langsung. Jika semua gagal, periksa alasan pada kartu dan hasil sinkronisasi katalog.
- Seperti skor seller, hanya upaya sukses dan gagal yang dihitung. Panel ini menghitung ulang jendela 30 hari berdasarkan awal upaya, terpisah dari skor kumulatif. SKU, produk, seller dan lingkungan harus cocok. Mode transaksi sandbox selalu dikecualikan. Hanya lingkungan live menghasilkan riwayat aktual. Mock dan testing diberi label simulasi.
- Keandalan memakai persentase sukses dari semua upaya final. Kecepatan memakai rata-rata detik dari awal upaya sukses hingga finalisasi transaksi, termasuk waktu tunggu pemrosesan. Durasi hilang atau negatif dikecualikan. Tanda — menunjukkan nilai belum diketahui. Ambang 5 sampel per metrik mengikuti ambang skor seller dan hanya memberi indikasi awal. Strategi biaya tetap dapat dipakai tanpa riwayat.

## Rilis dan uji

Gunakan proses rilis Laravel biasa termasuk build Vite dan pembaruan cache rute serta tampilan bila digunakan. Tidak perlu migrasi, kredensial tambahan, worker atau jadwal baru. Gunakan lingkungan uji SQLite terisolasi dengan driver mock. Setelah build, jalankan `php artisan test --filter=SellerComparisonTest` dengan PHP XAMPP atau gunakan CI. Uji lebar 390 dan 1440 piksel memakai HTML hasil render data sintetis dan CSS build di Chrome headless. Uji tersebut dilewati bila Chrome atau build tidak tersedia.
