# Pemeriksaan saldo sebelum rilis

Migrasi awal `2026_12_18_000003` mewajibkan `balance_after` berupa BIGINT tanpa NULL. Migrasi `2026_12_20_220001` hanya menambah indeks. Jadwalkan pembuatan indeks sesuai ukuran jurnal dan pantau waktu tunggu kunci.

Setiap perubahan membandingkan saldo sebelum mutasi dengan `balance_after` terbaru, atau nol untuk akun tanpa jurnal. Jika berbeda, transaksi basis data dibatalkan, termasuk kredit deposit, koreksi admin atau finalisasi gagal yang membutuhkan refund. Debit dengan dana kurang tetap ditolak. Akun tanpa riwayat dan saldo nol dapat menerima kredit pertama. Pembacaan saldo saja tidak memastikan jurnal benar.

## Membaca laporan harian

Nominal pemasok yang diharapkan adalah jumlah modal pesanan produksi yang sukses berdasarkan waktu finalisasi pada hari WIB terkait. Jumlah tertunda mengikuti waktu pembuatan pesanan pada hari tersebut. Batas awal termasuk pukul 00.00 WIB dan batas akhir tidak mencakup pukul 00.00 hari berikutnya. Hasil perhitungan, jumlah tertunda dan jumlah selisih saldo memakai satu snapshot kueri. Selisih saldo membandingkan semua saldo saat pemeriksaan dengan jumlah mutasi masing-masing akun, tanpa filter tanggal.

Scheduler menghitung ulang tanpa mengisi atau mengganti nominal laporan pemasok. Pengelola mencocokkan debit bersih eksternal dan mencatat nominal dengan audit. Bila ada penyelesaian setelah snapshot, periksa kembali hari pembuatan dan hari finalisasi. Status tertunda lama dan riwayat saldo berjalan tetap perlu diperiksa terpisah.

## Sebelum mengaktifkan penulisan

Jalankan `php artisan h2h:check-ledger` pada salinan konsisten yang terisolasi sebelum dan sesudah latihan pemulihan. Perintah ini membaca seluruh jurnal dalam satu pernyataan dengan fungsi jendela dan dapat membebani basis data besar. Tidak ada panggilan penyedia, perubahan data atau isi transaksi dalam keluaran. Kode keluar 0 berarti pemeriksaan lokal tidak menemukan selisih, 1 berarti ada selisih dan 2 berarti pemeriksaan tidak tuntas. Tunda bila hasil tidak lengkap.

| Hasil | Yang dihitung |
| --- | --- |
| `saldo_berjalan` | Baris dengan saldo sesudah mutasi berbeda dari total bertanda menurut urutan ID, kosong atau negatif |
| `saldo_cache` | Akun dengan saldo tersimpan berbeda dari total jurnal |
| `referensi` | Kelompok jenis dan referensi tanpa pasangan tunggal yang cocok pada akun dan rupiah. Satu kredit pokok per deposit paid, satu debit harga jual per order produksi, satu refund penuh per order produksi gagal. Order sandbox tidak boleh memiliki mutasi. |
| `koreksi` | Koreksi tanpa audit yang sesuai atau audit koreksi tanpa mutasi, nominal dan alasan yang cocok |

Satu penyebab bisa memicu beberapa indikator. Jangan jumlahkan sebagai jumlah insiden. Hasil nol tidak membuktikan kecocokan rekening eksternal, keberhasilan callback, kelengkapan cadangan atau ketersediaan layanan. Cocokkan dengan bukti pembayaran serta pemasok secara terpisah.

Gunakan salinan konsisten yang terlindungi. Pastikan skema sesuai migrasi, termasuk kolom wajib dan indeks unik referensi mutasi. Tunda rilis bila skema impor berbeda. Jalankan kedua kueri baca berikut. Hasil yang diharapkan kosong.

```sql
WITH riwayat AS (
    SELECT user_id, id, balance_after,
           SUM(amount) OVER (PARTITION BY user_id ORDER BY id
                             ROWS UNBOUNDED PRECEDING) AS berjalan
    FROM balance_mutations
)
SELECT user_id, id, balance_after, berjalan
FROM riwayat
WHERE balance_after IS NULL OR balance_after <> berjalan OR berjalan < 0;

WITH jurnal AS (
    SELECT user_id, SUM(amount) AS total
    FROM balance_mutations GROUP BY user_id
), akun AS (
    SELECT user_id FROM balances UNION SELECT user_id FROM jurnal
)
SELECT a.user_id, b.amount, j.total
FROM akun a
LEFT JOIN balances b ON b.user_id = a.user_id
LEFT JOIN jurnal j ON j.user_id = a.user_id
WHERE COALESCE(b.amount, 0) <> COALESCE(j.total, 0);
```

## Jika ada selisih

1. Tahan penulisan untuk akun terdampak, termasuk worker dan percobaan ulang. Simpan cadangan serta bukti callback dan upaya pemasok. Jangan mengirim ulang pesanan atau menghapus token. Ikuti [pemulihan pengiriman](pemulihan-pengiriman.md) untuk hasil yang belum pasti.
2. Cocokkan setiap referensi dengan laporan pembayaran, debit pesanan, refund dan audit koreksi. Saldo awal positif tanpa jurnal memerlukan bukti asal dana. Jangan membuat kredit pengimbang dari angka cache atau mengubah jurnal untuk meloloskan pemeriksaan.
3. Jika hanya cache rusak, siapkan pemulihan cache dari jurnal terverifikasi dalam prosedur terpisah yang disetujui dan diaudit. Jika jurnal rusak atau data impor tidak lengkap, eskalasikan ke penanggung jawab keuangan untuk pemulihan dari bukti asli. Uji pemulihan pada salinan terlebih dahulu. Tidak ada koreksi otomatis.
4. Ulangi kedua kueri pada snapshot terbaru saat penulisan dihentikan. Verifikasi status deposit dan pesanan tertahan beserta referensi uniknya sebelum melanjutkan pemrosesan. Catat persetujuan, hasil dan waktu pemulihan.
