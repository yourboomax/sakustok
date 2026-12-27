@php
    $seo = \App\Support\Seo::companyPage($page);
    $title = $seo['title'];
    $jsonLd = [\App\Support\Seo::breadcrumb([['name' => 'Beranda', 'url' => \App\Support\Seo::url('/')], ['name' => $title, 'url' => \App\Support\Seo::url($page)]])];
    if ($page === 'faq') {
        $jsonLd[] = \App\Support\Seo::faqPage($faq);
    }
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-seo-head :title="\App\Support\Seo::pageTitle($title)" :description="$seo['description']" :canonical="\App\Support\Seo::url($page)" :json-ld="$jsonLd" />
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-home font-sans antialiased">
    <x-site-header />
    <header class="site-section-title">
        <div class="mx-auto max-w-6xl px-5 py-9 sm:px-8 sm:py-12"><p class="text-sm font-semibold uppercase tracking-widest text-indigo-700">SakuStok H2H</p><h1 class="mt-2 text-3xl font-bold tracking-tight sm:text-4xl">{{ $title }}</h1></div>
    </header>
    <main class="mx-auto min-h-[40vh] max-w-6xl space-y-8 px-5 py-12 sm:px-8">
        @switch($page)
            @case('produk')
                <div class="flex flex-wrap gap-3"><a class="sks-primary" href="{{ route('catalog.index') }}">Jelajahi katalog publik <x-sks-icon name="arrow" size="17" /></a></div>
                <x-company-products :services="$services" />
                @foreach ($catalog as $key => $items)
                    <section id="{{ $key }}" class="scroll-mt-6 rounded-2xl border border-indigo-100 bg-white p-5 sm:p-7">
                        <h2 class="text-xl font-bold">{{ $services[$key === 'ppob' ? 'listrik' : $key][0] ?? ucfirst($key) }}</h2>
                        <p class="my-3 text-sm text-slate-600">{{ number_format($items->sum('total'), 0, ',', '.') }} produk dari {{ $items->count() }} layanan. Harga tersedia di panel member.</p>
                        <div class="public-brand-grid grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                            @foreach ($items as $item)
                                <a class="flex min-h-16 flex-col justify-center rounded-xl border border-slate-200 px-3 py-2 text-sm hover:border-indigo-500 hover:text-indigo-700" href="{{ route('orders.create', ['layanan' => $key, 'brand' => $item->brand]) }}">
                                    <strong class="break-words">{{ $item->brand }}</strong>
                                    <span class="text-xs text-slate-600">{{ number_format($item->total, 0, ',', '.') }} produk</span>
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endforeach
                @break
            @case('kontak')
                <x-company-contact :company="$company" />
                @break
            @case('faq')
                <x-company-faq :items="$faq" :minimum="$minimum" />
                @break
            @case('testimoni')
                <x-company-testimonials :testimonials="$testimonials" />
                @break
            @case('tentang')
                <div class="grid items-center gap-10 md:grid-cols-[1.25fr_1fr]">
                    <article class="space-y-5 text-lg leading-8 text-slate-700">
                        <h2 class="text-3xl font-bold leading-tight text-slate-950">Satu akun untuk berjualan dari konter maupun toko online</h2>
                        <p>SakuStok membantu reseller melayani pembelian pulsa dan top up game. Pemilik konter bisa memasukkan pesanan lewat panel, sedangkan pengelola toko online dapat menghubungkan sistem mereka melalui API H2H.</p>
                        <p>Kedua jalur menggunakan katalog dan saldo yang sama. Setiap pesanan memiliki nomor referensi untuk memeriksa status dan mencocokkan perubahan saldo.</p>
                        <div class="flex flex-wrap gap-3"><a class="sks-primary" href="{{ route('company.page', 'produk') }}">Daftar layanan</a><a class="sks-secondary" href="{{ route('company.page', 'kontak') }}">Kontak admin</a></div>
                    </article>
                    <x-phone-preview />
                </div>
                @break
            @case('ketentuan')
                <article class="mx-auto max-w-3xl space-y-5 leading-7">
                    <h2 class="text-xl font-bold">Akun dan akses</h2><p>Gunakan email yang dapat Anda akses dan verifikasi sebelum melakukan transaksi. Simpan kata sandi dan kunci API secara rahasia. Jika akses diduga disalahgunakan, perbarui kredensial dan hubungi admin.</p>
                    <h2 class="text-xl font-bold">Pembelian dan saldo</h2><p>Periksa produk, harga, ID tujuan, dan zona sebelum konfirmasi. Saldo dipotong saat pesanan diterima. Saldo dikembalikan otomatis jika pesanan dipastikan gagal. Status tertunda bukan kegagalan. Gunakan referensi yang sama untuk pengecekan ulang.</p>
                    <h2 class="text-xl font-bold">Level dan harga</h2><p>Akun baru memakai harga Basic. Setelah satu pesanan API produksi sukses, harga Spesial berlaku untuk pesanan API berikutnya. Pesanan manual di panel memakai harga Basic dan mencabut level Spesial saat saldo dipotong, termasuk bila pesanan kemudian dikembalikan. Hanya admin yang dapat memulihkan level tersebut.</p>
                    <h2 id="deposit" class="scroll-mt-28 text-xl font-bold">Deposit dan pengaduan</h2>
                    <p>Saldo deposit digunakan untuk membeli produk SakuStok. Sisa saldo tidak dapat ditarik tunai atau dicairkan ke rekening. Pengembalian untuk pesanan yang dipastikan gagal masuk kembali ke saldo SakuStok.</p>
                    <p>Periksa nominal, tarif layanan, total bayar, dan saldo yang akan masuk sebelum menyetujui tagihan. Biaya admin, biaya kanal pelanggan, dan kode unik yang ditampilkan ditambahkan ke total bayar. Komponen tersebut tidak menambah saldo. Potongan layanan mengurangi saldo yang masuk. Biaya pemrosesan yang menjadi tanggungan SakuStok tidak dipotong lagi dari saldo.</p>
                    <p>Bayar tepat sesuai tagihan sebelum batas waktu. Jika nominal tidak sesuai atau saldo belum masuk, jangan membayar ulang. Pembayaran setelah kedaluwarsa memerlukan pemeriksaan admin. Sertakan referensi melalui <a href="{{ route('company.page', 'kontak') }}" class="font-bold text-indigo-700 underline">formulir kontak</a>.</p>
                </article>
                @break
            @case('privasi')
                <article class="mx-auto max-w-3xl space-y-5 leading-7">
                    <h2 class="text-xl font-bold">Data yang digunakan</h2><p>Nama dan email digunakan untuk akun serta komunikasi. Tujuan pesanan, referensi, riwayat saldo, serta log akses digunakan untuk memproses transaksi dan memeriksa masalah. Data yang diperlukan untuk pemenuhan pesanan dan pembayaran diteruskan kepada penyedia terkait.</p>
                    <h2 class="text-xl font-bold">Nomor WhatsApp</h2>
                    <p>Nomor WhatsApp Indonesia wajib saat mendaftar. Kami menyimpannya di profil sebagai kontak akun. Kami menyeragamkan penulisan nomor ke format 628… untuk mencegah penggunaan nomor yang sama pada beberapa akun.</p>
                    <p>Anda dapat memperbarui nomor di profil saat akun aktif. Admin dapat melihat dan memperbaruinya untuk mengelola akun. Saat admin membuat atau memperbarui profil member, nomor turut tercatat dalam riwayat audit. Tautan verifikasi akun dan pengaturan ulang kata sandi dikirim melalui email. Kami tidak menggunakan OTP WhatsApp untuk verifikasi akun.</p>
                    <h2 class="text-xl font-bold">Pesan dan publikasi</h2><p>Pesan kontak disimpan untuk ditinjau admin. Alamat newsletter disimpan saat Anda mendaftar. Testimoni hanya ditampilkan setelah persetujuan Anda dan peninjauan admin.</p>
                    <p>Untuk berhenti berlangganan, meminta koreksi data, atau menarik testimoni, kirim permintaan melalui <a class="font-bold text-indigo-700 underline" href="{{ route('company.page', 'kontak') }}">Kontak Admin</a>.</p>
                </article>
        @endswitch
    </main>
    <x-company-footer />
</body>
</html>
