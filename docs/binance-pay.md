# Binance Pay manual untuk deposit

**Status bawaan nonaktif.** Fitur dapat diuji dengan identitas, kurs dan pembayaran simulasi. [Pratinjau perhitungan](pratinjau/index.html#binance) · [Pop-up pembayaran](pratinjau/index.html#kirim-usdt) · [Bukti terkirim](pratinjau/index.html#bukti-usdt) · [Detail tagihan](pratinjau/index.html#tagihan-usdt)

## Batas operasional

Jangan membuka penerimaan kripto sebagai alat pembayaran langsung di Indonesia. Lihat [penjelasan Pasal 213 dalam UU 4 Tahun 2026](https://www.bi.go.id/id/tentang-bi/profil/uu-bi/undangundang%20bi/uu%20nomor%204%20tahun%202026.pdf#page=194) dan [Pasal 119 PBI 10 Tahun 2025 tentang kewajiban PSP](https://www.bi.go.id/id/publikasi/peraturan/Documents/PBI-102025.pdf#page=48). Lokasi member atau inklusi pada daftar akun saja tidak menentukan kelayakan hukum. Pertahankan pengaturan nonaktif sampai ada pemeriksaan dan persetujuan yang sesuai untuk badan usaha, wilayah, kontrak penyedia dan jenis penggunaan. Gunakan kanal rupiah resmi untuk deposit domestik.

## Alur member yang memenuhi syarat

1. Di **Deposit → Baru**, pilih **Binance Pay** dan masukkan nominal. Minimal Rp500.000 atau minimum deposit yang ditetapkan admin bila lebih tinggi. Maksimal Rp10.000.000.
2. Periksa jumlah USDT, kurs efektif, nilai saldo rupiah dan waktu berlaku. Setujui ketentuan. **Tampilkan Pay ID** menerbitkan tagihan dan membuka pop-up. Tagihan dapat dibuka kembali melalui riwayat.
3. Tombol salin jumlah hanya menyalin angka desimal USDT. Tombol di samping Pay ID menyalin tujuan. Nama dan tujuan wajib cocok. Petunjuk ini hanya untuk Binance Pay, tanpa transfer melalui jaringan blockchain.
4. Setelah pembayaran, masukkan Order ID atau TxID dari riwayat Binance Pay sebelum tenggat. Pengiriman bukti mengubah tampilan menjadi **Bukti sedang diperiksa** dan menyembunyikan tujuan bayar. Saldo masih tetap. Jika waktu habis atau koneksi putus, periksa riwayat dan hubungi admin dengan referensi tagihan. Jangan mengirim ulang dana.
5. Halaman memantau status lokal. Setelah keputusan final, status dan saldo diperbarui otomatis. [Panduan deposit](deposit.md) menjelaskan pemeriksaan halaman dan batas tagihan.

## Kurs dan pengaturan

Penerbitan tagihan mengikuti saklar deposit pusat, kesesuaian mode, konfigurasi pembayaran dan kuota member. Metode ini melakukan verifikasi manual tanpa API pembayaran Binance, tanpa pembuatan tagihan TriPay dan tanpa webhook untuk mengkredit saldo. Akses ke sumber harga publik hanya dipakai untuk konversi.

| Pengaturan privat | Peran |
| --- | --- |
| `BINANCE_PAY_ENABLED` | Bawaan `false`. Admin panel tidak dapat menyalakan saklar server ini |
| `BINANCE_PAY_MEMBER_IDS` | Daftar eksplisit ID akun yang sudah diperiksa, dipisah koma. Daftar kosong, pola bebas dan ID tidak valid ditolak |
| `BINANCE_PAY_ID`, `BINANCE_PAY_ACCOUNT_NAME` | Identitas penerima di konfigurasi privat. Jangan masukkan ke Git, tiket atau contoh data |
| `BINANCE_PAY_QUOTE_MINUTES` | Durasi awal setelah terbit 30 menit, rentang 5–180 menit |
| `BINANCE_PAY_SPREAD_PERCENT` | Penyesuaian internal awal 2%, rentang 0–20% dengan maksimal dua desimal |

Di **Admin → Deposit → Verifikasi Binance Pay**, pengelola memeriksa kurs sumber, contoh konversi dan tujuan tersamarkan, memperbarui kurs atau menjeda penerbitan tagihan baru. Perubahan pengaturan memerlukan kata sandi dan alasan. Nilai tersimpan di `binance_quote_settings` menggantikan nilai awal durasi dan penyesuaian. Riwayat perubahan ada di `deposit.binance.settings`. Penyesuaian dan harga sumber hanya untuk admin. Member melihat harga efektif, total USDT dan saldo rupiah yang akan diterima sebelum menyetujui.

- Sumber pertama adalah ticker USDT/IDR [Indodax](https://github.com/btcid/indodax-official-api-docs/blob/master/Public-RestAPI.md#ticker). Sumber cadangan adalah [CoinGecko](https://docs.coingecko.com/reference/simple-price) untuk `tether` terhadap `idr` dengan empat desimal dan `include_last_updated_at=true`.
- Sumber waktu memakai `ticker.server_time` atau `last_updated_at`. Kurs berumur 15 menit atau lebih, tanpa waktu yang sah, lebih dari 30 detik di masa depan atau di luar rentang Rp5.000–Rp100.000 ditolak. Sumber yang lebih lama tidak menggantikan data segar. Bila keduanya gagal dan cache sah habis, penawaran baru ditutup.
- Ketika metode siap dan tidak dijeda, scheduler `h2h:binance-rate` mencoba pembaruan tiap menit. Saat member meminta rincian, sistem mencoba pembaruan jika data kosong atau sudah berumur 90 detik. Percobaan dibatasi dengan kunci cache dan jeda minimal 30 detik.
- Simpan kurs sebagai bilangan bulat dalam satuan 1/10.000 rupiah, penyesuaian dalam basis poin, jumlah akhir dalam satuan 0,01 USDT. Perhitungan membulatkan ke atas satu kali. Contoh simulasi Rp500.000 pada kurs Rp16.000 dan penyesuaian 2% menghasilkan 31.88 USDT. Saldo bertambah Rp500.000 setelah verifikasi. Tidak ada tambahan kode unik atau potongan tarif rupiah TriPay.
- Rincian awal berlaku sampai lima menit atau sisa umur kurs, mana yang lebih singkat. Perubahan tujuan, durasi atau penyesuaian sebelum konfirmasi membatalkan rincian. Sesudah terbit, nominal dan penerima tetap terikat bukti tagihan. Menjeda tagihan baru mempertahankan penerimaan bukti lama sebelum tenggat. Perubahan identitas tujuan menyembunyikan instruksi lama. Selesaikan tagihan berjalan sebelum mengganti tujuan.

## Pemeriksaan dua admin

1. Buka **Deposit → Verifikasi Binance Pay**. Bandingkan bukti dengan catatan penerimaan independen di akun merchant resmi. Cocokkan tujuan, identitas pengirim, mata uang, jumlah persis, referensi, waktu dan status selesai. Tangkapan layar atau teks member saja tidak membuktikan penerimaan. Jangan meminta kata sandi, OTP atau kunci privat.
2. Admin pertama mengajukan hasil beserta alasan, kata sandi dan OTP. Untuk **Dana diterima sesuai tagihan**, masukkan ID penerimaan yang diperoleh dari riwayat merchant. Pengajuan saja belum mengubah saldo.
3. Admin lain memeriksa riwayat secara mandiri di **Persetujuan**, lalu mengisi ID penerimaan yang sama, alasan, kata sandi dan OTP. Ketidakcocokan menghentikan proses. Menolak usulan menjaga tagihan dalam antrean. Menyetujui usulan penutupan tanpa kredit menghasilkan `failed`.
4. Keputusan `paid` mengikat bukti, persetujuan dan mutasi dalam satu transaksi. Referensi bukti serta ID penerimaan dinormalisasi lalu diperiksa keunikannya. Dua permintaan bersamaan tidak boleh memakai penerimaan yang sama untuk dua tagihan. Hasil sumber dan persetujuan dapat diperiksa dengan [audit saldo](rekonsiliasi-saldo.md).
5. Bila jumlah kurang, berlebih, waktu tidak sesuai atau penerima meragukan, tunda persetujuan dan cocokkan kembali melalui tiket. Simpan bukti privat. Hindari koreksi saldo atau tagihan pengganti selama masih ada kemungkinan penerimaan ganda.

Bukti yang dikirim sebelum tenggat tetap berstatus basis data `unpaid` dengan `manual_submitted_at` dan berstatus tampilan `submitted`. Kondisi ini tetap memakai kuota sampai diputuskan. Tagihan tanpa bukti tepat waktu ditutup oleh jadwal kedaluwarsa. Jalur rekonsiliasi TriPay mengecualikan metode ini.

## Pengujian

Gunakan basis data pengujian terpisah dan aset yang sudah dibangun. `BinanceDepositTest` memeriksa batas akses, pembulatan, kegagalan kurs, perubahan pengaturan, kerahasiaan bukti dan otorisasi ganda. `BinanceDepositRaceTest` memerlukan InnoDB khusus pengujian yang boleh dihapus. `MemberBrowserTest` memeriksa pop-up, salin nominal, salin Pay ID dan pengiriman bukti ganda di Chrome. Jangan mengirim pembayaran untuk menguji alur ini.
