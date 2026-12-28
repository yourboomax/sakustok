@php
    $step = isset($bill) ? 3 : (isset($review) ? 2 : 1);
    $money = static fn (int $n) => 'Rp'.number_format($n, 0, ',', '.');
    $summary = $bill ?? $review ?? null;
    $state = $bill['status'] ?? null;
    $labels = ['unpaid' => 'Menunggu simulasi', 'paid' => 'Simulasi berhasil', 'expired' => 'Kedaluwarsa',
        'failed' => 'Simulasi gagal', 'refund' => 'Pengembalian simulasi', 'review' => 'Perlu diperiksa', 'creating' => 'Sedang diterbitkan'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Simulasi deposit TriPay · SakuStok</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-panel min-h-screen bg-no-repeat font-sans antialiased">
    <main class="mx-auto w-full max-w-xl px-4 pb-12 pt-6 sm:pt-12">
        <header class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('home') }}"><x-application-logo class="w-40 sm:w-48" /></a>
            <span class="fund-method"><x-sks-icon name="shield" size="16" />TriPay Sandbox</span>
        </header>
        <section class="member-card fund-review" aria-labelledby="sandbox-title">
            <ol aria-label="Tahap simulasi" class="flex gap-2 text-xs font-bold">
                @foreach (['Nominal', 'Rincian', 'Tagihan'] as $label)
                    <li @if ($loop->iteration === $step) aria-current="step" @endif
                        @class(['flex-1 border-t-4 pt-2', 'border-indigo-600 text-indigo-800' => $loop->iteration <= $step, 'border-slate-200 text-slate-600' => $loop->iteration > $step])>
                        {{ $loop->iteration }}. {{ $label }}
                    </li>
                @endforeach
            </ol>
            <div>
                <h1 id="sandbox-title" class="text-xl font-extrabold tracking-tight sm:text-2xl">{{ [1 => 'Simulasi deposit', 2 => 'Periksa rincian uji', 3 => 'Tagihan simulasi'][$step] }}</h1>
                <p class="mt-2 text-sm leading-6 text-slate-700">Gunakan simulator TriPay. <strong>Jangan transfer uang.</strong> Simulasi ini tidak menambah saldo belanja atau membuat pesanan.</p>
            </div>
            @if ($errors->any())
                <p role="alert" class="rounded-lg bg-rose-50 p-3 text-sm font-semibold text-rose-900">{{ $errors->first() }}</p>
            @endif
            <div class="fund-title">
                <h2 class="flex items-center gap-2"><x-sks-icon name="bank" size="21" />Mandiri Virtual Account</h2>
                @if ($state)
                    <span @class(['fund-balance' => $state === 'paid', 'fund-method' => $state !== 'paid']) role="status">{{ $labels[$state] }}</span>
                @endif
            </div>
            @if (isset($amounts))
                <form action="{{ route('tripay.sandbox.review') }}" method="POST" class="space-y-5">
                    @csrf
                    <fieldset>
                        <legend class="fund-label">Pilih nominal simulasi</legend>
                        <div class="mt-3 grid gap-2 sm:grid-cols-3">
                            @foreach ($amounts as $amount)
                                <label class="flex min-h-12 cursor-pointer items-center gap-2 rounded-xl border border-slate-300 px-3 font-bold tabular-nums has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50 has-[:checked]:text-indigo-900">
                                    <input type="radio" name="amount" value="{{ $amount }}" @checked($loop->first) class="text-indigo-700 focus:ring-indigo-500">
                                    {{ $money($amount) }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <button class="sks-primary w-full" type="submit">Periksa rincian</button>
                </form>
            @else
                <dl class="fund-lines">
                    <div><dt>Nominal uji</dt><dd>{{ $money($summary['nominal']) }}</dd></div>
                    <div><dt>Biaya kanal</dt><dd>{{ $money($summary['channel']) }}</dd></div>
                    <div class="fund-total"><dt>Total simulasi</dt><dd>{{ $money($summary['total']) }}</dd></div>
                </dl>
                @if (isset($review))
                    <form method="POST" action="{{ route('tripay.sandbox.store') }}" class="space-y-4" x-data="{ sent: false }"
                          @submit="sent ? $event.preventDefault() : sent = true" @pageshow.window="sent = false">
                        @csrf
                        <input type="hidden" name="quote" value="{{ $review['quote'] }}">
                        <p class="fund-caption">Rincian ini berlaku sampai {{ $review['until'] }} WIB. Saldo asli tetap sama.</p>
                        <label class="flex items-start gap-3 text-sm leading-6">
                            <input type="checkbox" name="terms" value="1" required class="mt-1 rounded text-indigo-700 focus:ring-indigo-500">
                            <span>Saya menyetujui rincian simulasi dan memahami bahwa tagihan ini hanya untuk pengujian.</span>
                        </label>
                        <button class="sks-primary w-full" type="submit" :disabled="sent" x-text="sent ? 'Menerbitkan…' : 'Buat tagihan uji'">Buat tagihan uji</button>
                    </form>
                    <a class="reseller-link self-center" href="{{ route('tripay.sandbox.index') }}">Ubah nominal</a>
                @else
                    @if ($bill['code'])
                        <div class="rounded-xl bg-indigo-50 p-4 text-indigo-950">
                            <p class="text-sm font-semibold">Nomor VA uji Mandiri</p>
                            <p class="mt-1 break-all text-xl font-extrabold tabular-nums">{{ $bill['code'] }}</p>
                            <p class="mt-2 text-sm">Berlaku sampai {{ $bill['until'] }} WIB</p>
                        </div>
                        <p class="text-sm leading-6">Di dasbor TriPay, buka <strong>Sandbox → Transaksi</strong>. Pilih referensi berikut untuk menyimulasikan pembayaran. Kembali ke halaman ini untuk memeriksa hasilnya.</p>
                    @elseif ($state === 'paid')
                        <p class="rounded-xl bg-emerald-50 p-4 font-semibold text-emerald-900">Pembayaran uji terverifikasi. Saldo belanja tetap sama.</p>
                    @elseif ($bill['recoverable'])
                        <p role="status" class="rounded-xl bg-amber-50 p-4 text-amber-950">Tagihan belum terkonfirmasi. Periksa kembali untuk mencari tagihan yang sama di TriPay tanpa menerbitkan tagihan baru.</p>
                    @elseif (in_array($state, ['creating', 'review'], true))
                        <p role="status" class="rounded-xl bg-amber-50 p-4 text-amber-950">Hasil belum dapat dipastikan. Periksa referensi di dasbor Sandbox sebelum mencoba lagi.</p>
                    @endif
                    <dl class="space-y-3 text-sm">
                        @if ($bill['reference'])
                            <div><dt class="fund-caption">Referensi TriPay</dt><dd class="break-all font-mono">{{ $bill['reference'] }}</dd></div>
                        @endif
                        <div><dt class="fund-caption">Referensi SakuStok</dt><dd class="break-all font-mono">{{ $bill['ref'] }}</dd></div>
                        <div><dt class="fund-caption">Notifikasi TriPay</dt><dd>{{ $bill['callback'] ? 'Tanda tangan terverifikasi' : 'Belum diterima' }}</dd></div>
                    </dl>
                    @if (session('sandbox_checked') && $state === 'unpaid')
                        <p role="status" class="fund-caption">TriPay masih menunggu simulasi pembayaran.</p>
                    @endif
                    @if ($state === 'unpaid' || $bill['recoverable'])
                        <form method="POST" action="{{ route('tripay.sandbox.refresh', $bill['ref']) }}">
                            @csrf
                            <button class="sks-primary w-full" type="submit">{{ $bill['recoverable'] ? 'Cari tagihan uji' : 'Periksa status uji' }}</button>
                        </form>
                    @elseif (in_array($state, ['creating', 'review'], true))
                        <a class="sks-secondary" href="{{ route('tripay.sandbox.show', $bill['ref']) }}">Muat ulang status</a>
                    @else
                        <a class="sks-secondary" href="{{ route('tripay.sandbox.index') }}">Mulai simulasi baru</a>
                    @endif
                @endif
            @endif
        </section>
        <footer class="mt-5 flex flex-wrap justify-center gap-x-5 gap-y-3 text-sm font-semibold text-slate-700">
            @auth
                <a class="hover:underline" href="{{ route('deposits.create') }}">Kembali ke deposit</a>
            @else
                <a class="hover:underline" href="{{ route('home') }}">Beranda SakuStok</a>
            @endauth
            <a class="hover:underline" href="{{ route('company.page', 'ketentuan') }}#deposit">Ketentuan deposit</a>
        </footer>
    </main>
</body>
</html>
