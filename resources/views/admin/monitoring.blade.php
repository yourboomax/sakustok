<x-admin.layout title="Pusat monitoring">
    <x-admin.monitor-nav />
    <section class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-6 sm:p-8">
        <div>
            <p class="text-sm font-semibold text-teal-100">Anti-fraud · Akun dan transaksi</p>
            <h2 class="mt-2 text-3xl font-bold tracking-tight">{{ $alerts }} kasus belum selesai</h2>
            <p class="mt-2 text-sm">{{ $critical }} prioritas tinggi · {{ $lastScan ? 'Pemindaian terakhir '.$lastScan->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB' : 'Belum ada pemindaian' }}</p>
        </div>
        <form method="POST" action="{{ route('admin.monitor.scan') }}" x-data="{ busy: false }" @submit="busy = true">
            @csrf
            <button type="submit" :disabled="busy" class="min-h-12 rounded-xl bg-teal-200 px-5 font-bold text-slate-950 hover:bg-teal-100" x-text="busy ? 'Memeriksa…' : 'Pindai sekarang'">Pindai sekarang</button>
        </form>
    </section>
    <x-admin.readiness :report="$readiness" :cases="$attention" />
    @if ($overdue)
        <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950">Belum ada pemindaian valid dalam {{ \App\Services\ServiceReadiness::SCAN_MINUTES }} menit terakhir. Periksa scheduler Laravel atau gunakan tombol Pindai sekarang. Data log tetap dapat diperiksa.</p>
    @endif
    <div class="grid grid-cols-2 gap-3 xl:grid-cols-3">
        @foreach ([
            ['Permintaan API', $apiCount, '24 jam terakhir', route('admin.monitor.logs', ['source' => 'api', 'recent' => 1])],
            ['Galat API', $apiErrors, 'HTTP 4xx dan 5xx · 24 jam', route('admin.monitor.logs', ['source' => 'api', 'recent' => 1, 'errors' => 1])],
            ['Webhook tak terkirim', $webhookErrors, 'Pengiriman gagal · 24 jam', route('admin.monitor.logs', ['source' => 'webhooks', 'recent' => 1, 'errors' => 1])],
            ['Job gagal', $failedJobs, '24 jam terakhir', route('admin.monitor.logs', ['source' => 'jobs', 'recent' => 1])],
            ['Transaksi tertahan', $stale, 'Lebih dari 15 menit'.($awaiting ? ' · '.$awaiting.' di antaranya menunggu dikirim Omnisaku' : ''), route('admin.transactions.index', ['stale' => 1, 'mode' => 'production'])],
            ['Deposit ditandai', $deposits, 'Perlu verifikasi', route('admin.deposits.index', ['review' => 1])],
        ] as [$label, $count, $detail, $url])
            <a href="{{ $url }}" class="portal-service rounded-2xl border border-indigo-100 bg-white p-4 sm:p-5">
                <p class="text-sm font-semibold text-slate-700">{{ $label }}</p>
                <p class="my-2 text-3xl font-bold tabular-nums">{{ number_format($count, 0, ',', '.') }}</p>
                <p class="text-xs text-slate-600">{{ $detail }}</p>
            </a>
        @endforeach
    </div>
    <div class="grid gap-5 xl:grid-cols-[1.5fr_1fr]">
        <x-admin.card title="Perlu ditindaklanjuti">
            @forelse ($recent as $case)
                <a href="{{ route('admin.monitor.alerts', ['case' => $case->id]) }}" class="block rounded-xl border p-4 text-sm hover:border-indigo-400">
                    <span @class(['font-bold', 'text-rose-800' => $case->level === 'critical', 'text-amber-900' => $case->level !== 'critical'])>{{ $case->level === 'critical' ? 'Tinggi' : 'Waspada' }}</span>
                    <strong> · #{{ $case->id }} {{ \App\Services\FraudMonitor::RULES[$case->rule][1] }}</strong>
                    <p class="mt-1 text-slate-600">{{ $case->summary }}</p>
                </a>
            @empty<p class="text-sm text-slate-600">Tidak ada kasus terbuka yang tercatat.</p>@endforelse
            <a class="inline-block py-2 text-sm font-bold text-indigo-700" href="{{ route('admin.monitor.alerts') }}">Lihat kasus dan aturan</a>
        </x-admin.card>
        <x-admin.card title="Antrean pemrosesan">
            <p class="text-sm text-slate-600">{{ $lateWebhooks }} webhook melewati jadwal lebih dari satu menit.</p>
            @if (config('queue.default') === 'database')
                @forelse ($queues as $queue)
                    <div class="border-t pt-3 text-sm"><strong>{{ $queue->queue }}</strong><p>{{ $queue->total }} job · {{ $queue->ready }} siap diproses</p></div>
                @empty<p class="text-sm text-slate-600">Antrean kosong. Ini tidak memastikan worker sedang aktif.</p>@endforelse
            @else
                <p class="text-sm text-slate-600">Rincian antrean hanya tersedia untuk driver database.</p>
            @endif
            <a class="inline-block py-2 text-sm font-bold text-indigo-700" href="{{ route('admin.reconciliation') }}">Periksa rekonsiliasi</a>
        </x-admin.card>
    </div>
</x-admin.layout>
