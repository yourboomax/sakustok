@props(['minimum'])
<section id="faq" class="mx-auto max-w-3xl scroll-mt-8">
    <h2 class="mb-3 text-center text-2xl font-bold tracking-tight sm:text-3xl">Pertanyaan umum</h2>
    <p class="mb-5 text-center text-slate-600">Panduan singkat untuk mendaftar, menambah saldo, dan melayani pelanggan.</p>
    @foreach ([
        'Apa itu SakuStok?' => 'SakuStok menyediakan panel pemesanan produk digital dan API H2H untuk reseller. Anda dapat memakai keduanya dengan akun yang sama.',
        'Bagaimana cara mendaftar?' => 'Pilih Daftar, isi nama, email, dan kata sandi. Buka tautan verifikasi yang dikirim ke email Anda untuk mengaktifkan akses transaksi.',
        'Bagaimana cara melakukan deposit?' => 'Masuk ke panel, pilih Isi saldo, tentukan metode dan nominal mulai dari Rp'.number_format($minimum, 0, ',', '.').', lalu ikuti petunjuk pembayaran. Saldo masuk setelah pembayaran terverifikasi.',
        'Bagaimana cara membuat pesanan?' => 'Pilih layanan, isi nomor atau ID tujuan serta zona jika diperlukan. Pilih nominal, periksa harga dan tujuan, lalu konfirmasi pembayaran dari saldo.',
        'Bagaimana jika pesanan masih diproses?' => 'Periksa riwayat dengan referensi yang sama. Jangan buat pesanan baru untuk permintaan yang sama. Jika pesanan dipastikan gagal, saldo dikembalikan secara otomatis.',
    ] as $question => $answer)
        <details class="group border-b border-slate-200">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 py-5 font-semibold">{{ $question }}<span aria-hidden="true" class="text-xl text-indigo-700 group-open:hidden">+</span><span aria-hidden="true" class="hidden text-xl text-indigo-700 group-open:block">−</span></summary>
            <p class="pb-5 leading-7 text-slate-600">{{ $answer }}</p>
        </details>
    @endforeach
</section>
