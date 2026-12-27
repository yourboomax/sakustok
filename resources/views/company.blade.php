@php
    use App\Support\Seo;
    use App\Support\ServiceBrand;

    $seo = Seo::companyPage($page);
    $canonical = Seo::url($page);
    $trail = [['name' => 'Beranda', 'url' => Seo::url('/')], ['name' => $seo['title'], 'url' => $canonical]];
    if (isset($typeFilter)) {
        $canonical = Seo::url('produk/'.$typeFilter);
        $seo['title'] = \App\Support\CategoryLabel::TYPES[$typeFilter];
        $seo['description'] = 'Jelajahi layanan kategori '.$seo['title'].'. Pilih layanan untuk memeriksa varian dan format tujuan di SakuStok.';
        $trail[] = ['name' => $seo['title'], 'url' => $canonical];
    }
    $jsonLd = [Seo::breadcrumb($trail)];
    if ($page === 'faq') {
        $jsonLd[] = Seo::faqPage($faq);
    }
    $lead = [
        'tentang' => 'Produk digital untuk kebutuhan sehari-hari, konter, toko online, dan server pulsa.',
        'keunggulan' => 'Beli untuk diri sendiri, layani pelanggan di konter, atau terima pesanan dari aplikasi Anda. Semuanya memakai saldo yang sama.',
        'cara-kerja' => 'Untuk membeli produk bagi diri sendiri atau pelanggan, Anda cukup mendaftar dengan satu akun.',
        'produk' => 'Pilih layanan untuk melihat rincian paket sebelum masuk.',
        'faq' => 'Pembelian pribadi, harga, deposit, status transaksi, dan integrasi API.',
        'kontak' => 'Kendala transaksi, tagihan deposit, kerja sama, dan integrasi API.',
        'testimoni' => 'Pengalaman pembeli dan reseller yang bertransaksi lewat web dan API.',
        'ketentuan' => 'Berlaku untuk pembelian lewat web dan API H2H.',
        'privasi' => 'Data yang kami simpan dan cara memintanya diperbaiki.',
    ][$page];
