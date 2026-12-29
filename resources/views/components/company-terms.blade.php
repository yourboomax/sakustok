@props(['panel' => false])
<article class="prose-page">
    <h2>Akun dan akses</h2>
    <p>Gunakan email yang dapat Anda akses dan verifikasi sebelum melakukan transaksi. Simpan kata sandi dan kunci API secara rahasia. Jika akses diduga disalahgunakan, perbarui kredensial dan hubungi kami.</p>
    <h2>Pembelian dan saldo</h2>
    <p>Periksa produk, harga, ID tujuan, dan zona sebelum konfirmasi. Saldo dipotong saat pesanan diterima. Saldo dikembalikan otomatis jika pesanan dipastikan gagal. Status pending bukan kegagalan. Gunakan referensi yang sama untuk pengecekan ulang.</p>
    <h2>Level dan harga</h2>
    <p>Akun baru memakai harga Basic. Setelah satu pesanan API Production sukses, harga Spesial berlaku untuk pesanan API berikutnya. Pesanan lewat web memakai harga Basic dan mencabut level Spesial saat saldo dipotong, termasuk bila pesanan kemudian dikembalikan. Hanya admin yang dapat memulihkan level tersebut.</p>
    <h2 id="deposit">Deposit dan pengaduan</h2>
    <p>Saldo deposit digunakan untuk membeli produk SakuStok. Sisa saldo tidak dapat ditarik tunai atau dicairkan ke rekening. Pengembalian untuk pesanan yang dipastikan gagal masuk kembali ke saldo SakuStok.</p>
    <p>Periksa nominal, tarif layanan, total bayar, dan saldo yang akan masuk sebelum menyetujui tagihan. Biaya admin, biaya kanal pembayaran, dan kode unik yang ditampilkan ditambahkan ke total bayar. Komponen tersebut tidak menambah saldo. Potongan layanan mengurangi saldo yang masuk. Biaya pemrosesan yang menjadi tanggungan SakuStok tidak dipotong lagi dari saldo.</p>
    <p>Bayar tepat sesuai tagihan sebelum batas waktu. Jika nominal tidak sesuai atau saldo belum masuk, jangan membayar ulang. Pembayaran setelah kedaluwarsa memerlukan pemeriksaan admin. Sertakan referensi melalui <a href="{{ route($panel ? 'member.guide' : 'company.page', 'kontak') }}">formulir kontak</a>.</p>
</article>
