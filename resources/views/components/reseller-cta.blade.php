{{-- Ajakan penutup halaman produk. Pengunjung yang sudah masuk langsung diarahkan ke halaman kerjanya. --}}
<section class="reseller-cta">
    <div>
        <h2>{{ auth()->check() ? 'Cek harga dan mulai pesan' : 'Lihat harga reseller' }}</h2>
        <p>{{ auth()->check() ? 'Bandingkan harga Basic dan Spesial, simpan produk favorit, atau unduh daftar harga dalam CSV.' : 'Buat akun dan verifikasi email untuk membuka daftar harga Basic dan Spesial setiap SKU.' }}</p>
    </div>
    <div>
        @auth
            <a class="sks-primary" href="{{ route('prices.index') }}">Daftar harga</a>
            <a class="sks-secondary" href="{{ route('orders.create') }}">Beli produk</a>
        @else
            <a class="sks-primary" href="{{ route('register') }}">Daftar reseller</a>
            <a class="sks-secondary" href="{{ route('login') }}">Masuk</a>
        @endauth
    </div>
</section>
