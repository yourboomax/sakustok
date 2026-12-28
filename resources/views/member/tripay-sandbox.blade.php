@php
    $step = isset($bill) ? 3 : (isset($review) ? 2 : 1);
    $money = static fn (int $n) => 'Rp'.number_format($n, 0, ',', '.');
    $summary = $bill ?? $review ?? null;
    $state = $bill['status'] ?? null;
    $labels = ['unpaid' => 'Menunggu pembayaran', 'paid' => 'Pembayaran berhasil', 'expired' => 'Kedaluwarsa',
        'failed' => 'Pembayaran gagal', 'refund' => 'Dana dikembalikan', 'review' => 'Perlu diperiksa', 'creating' => 'Sedang diterbitkan'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Isi saldo · SakuStok</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-panel min-h-screen bg-no-repeat font-sans antialiased">
    <main class="mx-auto w-full max-w-xl px-4 pb-12 pt-6 sm:pt-12">
        <header class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('home') }}"><x-application-logo class="w-40 sm:w-48" /></a>
            <span class="fund-method"><x-sks-icon name="shield" size="16" />Deposit</span>
        </header>
        <section class="member-card fund-review" aria-labelledby="sandbox-title">
            <ol aria-label="Tahap deposit" class="flex gap-2 text-xs font-bold">
                @foreach (['Pilihan', 'Rincian', 'Tagihan'] as $label)
                    <li @if ($loop->iteration === $step) aria-current="step" @endif
                        @class(['flex-1 border-t-4 pt-2', 'border-indigo-600 text-indigo-800' => $loop->iteration <= $step, 'border-slate-200 text-slate-600' => $loop->iteration > $step])>
                        {{ $loop->iteration }}. {{ $label }}
                    </li>
                @endforeach
            </ol>
            <div>
                <h1 id="sandbox-title" class="text-xl font-extrabold tracking-tight sm:text-2xl">{{ [1 => 'Isi saldo', 2 => 'Rincian deposit', 3 => 'Tagihan deposit'][$step] }}</h1>
                <div class="mt-3"><x-tripay-notice /></div>
            </div>
            @if ($errors->any())
                <p role="alert" class="rounded-lg bg-rose-50 p-3 text-sm font-semibold text-rose-900">{{ $errors->first() }}</p>
            @endif
            @if (isset($amounts))
                <x-tripay-amounts :amounts="$amounts" :channels="$channels" />
            @else
                <div class="fund-title">
                    <h2 class="flex items-center gap-2"><x-sks-icon :name="$summary['kind']" size="21" />{{ $summary['label'] }}</h2>
                    @if ($state)
                        <span @class(['fund-balance' => $state === 'paid', 'fund-method' => $state !== 'paid']) role="status">{{ $labels[$state] }}</span>
                    @endif
                </div>
                <dl class="fund-lines">
                    <div><dt>Nominal deposit</dt><dd>{{ $money($summary['nominal']) }}</dd></div>
                    <div><dt>Biaya kanal</dt><dd>{{ $money($summary['channel']) }}</dd></div>
                    <div class="fund-total"><dt>Total bayar</dt><dd>{{ $money($summary['total']) }}</dd></div>
                </dl>
                @if (isset($review))
                    <form method="POST" action="{{ route('tripay.sandbox.store') }}" class="space-y-4" x-data="{ sent: false }"
                          @submit="sent ? $event.preventDefault() : sent = true" @pageshow.window="sent = false">
                        @csrf
                        <input type="hidden" name="quote" value="{{ $review['quote'] }}">
                        <p class="fund-caption">Rincian ini berlaku sampai {{ $review['until'] }} WIB.</p>
                        <label class="flex items-start gap-3 text-sm leading-6">
                            <input type="checkbox" name="terms" value="1" required class="mt-1 rounded text-indigo-700 focus:ring-indigo-500">
                            <span>Saya menyetujui nominal, biaya, dan ketentuan deposit.</span>
                        </label>
                        <button class="sks-primary w-full" type="submit" :disabled="sent" x-text="sent ? 'Menerbitkan…' : 'Buat tagihan'">Buat tagihan</button>
                    </form>
                    <a class="reseller-link self-center" href="{{ auth()->check() ? route('deposits.create') : route('tripay.sandbox.index') }}">Ubah metode atau nominal</a>
                @else
                    @if ($bill['code'])
                        @if ($bill['checkout'])
                            <a class="sks-secondary w-full" href="{{ $bill['code'] }}" target="_blank" rel="noopener noreferrer">
                                {{ $bill['kind'] === 'qr' ? 'Lihat QRIS di TriPay' : 'Lihat petunjuk di TriPay' }}
                            </a>
                        @elseif ($bill['kind'] === 'qr')
                            <div x-data="paymentCode" x-init="draw()" class="fund-qr mx-auto text-center">
                                <canvas x-cloak x-ref="canvas" data-payload="{{ $bill['code'] }}" x-show="ready"
                                        role="img" aria-label="QRIS untuk tagihan ini"></canvas>
                                <button x-cloak x-show="ready" type="button" class="reseller-link min-h-11" @click="download()">Unduh QRIS</button>
                                <p x-cloak x-show="failed" role="alert">QRIS belum dapat ditampilkan. Muat ulang halaman.</p>
                                <noscript>Aktifkan JavaScript untuk melihat kode QRIS.</noscript>
                            </div>
                        @elseif ($bill['kind'] === 'bank')
                            <div x-data="paymentCode" class="rounded-xl bg-indigo-50 p-4 text-indigo-950">
                                <p class="text-sm font-semibold">Nomor VA {{ str_replace(' Virtual Account', '', $bill['label']) }}</p>
                                <p x-ref="account" class="mt-1 break-all text-xl font-extrabold tabular-nums">{{ $bill['code'] }}</p>
                                <button x-cloak class="reseller-link mt-1 min-h-11" type="button" @click="copy()" x-text="copied ? 'Tersalin' : 'Salin nomor VA'">Salin nomor VA</button>
                            </div>
                        @endif
                        <p class="text-sm">Berlaku sampai {{ $bill['until'] }} WIB</p>
                        <p class="text-sm leading-6">Gunakan referensi di bawah untuk mencocokkan pembayaran di dasbor TriPay.</p>
                    @elseif ($state === 'paid')
                        <p class="rounded-xl bg-emerald-50 p-4 font-semibold text-emerald-900">TriPay sudah mengonfirmasi pembayaran ini.</p>
                    @elseif ($bill['recoverable'])
                        <p role="status" class="rounded-xl bg-amber-50 p-4 text-amber-950">Tagihan belum terkonfirmasi. Periksa kembali untuk mencari tagihan yang sama di TriPay tanpa menerbitkan tagihan baru.</p>
                    @elseif (in_array($state, ['creating', 'review'], true))
                        <p role="status" class="rounded-xl bg-amber-50 p-4 text-amber-950">Status belum tersedia. Periksa kembali dengan referensi yang sama.</p>
                    @endif
                    <dl class="space-y-3 text-sm">
                        @if ($bill['reference'])
                            <div><dt class="fund-caption">Referensi TriPay</dt><dd class="break-all font-mono">{{ $bill['reference'] }}</dd></div>
                        @endif
                        <div><dt class="fund-caption">Referensi SakuStok</dt><dd class="break-all font-mono">{{ $bill['ref'] }}</dd></div>
                        <div><dt class="fund-caption">Notifikasi TriPay</dt><dd>{{ $bill['callback'] ? 'Tanda tangan terverifikasi' : 'Belum diterima' }}</dd></div>
                    </dl>
                    @if (session('sandbox_checked') && $state === 'unpaid')
                        <p role="status" class="fund-caption">TriPay belum menerima pembayaran.</p>
                    @endif
                    @if ($state === 'unpaid' || $bill['recoverable'])
                        <form method="POST" action="{{ route('tripay.sandbox.refresh', $bill['ref']) }}">
                            @csrf
                            <button class="sks-primary w-full" type="submit">{{ $bill['recoverable'] ? 'Cari tagihan' : 'Cek status' }}</button>
                        </form>
                    @elseif (in_array($state, ['creating', 'review'], true))
                        <a class="sks-secondary" href="{{ route('tripay.sandbox.show', $bill['ref']) }}">Muat ulang status</a>
                    @else
                        <a class="sks-secondary" href="{{ auth()->check() ? route('deposits.create') : route('tripay.sandbox.index') }}">Isi saldo lagi</a>
                    @endif
                @endif
            @endif
        </section>
        <footer class="mt-5 flex flex-wrap justify-center gap-x-5 gap-y-3 text-sm font-semibold text-slate-700">
            <div class="w-full text-center"><x-support-whatsapp /></div>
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
