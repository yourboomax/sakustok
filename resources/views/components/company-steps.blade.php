@props(['minimum', 'panel' => false])
<section>
    <h2>Dari pendaftaran sampai pesanan pertama</h2>
    <ol class="shop-steps">
        @foreach ([
            ['user', 'Buat akun gratis', 'Daftarkan nomor WhatsApp dan email aktif. Buka tautan verifikasi di email untuk melanjutkan. Nama toko tidak wajib.', auth()->check() ? route('profile.edit') : route('register'), auth()->check() ? 'Buka profil' : 'Daftar gratis'],
            ['wallet', 'Isi saldo', 'Minimal deposit Rp'.number_format($minimum, 0, ',', '.').'. Periksa tagihan dan saldo bersih sebelum membayar. Saldo hanya untuk pembelian dan tidak bisa ditarik tunai.', route($panel ? 'member.status' : 'status'), 'Cek status deposit'],
            ['order', 'Periksa dan pesan', 'Pilih produk dan isi tujuan. Periksa nominal, wilayah akun jika ada, dan total pembayaran sebelum mengonfirmasi pesanan.', $panel ? route('prices.index') : route('company.page', 'produk'), 'Lihat produk'],
        ] as [$icon, $title, $text, $url, $link])
            <li>
                <div class="step-heading"><x-sks-icon :name="$icon" size="24" /><span>0{{ $loop->iteration }}</span></div>
                <h3>{{ $title }}</h3><p>{{ $text }}</p>
                <a class="site-text-link" href="{{ $url }}">{{ $link }} <x-sks-icon name="arrow" size="16" /></a>
            </li>
        @endforeach
    </ol>
</section>
<div class="prose-page">
    <h2>Bagaimana cara mengetahui hasilnya?</h2>
    <p>Buka Riwayat transaksi untuk memeriksa status, nomor seri, atau struk. Jika pesanan masih diproses, jangan pesan ulang. Jika dipastikan gagal, saldo kembali otomatis.</p>
    <p>Untuk bantuan, sertakan nomor referensi melalui <a href="{{ route($panel ? 'member.guide' : 'company.page', 'kontak') }}">formulir kontak</a>. Jangan membagikan kata sandi atau PIN.</p>
</div>
