# Kurasi kategori pemasok

Impor massal lewat panel, `h2h:import-all` dan penyiapan katalog menggunakan aturan yang sama. Hanya label utuh dalam `OfferCategory` yang dikenali. Misalnya, PPOB harus berlabel PPOB. Nama merek, potongan kata dan slug lama tidak cukup untuk memilih tipe. eSIM pada kategori, merek atau nama produk, label asing dan slug dengan tipe berbeda menghasilkan SKU tanpa kategori, nonaktif dan terkunci. SKU dengan kategori dikenal masih memerlukan aturan input yang sesuai agar aktif otomatis.

1. Catat jumlah yang menunggu kurasi. Buka Produk dan harga, filter Nonaktif dan cari SKU. Entri tanpa kategori bertanda **Kategori perlu kurasi**. Aktivasi massal ditolak sampai kategori dipilih secara eksplisit.
2. Cocokkan kode pembeli, merek, nominal, tujuan, format zona dan kebutuhan server dengan penawaran. Periksa keterangan publik agar bebas kontak dan identitas seller. Bila format tidak didukung, biarkan nonaktif. Untuk menambah penawaran asing ke SKU lama lewat katalog, gunakan SKU nonaktif terkunci tanpa pemulihan otomatis. Jangan menghubungkan produk hanya karena mereknya sama.
3. Periksa modal positif, seller tersedia tanpa blokir, harga publik dan margin minimum dalam rupiah. Sinkronisasi tetap memperbarui modal. Harga terkunci tetap sama sehingga SKU dapat kehilangan kelayakan jual. Periksa kembali sesudah sinkronisasi. Untuk SKU otomatis, harga mengikuti modal seller prioritas ditambah margin minimum.
4. Pilih kategori di detail produk dan simpan secara terpisah dari keputusan aktivasi. Produk yang sudah dipetakan dilewati saat impor ulang. Mengubah tipe kategori bersama bisa berdampak pada banyak SKU, sehingga hindari cara itu untuk memperbaiki satu entri.

## Menggabungkan pemasok dalam satu SKU

Hanya Digiflazz dan VIP Payment yang boleh berbagi SKU. Satu SKU digital berisi tepat satu paket Omnisaku.

1. Buka penawaran VIP Payment di Katalog pemasok, pilih **Tambahkan seller ke SKU yang ada**, lalu isi SKU internal.
2. Bandingkan merek, nominal, wilayah dan format tujuan. Robux lewat username, lewat login dan voucher adalah tiga produk berbeda walaupun namanya sama.
3. Centang pernyataan kesetaraan. Sistem tetap menolak bila kategori atau format tujuannya berbeda, dan mencatat paket yang Anda setujui di audit `catalog.imported`.

Modal, nama dan status seller VIP Payment atau Omnisaku hanya berasal dari katalognya. Admin mengatur prioritas dan blokir. Bila kode berganti paket di pemasok, seller diblokir otomatis dan tercatat sebagai `seller.package_changed`. Jika paketnya memang berbeda, biarkan terblokir dan petakan ke SKU lain.

## Pemeriksaan produk lama

Buka **Katalog pemasok → Periksa kategori PPOB lama**. Pratinjau memakai data lokal tanpa sinkronisasi atau inisialisasi mode. Telusuri halaman atau cari SKU lengkap. Daftar hanya mencakup PPOB belum diarsipkan pada lingkungan dan sumber saat ini yang memiliki harga publik dan pasangan kode penawaran. Periksa terpisah SKU tanpa pasangan, tanpa harga atau yang diarsipkan. Tanda kategori asing atau berbeda adalah petunjuk, bukan bukti asal pemetaan.

Tindakan terbatas tersedia untuk pola impor lama yang cocok persis, termasuk kode SKU dasar, label kategori dan slug, nama, merek, input numerik tanpa zona, satu seller prioritas pertama dengan modal sesuai. SKU terkunci, gangguan, pilihan kategori eksplisit yang tercatat, mapping manual, SKU bersufiks duplikat, mode berbeda atau bukti tidak lengkap tetap hanya baca. Log impor massal lama bersifat agregat. Jika ragu, jangan koreksi. Periksa bukti internal per SKU dan gunakan prosedur jeda jika ada risiko pembelian.

Setelah verifikasi, ketik ulang SKU, alasan dan bukti tanpa data rahasia, centang konfirmasi dan masukkan kata sandi admin. Satu pengiriman hanya menahan satu produk. Jika data berubah, termasuk sesudah sinkronisasi, ulangi pemeriksaan. Sistem melepas kategori SKU tersebut dan menguncinya nonaktif tanpa pemulihan otomatis. Harga, margin, pemetaan seller, kategori bersama, saldo dan transaksi lama tidak diubah. Periksa jejak audit `product.category_held` beserta keadaan awal, alasan dan hasil. Gunakan langkah kurasi di atas sebelum memutuskan aktivasi kembali.
