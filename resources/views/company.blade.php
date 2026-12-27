@php
    use App\Support\Seo;
    use App\Support\ServiceBrand;

    $seo = Seo::companyPage($page);
    $trail = [['name' => 'Beranda', 'url' => Seo::url('/')], ['name' => $seo['title'], 'url' => Seo::url($page)]];
    $jsonLd = [Seo::breadcrumb($trail)];
    if ($page === 'faq') {
        $jsonLd[] = Seo::faqPage($faq);
    }
    $lead = [
        'tentang' => 'Server H2H untuk konter, server pulsa, dan toko online yang menjual produk digital.',
        'produk' => 'Pilih kategori untuk melihat operator, game, dan biller yang tersedia.',
        'faq' => 'Harga, API key, deposit, dan status transaksi.',
        'kontak' => 'Kendala transaksi, tagihan deposit, kerja sama, dan integrasi API.',
        'testimoni' => 'Pengalaman reseller yang bertransaksi lewat web dan API.',
        'ketentuan' => 'Berlaku untuk pembelian lewat web dan API H2H.',
        'privasi' => 'Data yang kami simpan dan cara memintanya diperbaiki.',
    ][$page];
@endphp
<x-public-layout :title="Seo::pageTitle($seo['title'])" :description="$seo['description']" :canonical="Seo::url($page)"
    :$jsonLd :$trail :heading="$seo['title']" :$lead :$company>
    <main class="site-width page-body">
        @switch($page)
            @case('produk')
                @if ($types)
                    <nav class="type-links" aria-label="Kategori produk">
                        @foreach ($types as $type => $label)
                            <a href="#{{ $type }}"><x-category-icon :type="\App\Services\MemberServices::icon($type)" :size="26" />{{ $label }}</a>
                        @endforeach
                    </nav>
                @endif
                @forelse ($types as $type => $label)
                    @php($brands = $catalog[$type]->sortBy(fn ($item) => ServiceBrand::order($item->brand)))
                    <section id="{{ $type }}" class="type-section">
                        <div class="shop-heading">
                            <div>
                                <h2>{{ $label }}</h2>
                                <p>{{ number_format($brands->sum('total'), 0, ',', '.') }} produk dari {{ $brands->count() }} layanan</p>
                            </div>
                            @if ($brands->count() > 12)
                                <a class="site-text-link" href="{{ route('catalog.index') }}">Lihat semua <x-sks-icon name="arrow" size="16" /></a>
                            @endif
                        </div>
                        <div class="public-brand-grid">
                            @foreach ($brands->take(12) as $item)
                                <a class="brand-card" href="{{ route('orders.create', ['layanan' => $type, 'brand' => $item->brand]) }}">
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
                        <h2>Satu akun untuk konter, server pulsa, dan toko online</h2>
                        <p>SakuStok menyediakan pulsa, paket data, token PLN, voucher, dan top up game untuk dijual kembali. Pemilik konter memesan lewat web. Pengelola server pulsa dan toko online mengirim pesanan dari sistemnya sendiri lewat API H2H.</p>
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
