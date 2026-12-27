<x-public-layout title="SakuStok H2H – Server pulsa, PPOB, dan top up game untuk reseller"
    description="Jual pulsa, paket data, token PLN, voucher, dan top up game dengan satu saldo deposit. Pesan lewat web atau hubungkan toko dan server pulsa Anda ke API H2H SakuStok."
    :canonical="\App\Support\Seo::url('/')" :json-ld="[\App\Support\Seo::organization(), \App\Support\Seo::website()]"
    :site-name="$siteName" :$company>
    @if ($maintenance)
        <x-slot:notice><div role="alert" class="bg-amber-100 px-5 py-3 text-center text-sm font-semibold text-amber-950">Pemeliharaan: {{ $maintenance }}</div></x-slot:notice>
    @endif
    <main class="landing">
        <section class="shop-banner" aria-labelledby="shop-title">
            <div class="site-width shop-intro">
                <div class="shop-copy">
                    <span class="shop-eyebrow">Untuk konter pulsa, toko online, dan server H2H</span>
                    <h1 id="shop-title">Jual pulsa sampai<br>top up game dari<br><em>satu saldo.</em></h1>
                    <p>Ambil pulsa, paket data, token PLN, voucher, dan top up game dengan harga reseller. Tentukan harga jual sendiri dan cetak struk atas nama toko Anda.</p>
                    <div class="shop-actions">
                        @auth
                            <a href="{{ route('dashboard') }}" class="sks-primary">Dashboard <x-sks-icon name="arrow" size="18" /></a>
                        @else
                            <a href="{{ route('register') }}" class="sks-primary">Daftar gratis <x-sks-icon name="arrow" size="18" /></a>
                        @endauth
                        <a href="#layanan" class="sks-secondary">Lihat produk</a>
                    </div>
                    <a href="{{ route('status') }}" class="shop-state"><x-sks-icon name="pulse" size="17" /> Cek status pembelian dan deposit</a>
                </div>
                <img class="shop-phone" src="{{ asset('images/beranda/reseller-720.webp') }}"
                     srcset="{{ asset('images/beranda/reseller-720.webp') }} 720w, {{ asset('images/beranda/reseller-1240.webp') }} 1240w"
                     sizes="(max-width: 860px) 360px, (max-width: 1280px) 45vw, 560px" width="1240" height="1240" fetchpriority="high"
                     alt="Ilustrasi SakuStok di ponsel dengan pilihan produk, notifikasi transaksi berhasil, dan struk toko">
            </div>
        </section>
        <x-public-products :$categories :$totals :$directory />
        <div class="site-width shop-lower">
            <section id="keunggulan">
                <p class="site-label">Keunggulan SakuStok</p>
                <h2>Harga jual Anda tentukan. Nama toko Anda yang tampil.</h2>
                <div class="benefit-grid">
                    @foreach ([
                        ['wallet', 'Satu deposit untuk semua produk', 'Pakai saldo yang sama untuk melayani pembeli pulsa, paket internet, token listrik, dan voucher game. Tidak perlu membagi modal per layanan.'],
                        ['calculator', 'Hitung laba sebelum jual', 'Masukkan margin dan biaya per pesanan di kalkulator harga jual. Lihat harga yang perlu Anda tawarkan dan perkiraan laba per transaksi.'],
                        ['pages', 'Struk atas nama toko Anda', 'Cantumkan nama toko pada bukti transaksi pelanggan. Harga beli dan level reseller Anda tidak ikut tercetak.'],
                        ['globe', 'Top up sesuai wilayah akun', 'Pilih wilayah akun pemain sebelum membeli diamond Mobile Legends. Paket Indonesia dan negara lain tampil terpisah.'],
                        ['history', 'Saldo kembali jika pesanan gagal', 'Setelah pesanan dipastikan gagal, dana otomatis kembali ke saldo. Riwayat mutasi mencatat setiap potongan dan pengembalian.'],
                        ['bell', 'Pengingat saldo menipis', 'Tentukan batas saldo sesuai kebutuhan toko. Pengingat muncul di beranda akun saat saldo mencapai batas tersebut.'],
                    ] as [$icon, $title, $text])
                        <article>
                            <x-sks-icon :name="$icon" size="24" />
                            <h3>{{ $title }}</h3>
                            <p>{{ $text }}</p>
                        </article>
                    @endforeach
                </div>
            </section>
            <section class="shop-integration" id="integrasi">
                <div>
                    <p class="site-label">Integrasi API H2H</p>
                    <h2>Sudah punya aplikasi atau server pulsa?</h2>
                    <p>Hubungkan toko Anda ke SakuStok agar pesanan pelanggan bisa diproses tanpa perlu mengetik ulang detailnya. Untuk penjualan di konter, cukup buka SakuStok lewat browser.</p>
                    <a class="sks-primary" href="{{ route('docs') }}">Baca dokumentasi API <x-sks-icon name="arrow" size="18" /></a>
                </div>
                <ul class="shop-api-features">
                    @foreach ([
                        ['layers', 'Sinkronkan katalog', 'Perbarui harga dan ketersediaan produk di toko Anda lewat API atau unduh CSV.'],
                        ['prices', 'Batasi harga beli', 'Tetapkan harga maksimum per pesanan agar kenaikan harga tidak memotong margin Anda.'],
                        ['check', 'Terima hasil otomatis', 'Status akhir dan nomor seri yang tersedia dikirim langsung ke sistem Anda.'],
                    ] as [$icon, $heading, $detail])
                        <li><x-sks-icon :name="$icon" size="21" /><div><strong>{{ $heading }}</strong><p>{{ $detail }}</p></div></li>
                    @endforeach
                </ul>
            </section>
            <section class="shop-levels" id="harga" aria-labelledby="level-heading">
                <p class="site-label">Harga reseller</p>
                <h2 id="level-heading">Bandingkan harga Basic dan Spesial</h2>
                <div>
                    <article>
                        <h3><x-sks-icon name="devices" /> Basic</h3>
                        <p>Mulai dari web tanpa perlu integrasi. Harga Basic berlaku untuk semua pesanan web dan pesanan API sebelum Anda naik ke level Spesial.</p>
                        <a href="{{ route('prices.index') }}" class="site-text-link">@guest Masuk untuk melihat harga @else Lihat daftar harga @endguest <x-sks-icon name="arrow" size="16" /></a>
                    </article>
                    <article>
                        <h3><x-sks-icon name="award" /> Spesial</h3>
                        <p>Satu pesanan API Production yang berhasil membuka harga Spesial untuk pesanan API berikutnya. Jika saldo terpotong untuk pesanan web, level kembali ke Basic dan hanya admin yang bisa memulihkannya.</p>
                        <a href="{{ route('docs') }}#profile" class="site-text-link">Pelajari harga API <x-sks-icon name="arrow" size="16" /></a>
                    </article>
                </div>
            </section>
            <section id="cara-kerja">
                <p class="site-label">Cara mulai</p>
                <h2>Mulai jualan dalam tiga langkah</h2>
                <ol class="shop-steps">
                    @foreach ([
                        ['user', 'Daftar akun reseller', 'Daftar gratis dan verifikasi email. Cek harga beli, lalu pilih produk yang cocok untuk pelanggan Anda.', auth()->check() ? route('profile.edit') : route('register'), auth()->check() ? 'Buka profil' : 'Buat akun'],
                        ['wallet', 'Isi saldo deposit', 'Pilih metode pembayaran dan nominal mulai Rp'.number_format($minimum, 0, ',', '.').'. Periksa total tagihan dan saldo bersih sebelum membayar.', route('status'), 'Cek status deposit'],
                        ['order', 'Kirim pesanan', 'Pilih produk, masukkan tujuan, lalu periksa totalnya. Setelah pesanan berhasil, buka struk untuk pelanggan Anda.', route('catalog.index'), 'Jelajahi katalog'],
                    ] as [$icon, $title, $text, $url, $link])
                        <li>
                            <div class="step-heading"><x-sks-icon :name="$icon" size="24" /><span>0{{ $loop->iteration }}</span></div>
                            <h3>{{ $title }}</h3><p>{{ $text }}</p>
                            <a class="site-text-link" href="{{ $url }}">{{ $link }} <x-sks-icon name="arrow" size="16" /></a>
                        </li>
                    @endforeach
                </ol>
            </section>
            @if ($testimonials->isNotEmpty() || session('testimonial_sent') || $errors->hasAny(['display_name', 'quote', 'consent']))
                <x-company-testimonials :$testimonials />
            @endif
            <x-company-faq :items="array_slice($faq, 0, 5)" :$minimum compact />
            <x-company-contact :$company />
        </div>
    </main>
</x-public-layout>
