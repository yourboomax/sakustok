@props(['minimum', 'ordersEnabled', 'depositsEnabled'])
<section id="faq" class="mx-auto max-w-3xl scroll-mt-8">
    <h2 class="mb-3 text-center text-2xl font-bold tracking-tight sm:text-3xl">Pertanyaan umum</h2>
    <p class="mb-5 text-center text-slate-600">Panduan singkat untuk mengenal katalog dan integrasi reseller.</p>
    @foreach ([
        'Apa itu SakuStok?' => 'SakuStok adalah platform katalog produk digital dan API H2H untuk reseller.',
        'Bagaimana cara menghubungkan toko?' => 'Buka dokumentasi API H2H, buat kredensial untuk lingkungan yang sesuai, lalu simpan secret hanya di server toko Anda.',
        'Bagaimana cara menyinkronkan produk?' => 'Gunakan skrip sinkron katalog atau CSV dari halaman integrasi. Produk hanya tersedia setelah katalog pemasok dan pemetaan produk diaktifkan.',
        'Apakah transaksi tersedia sekarang?' => $ordersEnabled ? 'Anda dapat memesan produk yang aktif melalui panel atau API H2H.' : 'Pembelian belum tersedia. Anda tetap dapat membaca panduan integrasi API.',
        'Bagaimana cara mengisi saldo?' => $depositsEnabled ? 'Pilih Isi saldo di panel, lalu pilih metode pembayaran dan nominal mulai dari Rp'.number_format($minimum, 0, ',', '.').'. Saldo masuk setelah pembayaran terverifikasi.' : 'Deposit belum tersedia. Jangan mengirim pembayaran di luar panel.',
        'Bagaimana jika status transaksi tertunda?' => 'Periksa riwayat dengan referensi yang sama dan jangan mengulangi pesanan sebelum statusnya dipastikan.',
    ] as $question => $answer)
        <details class="group border-b border-slate-200">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 py-5 font-semibold">{{ $question }}<span aria-hidden="true" class="text-xl text-indigo-700 group-open:hidden">+</span><span aria-hidden="true" class="hidden text-xl text-indigo-700 group-open:block">−</span></summary>
            <p class="pb-5 leading-7 text-slate-600">{{ $answer }}</p>
        </details>
    @endforeach
</section>