@endphp
<x-public-layout :title="Seo::pageTitle($seo['title'])" :description="$seo['description']" :$canonical
    :$jsonLd :$trail :heading="$seo['title']" :$lead :$company>
    <main class="site-width page-body">
        @switch($page)
            @case('keunggulan')
                <x-advantages />
                @break
            @case('cara-kerja')
                <section>
                    <h2>Dari pendaftaran sampai pesanan pertama</h2>
                    <ol class="shop-steps">
                        @foreach ([
                            ['user', 'Buat akun gratis', 'Daftarkan nomor WhatsApp dan email aktif. Buka tautan verifikasi di email untuk melanjutkan. Nama toko tidak wajib.', auth()->check() ? route('profile.edit') : route('register'), auth()->check() ? 'Buka profil' : 'Daftar gratis'],
                            ['wallet', 'Isi saldo', 'Minimal deposit Rp'.number_format($minimum, 0, ',', '.').'. Periksa tagihan dan saldo bersih sebelum membayar. Saldo hanya untuk pembelian dan tidak bisa ditarik tunai.', route('status'), 'Cek status deposit'],
                            ['order', 'Periksa dan pesan', 'Pilih produk dan isi tujuan. Periksa nominal, wilayah akun jika ada, dan total pembayaran sebelum mengonfirmasi pesanan.', route('company.page', 'produk'), 'Lihat produk'],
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
                    <p>Untuk bantuan, sertakan nomor referensi melalui <a href="{{ route('company.page', 'kontak') }}">formulir kontak</a>. Jangan membagikan kata sandi atau PIN.</p>
                </div>
                @break
            @case('produk')
                @if ($types)
                    <nav class="type-links" aria-label="Kategori produk">
                        <a href="{{ route('company.page', 'produk') }}" @unless (isset($typeFilter)) aria-current="page" @endunless>Semua</a>
                        @foreach ($types as $type => $label)
                            <a href="{{ route('products.type', $type) }}" @if (($typeFilter ?? null) === $type) aria-current="page" @endif><x-category-icon :type="\App\Services\MemberServices::icon($type)" :size="26" />{{ $label }}</a>
                        @endforeach
                    </nav>
                @endif
                @forelse (isset($typeFilter) ? array_intersect_key($types, [$typeFilter => true]) : $types as $type => $label)
                    @php($brands = $catalog[$type]->sortBy(fn ($item) => ServiceBrand::order($item->brand)))
                    <section id="{{ $type }}" class="type-section">
                        <div class="shop-heading">
                            <div>
                                <h2>{{ $label }}</h2>
                                <p>{{ number_format($brands->sum('total'), 0, ',', '.') }} produk dari {{ $brands->count() }} layanan</p>
                            </div>
                            @if (!isset($typeFilter) && $brands->count() > 12)
                                <a class="site-text-link" href="{{ route('products.type', $type) }}">Lihat semua <x-sks-icon name="arrow" size="16" /></a>
                            @endif
                        </div>
                        <div class="public-brand-grid">
                            @foreach (isset($typeFilter) ? $brands : $brands->take(12) as $item)
                                <a class="brand-card" href="{{ route('prices.public', ['kategori' => $type, 'brand' => $item->brand]) }}">
                                    <x-brand-logo :brand="$item->brand" :$type size="60" />
                                    <strong>{{ ServiceBrand::label($item->brand) }}</strong>
                                    <small>{{ number_format($item->total, 0, ',', '.') }} produk</small>
                                </a>
                            @endforeach
                        </div>
                    </section>
                @empty
                    <p>Katalog sedang diperbarui. Lihat <a href="{{ route('status') }}">status layanan</a> untuk informasi terbaru.</p>
                @endforelse
                <x-reseller-cta />
                @break
            @case('kontak')
                <x-company-contact :$company />
                @break
            @case('faq')
                <x-company-faq :items="$faq" :$minimum />
                @break
            @case('testimoni')
                <x-company-testimonials :$testimonials />
                @break
            @case('tentang')
                <div class="about">
                    <article class="prose-page">
                        <h2>Beli sendiri atau jual kembali</h2>
                        <p>Anda tidak perlu memiliki toko untuk menggunakan SakuStok. Beli pulsa, paket data, token PLN, voucher, dan top up game lewat web. Jika punya usaha, Anda bisa melayani pelanggan dengan akun yang sama atau menghubungkan aplikasi lewat API H2H.</p>
                        <p>Kedua jalur memakai katalog dan saldo deposit yang sama. Setiap pesanan punya nomor referensi, sehingga status, nomor seri, dan perubahan saldo dapat dicocokkan kapan saja.</p>
                        <h2>Cara kami menangani transaksi</h2>
                        <p>Saldo dipotong saat pesanan diterima. Pesanan yang belum mendapat status akhir tetap pending dan terus diperiksa. Jika pesanan dipastikan gagal, saldo kembali otomatis dan tercatat di riwayat mutasi.</p>
                    </article>
                    @if ($directory)
                        <dl class="about-facts">
                            @foreach ([
                                [array_sum($totals), 'produk aktif'],
                                [count(array_unique(array_column($directory, 'label'))), 'operator, game, dan biller'],
                                [count(array_filter($totals)), 'kategori produk'],
                            ] as [$value, $label])
                                <div><dt>{{ $label }}</dt><dd>{{ number_format($value, 0, ',', '.') }}</dd></div>
                            @endforeach
                        </dl>
                    @endif
                </div>
                <x-reseller-cta />
                @break
            @case('ketentuan')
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
                    <p>Bayar tepat sesuai tagihan sebelum batas waktu. Jika nominal tidak sesuai atau saldo belum masuk, jangan membayar ulang. Pembayaran setelah kedaluwarsa memerlukan pemeriksaan admin. Sertakan referensi melalui <a href="{{ route('company.page', 'kontak') }}">formulir kontak</a>.</p>
                </article>
                @break
            @case('privasi')
                <article class="prose-page">
                    <h2>Data yang digunakan</h2>
                    <p>Nama dan email digunakan untuk akun serta komunikasi. Tujuan pesanan, referensi, riwayat saldo, serta log akses digunakan untuk memproses transaksi dan memeriksa masalah. Data yang diperlukan untuk pemenuhan pesanan dan pembayaran diteruskan kepada penyedia terkait.</p>
                    <h2>Nomor WhatsApp</h2>
                    <p>Nomor WhatsApp Indonesia wajib saat mendaftar. Kami menyimpannya di profil sebagai kontak akun. Kami menyeragamkan penulisan nomor ke format 628… untuk mencegah penggunaan nomor yang sama pada beberapa akun.</p>
                    <p>Anda dapat memperbarui nomor di profil saat akun aktif. Admin dapat melihat dan memperbaruinya untuk mengelola akun. Saat admin membuat atau memperbarui profil member, nomor turut tercatat dalam riwayat audit. Tautan verifikasi akun dan pengaturan ulang kata sandi dikirim melalui email. Kami tidak menggunakan OTP WhatsApp untuk verifikasi akun.</p>
                    <h2>Pesan dan publikasi</h2>
                    <p>Pesan dari formulir kontak disimpan untuk ditindaklanjuti. Alamat email disimpan saat Anda berlangganan kabar produk. Ulasan hanya ditampilkan setelah persetujuan Anda dan peninjauan admin.</p>
                    <p>Untuk berhenti berlangganan, meminta koreksi data, atau menarik ulasan, kirim permintaan lewat <a href="{{ route('company.page', 'kontak') }}">halaman kontak</a>.</p>
                </article>
                @break
        @endswitch
    </main>
</x-public-layout>
