<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Status layanan · SakuStok H2H</title>
    <meta name="description" content="Periksa kesiapan layanan pembelian dan deposit SakuStok.">
    <x-site-icons />
    @vite('resources/css/app.css')
</head>
<body class="portal-home min-h-screen font-sans antialiased">
    <header class="portal-hero">
        <div class="mx-auto max-w-3xl px-5 pb-16 pt-6 sm:px-8 sm:pb-20">
            <a class="inline-flex min-h-11 items-center" href="{{ route('home') }}">
                <img width="182" height="32" src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" alt="SakuStok H2H">
            </a>
            <h1 class="mt-8 text-3xl font-bold tracking-tight sm:text-4xl">Status layanan</h1>
            <p class="mt-3 text-sm text-teal-100">Diperbarui {{ $asOf }} WIB</p>
        </div>
    </header>
    <main class="relative mx-auto -mt-9 max-w-3xl px-5 pb-12 sm:px-8">
        <dl class="divide-y divide-slate-100 rounded-2xl bg-white px-5 shadow-lg shadow-indigo-950/5 ring-1 ring-slate-200 sm:px-7">
            @foreach ($services as $name => $state)
                <div class="flex flex-wrap items-center justify-between gap-3 py-6">
                    <dt class="text-lg font-bold">{{ $name }}</dt>
                    <dd @class([
                        'inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-sm font-semibold',
                        'bg-teal-50 text-teal-800' => $state === 'Siap',
                        'bg-rose-50 text-rose-800' => $state === 'Terhambat',
                        'bg-amber-50 text-amber-900' => $state === 'Belum terverifikasi',
                        'bg-slate-100 text-slate-700' => $state === 'Belum tersedia',
                    ])><span aria-hidden="true" class="h-2 w-2 rounded-full bg-current"></span>{{ $state }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-6 text-sm leading-6 text-slate-600">Status umum ini berdasarkan catatan terakhir dan dapat tertunda hingga 30 detik. Jika Anda sudah mengirim pesanan atau melakukan pembayaran, periksa riwayat di panel member sebelum mencoba lagi.</p>
        <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
            <a class="inline-flex min-h-11 items-center rounded-xl bg-indigo-700 px-5 font-semibold text-white hover:bg-indigo-800" href="{{ route('status') }}">Perbarui status</a>
            <a class="inline-flex min-h-11 items-center font-semibold text-indigo-800 underline" href="{{ route('home') }}">Kembali ke beranda</a>
        </div>
    </main>
</body>
</html>
