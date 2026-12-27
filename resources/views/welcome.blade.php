<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#222059">
    <x-seo-head
        :title="'SakuStok H2H – Pusat reseller pulsa dan top up game'"
        description="Jual pulsa dan top up game melalui panel reseller SakuStok atau hubungkan toko Anda dengan API H2H. Keduanya memakai satu saldo."
        :canonical="\App\Support\Seo::url('/')"
        :image-alt="'Logo SakuStok H2H'"
        :json-ld="[\App\Support\Seo::organization(), \App\Support\Seo::website()]"
    />
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-home landing font-sans antialiased">
    @if ($maintenance)
        <div role="alert" class="bg-amber-100 px-5 py-3 text-center text-sm font-semibold text-amber-950">Pemeliharaan: {{ $maintenance }}</div>
    @endif
    <x-site-header :site-name="$siteName" />
    <main>
        @php($featured = collect($directory)->whereNotNull('logo')->unique('logo')->take(8)->values())
        <section class="shop-banner" aria-labelledby="shop-title">
            <div class="site-width shop-intro">
                <div class="shop-copy">
                    <a class="shop-kicker" href="{{ route('company.page', 'tentang') }}"><span></span> Platform H2H dari Omnisaku</a>
                    <h1 id="shop-title">Jual produk digital<br><em>dari satu saldo.</em></h1>
                    <p>Isi saldo SakuStok, lalu jual pulsa, paket data, dan top up game lewat panel reseller atau API toko Anda.</p>
                    <form class="hero-search" role="search" action="{{ route('catalog.index') }}" x-data="{ keyword: '' }"
                          @submit.prevent="$dispatch('cari-layanan', { keyword, open: true })">
                        <x-sks-icon name="search" size="20" />
                        <input type="search" x-model="keyword" maxlength="80" autocomplete="off" aria-label="Cari layanan" placeholder="Cari Mobile Legends, Telkomsel, DANA…"
                               @input="$dispatch('cari-layanan', { keyword })">
                        <button type="submit">Cari</button>
                    </form>
                    <div class="shop-actions">
                        @auth
                            <a href="{{ route('dashboard') }}" class="sks-primary">Buka panel <x-sks-icon name="arrow" size="19" /></a>
                        @else
                            <a href="{{ route('register') }}" class="sks-primary">Daftar gratis <x-sks-icon name="arrow" size="19" /></a>
                        @endauth
                        <a href="{{ route('docs') }}" class="sks-secondary"><x-sks-icon name="api" size="19" /> Pelajari API</a>
                    </div>
                    <a href="{{ route('status') }}" class="shop-state"><x-sks-icon name="pulse" size="17" />
                        @if ($availability['Pembelian'] === 'Belum tersedia' && $availability['Deposit'] === 'Belum tersedia')
                            Pembelian dan deposit belum tersedia
                        @else
                            Lihat status pembelian dan deposit
                        @endif
                    </a>
                </div>
                <div class="shop-art" aria-hidden="true">
                    <img width="960" height="960" fetchpriority="high" alt=""
                         src="{{ asset('images/sakustok/dompet-digital-960.webp') }}"
                         srcset="{{ asset('images/sakustok/dompet-digital-512.webp') }} 512w, {{ asset('images/sakustok/dompet-digital-960.webp') }} 960w"
                         sizes="(max-width: 720px) 246px, (max-width: 1120px) 38vw, 430px">
                    @foreach ($featured->take(6) as $item)
                        <span class="brand-logo float-logo"><img src="{{ $item['logo'] }}" alt="" width="76" height="76"></span>
                    @endforeach
                </div>
            </div>
        </section>
        <x-public-products :categories="$categories" :totals="$totals" :directory="$directory" />
        <div class="site-width shop-lower">
            <section id="cara-kerja">
                <div class="shop-heading">
                    <div>
                        <p class="site-label">Cara kerja</p>
                        <h2>Mulai berjualan dalam tiga langkah</h2>
                    </div>
                    <a class="site-text-link" href="{{ route('company.page', 'tentang') }}">Tentang SakuStok <x-sks-icon name="arrow" size="17" /></a>
                </div>
                <ol class="shop-steps">
                    @foreach ([
                        ['user', 'Buat akun', 'Daftar dan verifikasi email untuk membuka panel reseller. Akun baru otomatis mendapat harga Basic.', auth()->check() ? route('profile.edit') : route('register'), auth()->check() ? 'Buka profil' : 'Buat akun'],
                        ['wallet', 'Isi saldo', 'Pilih metode deposit dan nominal mulai Rp'.number_format($minimum, 0, ',', '.').'. Saldo masuk setelah pembayaran terverifikasi.', route('status'), 'Cek status deposit'],
                        ['order', 'Terima pesanan', 'Pilih produk dan masukkan tujuan di panel atau kirim pesanan lewat API. Biaya langsung dipotong dari saldo.', route('catalog.index'), 'Jelajahi produk'],
                    ] as [$icon, $title, $text, $url, $link])
                        <li>
                            <div class="step-heading"><x-sks-icon :name="$icon" size="24" /><span>0{{ $loop->iteration }}</span></div>
                            <h3>{{ $title }}</h3>
                            <p>{{ $text }}</p>
                            <a class="site-text-link" href="{{ $url }}">{{ $link }} <x-sks-icon name="arrow" size="16" /></a>
                        </li>
                    @endforeach
                </ol>
            </section>
            <section class="shop-integration" id="tentang">
                <div>
                    <p class="site-label">Integrasi API H2H</p>
                    <h2>Hubungkan toko Anda</h2>
                    <p>Uji alur pesanan di sandbox tanpa memotong saldo. Setelah siap, gunakan kunci produksi untuk memproses pesanan dari toko Anda.</p>
                    <a class="sks-primary" href="{{ route('docs') }}#autentikasi">Baca panduan API <x-sks-icon name="arrow" size="18" /></a>
                </div>
                <div class="shop-requests">
                    @foreach ([
                        ['GET', '/balance', 'Cek saldo', 'profile'],
                        ['GET', '/products', 'Ambil harga', 'prepaid'],
                        ['POST', '/transactions', 'Buat pesanan', 'prepaid'],
                        ['GET', '/transactions/{ref_id}', 'Cek status', 'callback'],
                    ] as [$method, $path, $action, $anchor])
                        <a href="{{ route('docs') }}#{{ $anchor }}"><code>{{ $method }}</code><code>{{ $path }}</code><span>{{ $action }}</span></a>
                    @endforeach
                </div>
            </section>
            <section class="shop-levels" aria-labelledby="level-heading">
                <p class="site-label">Level member</p>
                <h2 id="level-heading">Harga sesuai cara Anda berjualan</h2>
                <div>
                    <article>
                        <h3><x-sks-icon name="user" /> Basic</h3>
                        <p>Harga awal untuk pesanan di panel dan API. Anda bisa membandingkan harga kedua level di Daftar Harga setelah masuk.</p>
                        <a href="{{ route('prices.index') }}" class="site-text-link">Lihat daftar harga <x-sks-icon name="arrow" size="16" /></a>
                    </article>
                    <article>
                        <h3><x-sks-icon name="award" /> Spesial</h3>
                        <p>Satu pesanan API produksi yang sukses membuka harga Spesial untuk pesanan API berikutnya. Order manual yang memotong saldo mencabut level ini. Hanya admin yang bisa memulihkannya.</p>
                        <a href="{{ route('credentials.index') }}" class="site-text-link">Buka pengaturan API <x-sks-icon name="arrow" size="16" /></a>
                    </article>
                </div>
            </section>
            <x-company-faq :items="$faq" :minimum="$minimum" />
            <x-company-testimonials :testimonials="$testimonials" />
            <x-company-contact :company="$company" />
        </div>
    </main>
    <x-company-footer />
</body>
</html>
