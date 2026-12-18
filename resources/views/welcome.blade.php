<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#222059">
    <title>SakuStok H2H — Pusat reseller pulsa dan top up game</title>
    <meta name="description" content="Jual pulsa dan top up game melalui panel reseller SakuStok atau hubungkan toko Anda dengan API H2H.">
    <link rel="canonical" href="{{ route('home') }}">
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-home font-sans antialiased">
    <div class="portal-hero">
        <header class="relative z-20 mx-auto max-w-6xl px-5 sm:px-8" x-data="{ open: false }"
                @keydown.escape.window="if (open) { open = false; $refs.toggle.focus() }">
            <nav aria-label="Navigasi utama" class="flex h-20 items-center justify-between gap-4"
                 @click.outside="open = false" @focusin.window="if (!$el.contains($event.target)) open = false">
                <a href="{{ route('home') }}" aria-label="Beranda SakuStok"><img src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" alt="SakuStok H2H" class="h-auto w-44 sm:w-52" width="560" height="100"></a>
                <button type="button" class="grid h-11 w-11 place-items-center rounded-xl border border-white/40 bg-white/10 shadow-sm hover:bg-white/20 active:bg-white/30 lg:hidden" @click="open = !open" :aria-expanded="open" aria-label="Menu navigasi" aria-controls="menu" x-ref="toggle">
                    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="M4 6h16M4 12h16M4 18h16" :d="open ? 'M5 5L19 19M19 5L5 19' : 'M4 6h16M4 12h16M4 18h16'" />
                    </svg>
                </button>
                <div id="menu" class="absolute inset-x-5 top-[72px] hidden flex-col rounded-2xl bg-white p-5 font-semibold text-slate-900 shadow-xl lg:static lg:flex lg:flex-row lg:items-center lg:gap-6 lg:bg-transparent lg:p-0 lg:text-white lg:shadow-none" :class="{ hidden: !open, flex: open }" @click="open = false">
                    @foreach (['#tentang' => 'Tentang', '#layanan' => 'Produk', '#faq' => 'FAQ', route('docs') => 'API H2H'] as $url => $label)
                        <a class="py-3 hover:underline hover:underline-offset-8" href="{{ $url }}">{{ $label }}</a>
                    @endforeach
                    @auth
                        <x-portal-action :href="route('dashboard')" icon="panel">Panel member</x-portal-action>
                    @else
                        <div class="flex flex-wrap gap-2 max-lg:mt-3">
                            <x-portal-action :href="route('login')" icon="masuk" tone="putih">Masuk</x-portal-action>
                            <x-portal-action :href="route('register')" icon="daftar">Daftar</x-portal-action>
                        </div>
                    @endauth
                </div>
            </nav>
        </header>
        <section class="relative z-10 mx-auto grid max-w-6xl items-center gap-6 px-5 pb-3 pt-6 sm:px-8 md:grid-cols-[1.4fr_1fr] md:pb-10 md:pt-8">
            <div class="text-center md:pb-20 md:text-left">
                <p class="mb-4 text-xs font-bold uppercase tracking-[.2em] text-teal-100">Pulsa &nbsp; / &nbsp; Game &nbsp; / &nbsp; API H2H</p>
                <h1 class="text-balance text-4xl font-bold leading-[1.12] tracking-tight sm:text-5xl lg:text-[3.75rem]">Pusat reseller pulsa dan <span class="text-[color:var(--portal-mint)]">top up game</span></h1>
                <p class="mx-auto mt-5 max-w-lg text-base leading-7 text-indigo-50 md:mx-0 lg:text-xl lg:leading-8">Layani pelanggan langsung dari panel SakuStok atau sambungkan toko Anda lewat API H2H. Keduanya memakai satu saldo.</p>
                <div class="mt-7 flex flex-wrap justify-center gap-3 md:justify-start">
                    @auth
                        <x-portal-action :href="route('dashboard')" icon="panel">Buka panel</x-portal-action>
                        <x-portal-action :href="route('dashboard').'#deposit'" icon="saldo" tone="putih">Isi saldo</x-portal-action>
                    @else
                        <x-portal-action :href="route('register')" icon="daftar">Daftar gratis</x-portal-action>
                        <x-portal-action :href="route('login')" icon="masuk" tone="putih">Masuk</x-portal-action>
                    @endauth
                </div>
                @if ($demo)<p class="mt-4 text-sm font-medium text-indigo-100">Mode demo · Tanpa transaksi uang sungguhan</p>@endif
            </div>
            <x-phone-preview :services="$services" />
        </section>
        <svg aria-hidden="true" class="pointer-events-none absolute inset-x-0 bottom-0 h-28 w-full md:h-40" viewBox="0 0 1440 180" preserveAspectRatio="none">
            <path d="M0 68 Q190 0 560 65 T1120 60 T1440 38V180H0Z" fill="var(--portal-mint)" opacity=".28"/>
            <path d="M0 46 Q260 126 630 60 T1440 70V180H0Z" fill="var(--portal-paper)"/>
        </svg>
    </div>
    <main class="mx-auto max-w-6xl space-y-16 px-5 pb-16 pt-6 sm:px-8">
        <section id="tentang" class="scroll-mt-8">
            <h2 class="text-center text-2xl font-bold tracking-tight sm:text-3xl">Tiga langkah untuk mulai berjualan</h2>
            <ol class="mt-8 grid gap-6 md:grid-cols-3">
                @foreach ([['01', 'Daftar akun', 'Buat akun gratis dan verifikasi alamat email Anda.', route('register')], ['02', 'Isi saldo', 'Pilih metode pembayaran dan nominal deposit di panel.', route('dashboard').'#deposit'], ['03', 'Proses pesanan', 'Pilih produk, periksa tujuan, lalu pantau statusnya.', route('dashboard').'#riwayat']] as [$number, $title, $text, $link])
                    <li class="flex items-start gap-4">
                        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-[#e5e9fb] font-bold text-[#39369c] shadow-[inset_0_-3px_0_#cad4f2]">{{ $number }}</span>
                        <div>
                            <a class="inline-flex items-center gap-2 pb-1 text-lg font-bold hover:text-indigo-700" href="{{ $link }}">
                                {{ $title }} <img src="{{ asset('images/sakustok/services/tombol/ikon-lanjut.svg') }}" width="18" height="18" alt="">
                            </a>
                            <p class="leading-6 text-slate-600">{{ $text }}</p>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
        <section id="layanan" class="scroll-mt-6 rounded-3xl px-3 py-8 sm:p-9">
            <h2 class="text-center text-2xl font-bold tracking-tight sm:text-3xl">Produk dan layanan</h2>
            <div class="mt-7 grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($services as $key => [$name, $description, $url])
                    <article @class(['relative flex flex-col items-center rounded-2xl border border-indigo-100 px-2 py-5 text-center', 'portal-service bg-white' => $url, 'bg-white/50' => !$url])>
                        @if ($url)
                            <img src="{{ asset('images/sakustok/services/tombol/ikon-lanjut.svg') }}" width="16" height="16" alt="" class="absolute right-3 top-3 -rotate-45">
                        @endif
                        <x-category-icon :type="$key" />
                        <h3 class="mt-3 font-bold">
                            @if ($url)
                                <a href="{{ $url }}" class="after:absolute after:inset-0 after:rounded-2xl hover:text-indigo-700">{{ $name }}</a>
                            @else
                                {{ $name }}
                            @endif
                        </h3>
                        <p class="mt-1 text-sm text-slate-600">{{ $url ? $description : 'Segera hadir' }}</p>
                    </article>
                @endforeach
            </div>
        </section>
        <section>
            <h2 class="text-center text-2xl font-bold tracking-tight sm:text-3xl">Mengapa memilih SakuStok?</h2>
            <div class="mt-8 grid gap-6 md:grid-cols-3">
                @foreach ([['dompet', 'Satu saldo', 'Pakai saldo yang sama untuk pesanan manual dan pesanan dari toko online Anda.'], ['pulsa', 'Riwayat yang jelas', 'Cocokkan setiap pembelian dan pengembalian saldo dengan catatan mutasi.'], ['api', 'Sandbox untuk developer', 'Uji status berhasil, gagal, dan tertunda tanpa memotong saldo Anda.']] as [$icon, $title, $description])
                    <article class="border-t border-indigo-100 pt-5"><x-category-icon :type="$icon" :size="40" /><h3 class="mt-3 text-lg font-bold">{{ $title }}</h3><p class="mt-2 leading-7 text-slate-600">{{ $description }}</p></article>
                @endforeach
            </div>
        </section>
        <section class="portal-api flex flex-wrap items-center justify-between gap-5 rounded-3xl p-7 text-white sm:p-10">
            <div><h2 class="text-2xl font-bold tracking-tight">Sudah punya toko sendiri?</h2><p class="mt-2 text-slate-200">Kirim pesanan lewat API dan terima hasilnya melalui webhook.</p></div>
            <x-portal-action :href="route('docs')" icon="panduan">Baca panduan API</x-portal-action>
        </section>
        <section id="faq" class="mx-auto max-w-3xl scroll-mt-8">
            <h2 class="mb-6 text-center text-2xl font-bold tracking-tight sm:text-3xl">Pertanyaan umum</h2>
            @foreach (['Apakah saya harus punya website?' => 'Tidak. Anda bisa bertransaksi langsung dari browser melalui panel member.', 'Berapa minimal isi saldo?' => 'Mulai dari Rp'.number_format(config('h2h.tripay.minimum'), 0, ',', '.').'. Biaya pembayaran bergantung pada metode yang Anda pilih.', 'Apa yang harus saya lakukan jika pesanan masih diproses?' => 'Cek riwayat terlebih dahulu. Jangan mengirim ulang dengan referensi baru karena dapat membuat pesanan kedua.', 'Bagaimana jika pesanan gagal?' => 'Saldo otomatis dikembalikan setelah status pesanan dipastikan gagal. Pengembalian tercatat di mutasi saldo.'] as $question => $answer)
                <details class="group border-b border-slate-200"><summary class="flex cursor-pointer list-none items-center justify-between gap-4 py-5 font-semibold">{{ $question }}<span aria-hidden="true" class="text-xl text-indigo-700 group-open:rotate-45">+</span></summary><p class="pb-5 leading-7 text-slate-600">{{ $answer }}</p></details>
            @endforeach
        </section>
    </main>
    <footer class="border-t border-slate-200 bg-slate-50"><div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-6 py-8 text-sm text-slate-600"><x-application-logo class="h-auto w-44" /><span>© {{ now()->year }} SakuStok H2H</span><a class="font-semibold text-indigo-700" href="{{ route('docs') }}">Dokumentasi API</a></div></footer>
</body>
</html>
