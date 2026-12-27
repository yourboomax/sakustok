<x-public-layout title="SakuStok H2H – Pulsa, paket data, token PLN, dan top up game"
    description="Beli pulsa, paket data, token PLN, voucher, dan top up game untuk dipakai sendiri atau dijual kembali. Gunakan satu saldo lewat web atau API H2H SakuStok."
    :canonical="\App\Support\Seo::url('/')" :json-ld="[\App\Support\Seo::organization(), \App\Support\Seo::website()]"
    :site-name="$siteName" :$company>
    <x-slot:notice>
        @if ($maintenance)<div role="alert" class="bg-amber-100 px-5 py-3 text-center text-sm font-semibold text-amber-950">Pemeliharaan: {{ $maintenance }}</div>@endif
        @if (session('subscribed'))<p class="contact-sent text-center" role="status">{{ session('subscribed') }}</p>@endif
    </x-slot:notice>
    <main class="landing">
        <section class="shop-banner" aria-labelledby="shop-title">
            <div class="site-width shop-intro">
                <div class="shop-copy">
                    <span class="shop-eyebrow">Untuk kebutuhan pribadi dan usaha</span>
                    <h1 id="shop-title">Beli pulsa hingga<br>top up game dari<br><em>satu saldo.</em></h1>
                    <p>Isi pulsa, beli paket data, atau bayar token listrik untuk keluarga. Mau jualan juga? Tentukan harga jual sendiri dan cetak struk atas nama toko Anda.</p>
                    <div class="shop-actions">
                        @auth
                            <a href="{{ route('dashboard') }}" class="sks-primary">Dashboard <x-sks-icon name="arrow" size="18" /></a>
                        @else
                            <a href="{{ route('register') }}" class="sks-primary">Daftar gratis <x-sks-icon name="arrow" size="18" /></a>
                        @endauth
                        <a href="{{ route('company.page', 'produk') }}" class="sks-secondary">Lihat produk</a>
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
            <section>
                <div class="shop-heading">
                    <h2>Satu akun, tiga cara bertransaksi</h2>
                    <a class="site-text-link" href="{{ route('company.page', 'keunggulan') }}">Lihat semua keunggulan <x-sks-icon name="arrow" size="17" /></a>
                </div>
                <div class="benefit-grid">
                    @foreach ([
                        ['user', 'Beli untuk sendiri', 'Simpan paket langganan di Favorit. Saat perlu isi ulang, buka kembali paketnya dan periksa harga terbaru.', 'Cara bertransaksi', route('company.page', 'cara-kerja')],
                        ['order', 'Struk atas nama toko Anda', 'Hitung laba tiap produk sebelum menawarkan harga ke pelanggan. Harga beli Anda tidak tercetak di struk.', 'Bandingkan harga', route('prices.public')],
                        ['layers', 'Pesan dari aplikasi Anda', 'Hubungkan toko online atau server pulsa lewat API H2H. Perbarui katalog dan terima status pesanan secara otomatis.', 'Dokumentasi API', route('docs')],
                    ] as [$icon, $title, $text, $label, $url])
                        <article>
                            <x-sks-icon :name="$icon" size="24" />
                            <h3>{{ $title }}</h3>
                            <p>{{ $text }}</p>
                            <a class="site-text-link" href="{{ $url }}">{{ $label }} <x-sks-icon name="arrow" size="16" /></a>
                        </article>
                    @endforeach
                </div>
            </section>
            @if ($testimonials->isNotEmpty() || session('testimonial_sent') || $errors->hasAny(['display_name', 'quote', 'consent']))
                <x-company-testimonials :$testimonials />
            @endif
            <x-company-faq :items="array_slice($faq, 0, 5)" :$minimum compact />
            <x-company-contact :$company />
        </div>
    </main>
</x-public-layout>
