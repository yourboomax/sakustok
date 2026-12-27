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
                    <h1 id="shop-title">Server H2H pulsa,<br>PPOB, dan <em>top up game.</em></h1>
                    <p>Satu saldo deposit untuk semua produk. Layani pelanggan langsung lewat web atau hubungkan aplikasi dan server pulsa Anda ke API SakuStok.</p>
                    <div class="shop-actions">
                        @auth
                            <a href="{{ route('dashboard') }}" class="sks-primary">Dashboard <x-sks-icon name="arrow" size="18" /></a>
                        @else
                            <a href="{{ route('register') }}" class="sks-primary">Daftar reseller <x-sks-icon name="arrow" size="18" /></a>
                        @endauth
                        <a href="{{ route('docs') }}" class="sks-secondary"><x-sks-icon name="api" size="18" /> Panduan API</a>
                    </div>
                    <a href="{{ route('status') }}" class="shop-state"><x-sks-icon name="pulse" size="17" /> Cek status pembelian dan deposit</a>
                </div>
                <x-h2h-preview :logos="collect($directory)->pluck('logo')->filter()->unique()->take(6)" />
            </div>
        </section>
        <x-public-products :$categories :$totals :$directory />
        <div class="site-width shop-lower">
            <section id="keunggulan">
                <p class="site-label">Keunggulan SakuStok</p>
                <h2>Dari cek harga sampai pencocokan saldo</h2>
                <div class="benefit-grid">
                    @foreach ([
                        ['wallet', 'Satu saldo deposit', 'Gunakan saldo yang sama untuk mengisi pulsa, menjual token PLN, atau mengirim diamond ke akun pemain.'],
                        ['prices', 'Harga per SKU', 'Ambil daftar harga dan status produk lewat API atau unduh CSV. Tetapkan batas harga beli saat mengirim pesanan.'],
                        ['globe', 'Produk per wilayah akun', 'Pilih wilayah akun Mobile Legends sebelum memilih nominal. ID pemain dan nomor server diisi terpisah.'],
                        ['api', 'Satu referensi per pesanan', 'Koneksi terputus? Periksa status dengan ref_id yang sama. Anda tidak perlu membuat pesanan baru.'],
                        ['bell', 'Callback bertanda tangan', 'Server Anda menerima status akhir dan nomor seri saat tersedia. Verifikasi setiap callback dengan HMAC-SHA256.'],
                        ['history', 'Pengembalian saldo otomatis', 'Begitu pesanan dinyatakan gagal, dana kembali ke saldo. Cocokkan debit dan pengembalian lewat riwayat mutasi.'],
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
                    <p class="site-label">API H2H · REST JSON</p>
                    <h2>Terima pesanan di toko Anda sendiri</h2>
                    <p>Kirim SKU, tujuan, dan referensi dari sistem Anda. SakuStok mengembalikan ID transaksi dan mengirim status akhir ke URL callback Anda.</p>
                    <a class="sks-primary" href="{{ route('docs') }}#autentikasi">Baca dokumentasi API <x-sks-icon name="arrow" size="18" /></a>
                </div>
                <x-api-sample />
            </section>
            <section class="shop-levels" id="harga" aria-labelledby="level-heading">
                <p class="site-label">Harga reseller</p>
                <h2 id="level-heading">Harga untuk pesanan web dan API</h2>
                <div>
                    <article>
                        <h3><x-sks-icon name="devices" /> Basic</h3>
                        <p>Harga awal untuk akun baru. Semua pembelian lewat web menggunakan harga Basic, begitu pula pesanan API sebelum Anda memperoleh level Spesial.</p>
                        <a href="{{ route('prices.index') }}" class="site-text-link">@guest Masuk untuk melihat harga @else Lihat daftar harga @endguest <x-sks-icon name="arrow" size="16" /></a>
                    </article>
                    <article>
                        <h3><x-sks-icon name="award" /> Spesial</h3>
                        <p>Setelah pesanan pertama melalui API Production berhasil, harga Spesial berlaku untuk pesanan API berikutnya. Pembelian lewat web yang memotong saldo mencabut level ini. Hanya admin yang dapat memulihkannya.</p>
                        <a href="{{ route('docs') }}#profile" class="site-text-link">Pelajari harga API <x-sks-icon name="arrow" size="16" /></a>
                    </article>
                </div>
            </section>
            <section id="cara-kerja">
                <p class="site-label">Cara bertransaksi</p>
                <h2>Tiga langkah untuk mulai berjualan</h2>
                <ol class="shop-steps">
                    @foreach ([
                        ['user', 'Daftar akun reseller', 'Verifikasi email, lalu bandingkan harga Basic dan Spesial untuk produk yang ingin Anda jual.', auth()->check() ? route('profile.edit') : route('register'), auth()->check() ? 'Buka profil' : 'Buat akun'],
                        ['wallet', 'Isi saldo deposit', 'Pilih metode pembayaran dan nominal mulai Rp'.number_format($minimum, 0, ',', '.').'. Periksa total tagihan dan saldo bersih sebelum membayar.', route('status'), 'Cek status deposit'],
                        ['order', 'Kirim pesanan', 'Pilih layanan, nominal, dan tujuan di web atau kirim transaksi lewat API. Pantau status dengan nomor referensi pesanan.', route('catalog.index'), 'Jelajahi katalog'],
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
