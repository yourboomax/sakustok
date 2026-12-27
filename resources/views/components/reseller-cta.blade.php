{{-- Ajakan penutup halaman produk. Pengunjung yang sudah masuk langsung diarahkan ke halaman kerjanya. --}}
<section class="reseller-cta">
    <div>
        <h2>{{ auth()->check() ? 'Cek harga dan mulai pesan' : 'Beli untuk sendiri atau jual kembali' }}</h2>
        <p>{{ auth()->check() ? 'Bandingkan harga Basic dan Spesial, simpan produk favorit, atau unduh daftar harga dalam CSV.' : 'Daftar gratis dan verifikasi email untuk melihat harga setiap produk. Nama toko tidak wajib.' }}</p>
    </div>
    <div>
        @auth
            <a class="sks-primary" href="{{ route('prices.index') }}">Daftar harga</a>
            <a class="sks-secondary" href="{{ route('orders.create') }}">Beli produk</a>
        @else
            <a class="sks-primary" href="{{ route('register') }}">Daftar gratis</a>
            <a class="sks-secondary" href="{{ route('login') }}">Masuk</a>
        @endauth
    </div>
</section>
