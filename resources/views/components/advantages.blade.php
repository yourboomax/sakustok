<section class="advantage-story personal-story">
    <div class="story-copy">
        <p class="site-label">Untuk pemakaian pribadi</p>
        <h2>Lebih cepat menemukan paket langganan.</h2>
        <p>Tandai paket data yang sering Anda beli. Saat kuota menipis, buka Favorit untuk melihat harga terbaru tanpa mencari dari awal.</p>
        <ul>
            <li><x-sks-icon name="globe" />Pilih wilayah akun sebelum top up game.</li>
            <li><x-sks-icon name="history" />Buka kembali token PLN atau nomor seri dari riwayat pesanan.</li>
        </ul>
        <a class="sks-primary" href="{{ route('company.page', 'produk') }}">Jelajahi produk <x-sks-icon name="arrow" size="17" /></a>
    </div>
    <div class="story-scene favorite-scene" aria-hidden="true">
        <div class="favorite-sheet">
            <div><strong>Favorit saya</strong><x-sks-icon name="order" size="20" /></div>
            @foreach ([['Telkomsel', 'Paket data'], ['PLN', 'Token listrik'], ['Mobile Legends', 'Top up game']] as [$brand, $label])
                <div>
                    <x-brand-logo :$brand size="44" />
                    <div><strong>{{ $brand }}</strong><span>{{ $label }}</span></div>
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="currentColor"><path d="m12 2 3.15 6.4 7.05 1.02-5.1 4.97 1.2 7.02L12 18.1l-6.3 3.31 1.2-7.02-5.1-4.97L8.85 8.4z"/></svg>
                </div>
            @endforeach
        </div>
    </div>
</section>
<section class="advantage-story store-story" x-data="{ store: '' }">
    <div class="story-copy">
        <p class="site-label">Untuk konter dan reseller</p>
        <h2>Nama toko Anda di setiap struk.</h2>
        <p>Gunakan kalkulator harga jual untuk memperhitungkan biaya dan laba. Setelah transaksi berhasil, cetak struk tanpa memperlihatkan harga beli atau level akun Anda.</p>
        <label for="store-preview" x-cloak>Nama toko pada contoh struk</label>
        <input id="store-preview" type="text" x-model="store" maxlength="60" autocomplete="off" placeholder="Misalnya, Sinar Cell" aria-describedby="store-note" x-cloak>
        <small id="store-note" x-cloak>Nama ini tidak disimpan. Atur nama toko untuk struk asli di profil Anda.</small>
    </div>
    <div class="story-scene receipt-scene">
        <div class="sample-receipt" aria-label="Contoh struk pelanggan">
            <span>Contoh struk</span>
            <strong x-text="store.trim() || 'Sinar Cell'" dir="auto">Sinar Cell</strong>
            <p><x-sks-icon name="check" size="17" /> Transaksi berhasil</p>
            <dl>
                <div><dt>Layanan</dt><dd>Mobile Legends</dd></div>
                <div><dt>Produk</dt><dd>86 Diamonds</dd></div>
                <div><dt>Tujuan</dt><dd>•••• 4821 (•••2)</dd></div>
            </dl>
            <small>Terima kasih sudah berbelanja.</small>
        </div>
    </div>
</section>
<section class="shop-integration">
    <div>
        <p class="site-label">Untuk toko online dan server H2H</p>
        <h2>Pesanan masuk dari aplikasi Anda sendiri.</h2>
        <p>Hubungkan sistem Anda satu kali. Pesanan pelanggan bisa diproses tanpa mengetik ulang tujuan di web SakuStok.</p>
        <a class="sks-primary" href="{{ route('docs') }}">Baca dokumentasi API <x-sks-icon name="arrow" size="18" /></a>
    </div>
    <ul class="shop-api-features">
        @foreach ([
            ['layers', 'Sinkronkan katalog', 'Perbarui harga dan ketersediaan produk lewat API atau unduh CSV.'],
            ['prices', 'Batasi harga beli', 'Tentukan batas harga per pesanan agar kenaikan harga tidak mengurangi laba Anda.'],
            ['check', 'Terima hasil otomatis', 'Sistem Anda menerima status akhir dan nomor seri jika tersedia.'],
        ] as [$icon, $heading, $detail])
            <li><x-sks-icon :name="$icon" size="21" /><div><strong>{{ $heading }}</strong><p>{{ $detail }}</p></div></li>
        @endforeach
    </ul>
</section>
<section class="balance-assurance">
    <x-sks-icon name="shield" size="32" />
    <div>
        <h2>Saldo kembali jika pesanan gagal</h2>
        <p>Setiap pemotongan dan pengembalian tercatat di mutasi saldo. Jika pesanan masih diproses, tunggu hasilnya tanpa memesan ulang. Begitu pesanan dipastikan gagal, saldo kembali otomatis.</p>
    </div>
    <a class="site-text-link" href="{{ route('company.page', 'cara-kerja') }}">Cara bertransaksi <x-sks-icon name="arrow" size="16" /></a>
</section>
<x-reseller-cta />
