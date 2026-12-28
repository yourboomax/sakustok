<x-admin.layout title="Ringkasan operasional">
    <div class="admin-overview">
    @if ($source)
    <section class="portal-hero admin-wallet">
        <div><h2 class="text-sm font-semibold text-indigo-100">Sumber produk · Omnisaku</h2>
            <p class="my-2 text-3xl font-bold tabular-nums">{{ number_format($source['ready'], 0, ',', '.') }} SKU aktif</p>
            <p class="text-sm text-teal-100">{{ $source['at'] ? 'Katalog diperbarui '.$source['at']->timezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : 'Katalog belum pernah disinkronkan.' }}</p>
        </div>
        <div class="max-w-md space-y-3 text-sm leading-6 text-teal-100">
            <p>{{ $source['issue'] ?? 'Pesanan baru diterima. Modal mengikuti Omnisaku tanpa margin antaraplikasi.' }}</p>
            <a class="sks-secondary" href="{{ route('admin.monitor.products') }}">Monitoring produk <x-sks-icon name="arrow" size="16" /></a>
        </div>
    </section>
    @else
    <section class="portal-hero admin-wallet">
        <div><h2 class="text-sm font-semibold text-indigo-100">Saldo Digiflazz</h2>
            <p class="my-2 text-3xl font-bold tabular-nums">{{ $balance ? 'Rp'.number_format($balance['amount'], 0, ',', '.') : 'Belum diperiksa' }}</p>
            <p class="text-sm text-teal-100">{{ $balance ? 'Terakhir diperiksa '.$balance['as_of'].' WIB' : 'Perbarui untuk melihat saldo pemasok.' }}</p>
        </div>
        @if (\App\Services\TradingMode::ordersEnabled())
            <form method="POST" action="{{ route('admin.balance') }}">@csrf<button type="submit" class="sks-secondary"><x-sks-icon name="wallet" size="18" />Perbarui saldo</button></form>
        @else
            <p class="max-w-md text-sm leading-6 text-teal-100">Saldo pemasok belum terhubung. Periksa kredensial resmi sebelum mengaktifkan transaksi.</p>
        @endif
    </section>
    @endif
    <section class="admin-health member-card">
        <x-sks-icon name="pulse" size="30" />
        <div>
            <h2 class="font-bold">Keamanan dan operasional</h2>
            <p class="mt-1 text-sm text-slate-600">{{ $openAlerts }} kasus belum selesai · {{ $lastScan ? 'Terakhir dipindai '.\Illuminate\Support\Carbon::parse($lastScan)->timezone('Asia/Jakarta')->format('d/m H:i').' WIB' : 'Belum pernah dipindai' }}</p>
        </div>
        <a class="sks-secondary" href="{{ route('admin.monitor.index') }}">Buka monitoring <x-sks-icon name="arrow" size="16" /></a>
    </section>
    </div>
    <x-admin.notifications :panel="true" />
    <x-admin.card title="Keuangan transaksi sukses">
        <x-admin.financial-period :report="$report" />
        @if ($finance['unfinalizedSuccessCount'] > 0)
            <div role="alert" class="rounded-2xl border border-rose-300 bg-rose-50 p-4 text-sm leading-6 text-rose-900">
                <p class="font-bold">{{ $finance['unfinalizedSuccessCount'] }} transaksi sukses tidak memiliki waktu selesai.</p>
                <p>Transaksi ini tidak masuk omzet, biaya, atau laba pada periode mana pun. Periksa datanya.</p>
                <p class="flex flex-wrap gap-x-4 gap-y-1">
                    @foreach ($finance['unfinalizedSuccess'] as $anomaly)
                        <a class="break-all font-semibold underline" href="{{ route('admin.transactions.show', $anomaly->id) }}">{{ $anomaly->trx_id }}</a>
                    @endforeach
                </p>
            </div>
        @endif
        @php
            $rupiah = static fn (int $value) => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.');
            $countsByCost = $finance['counts'];
        @endphp
        <div class="admin-turnover rounded-2xl p-5">
            <h3 class="text-sm font-medium">Total omzet penjualan sukses</h3>
            <p class="my-1 break-all text-2xl font-bold tabular-nums sm:text-3xl">{{ $rupiah($finance['revenue']) }}</p>
            <p class="text-sm text-slate-600">Berdasarkan waktu selesai (WIB). Termasuk penjualan dengan biaya belum pasti. Deposit dan transaksi pending dikecualikan.</p>
        </div>
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ([
                'Biaya terverifikasi' => [
                    'Omzet terverifikasi' => $rupiah($finance['verifiedRevenue']),
                    'Biaya provider terverifikasi' => $rupiah($finance['verifiedCost']),
                    'Laba kotor terverifikasi' => $rupiah($finance['verifiedProfit']),
                    'Margin terverifikasi' => $finance['margin'] === null ? 'Tidak tersedia' : number_format($finance['margin'], 2, ',', '.').'%',
                ],
                'Biaya belum terverifikasi' => [
                    'Omzet sukses dengan biaya belum terverifikasi' => $rupiah($finance['unverifiedRevenue']),
                    'Omzet dengan biaya estimasi' => $rupiah($finance['estimatedRevenue']),
                    'Biaya estimasi' => $rupiah($finance['estimatedCost']),
                    'Laba sementara' => $rupiah($finance['provisionalProfit']),
                ],
            ] as $title => $metrics)
                <section @class(['min-w-0 rounded-2xl border p-4', 'border-teal-200 bg-teal-50' => $loop->first, 'border-amber-200 bg-amber-50' => $loop->last])>
                    <h3 class="mb-3 font-bold">{{ $title }}</h3>
                    <dl class="space-y-3 text-sm">
                        @foreach ($metrics as $label => $value)
                            <div class="flex flex-wrap justify-between gap-2"><dt>{{ $label }}</dt><dd class="break-all font-bold tabular-nums">{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                </section>
            @endforeach
        </div>
        <p class="text-sm leading-6 text-slate-700">Laba sementara dapat berubah setelah verifikasi pemasok. Perhitungan ini hanya mencakup transaksi dengan harga estimasi atau transkripsi operator. Biaya tidak diketahui dan biaya dalam sengketa tidak masuk perhitungan laba.</p>
        <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ([
                'Eksposur biaya belum terverifikasi' => $rupiah($finance['exposure']),
                'Transaksi sukses belum terverifikasi' => $finance['unverifiedCount'],
                'Biaya tidak diketahui' => $countsByCost['unknown'],
                'Biaya dalam sengketa' => $countsByCost['disputed'],
                'Transaksi pending' => $finance['pending'],
                'Pending di atas batas biaya' => $countsByCost['held'],
                'Usia tertua yang belum selesai' => $finance['oldest']?->locale('id')->diffForHumans(null, true) ?? 'Tidak ada',
            ] as $label => $value)
                <div class="min-w-0 rounded-xl bg-slate-50 p-3">
                    <dt class="text-sm text-slate-600">{{ $label }}</dt>
                    <dd class="mt-1 break-all text-lg font-bold tabular-nums">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="text-sm text-slate-600">Eksposur adalah total biaya tercatat untuk semua penjualan sukses yang biayanya belum terverifikasi. Pending dihitung berdasarkan tanggal pembuatan. Usia mencakup pending dan penjualan yang biayanya belum pasti dalam periode ini.</p>
        <a class="inline-flex rounded-xl bg-indigo-700 px-4 py-3 text-sm font-bold text-white" href="{{ route('admin.reconciliation', ['from' => $report->start->toDateString(), 'until' => $report->until->toDateString()]) }}">Periksa biaya pemasok</a>
    </x-admin.card>
    <h2 class="text-lg font-bold">Transaksi hari ini</h2>
    <div class="grid grid-cols-2 gap-3 xl:grid-cols-3">
        @foreach (['success' => 'Berhasil', 'pending' => 'Diproses', 'failed' => 'Gagal'] as $status => $label)
            <a class="portal-service rounded-2xl border bg-white p-5" href="{{ route('admin.transactions.index', ['mode' => 'production', 'status' => $status, 'today' => 1]) }}">
                <x-admin.status :value="$status" /><p class="mt-2 text-3xl font-bold">{{ $counts[$status] ?? 0 }}</p>
            </a>
        @endforeach
        @foreach ([
            ['Tertahan lebih dari 15 menit (31 hari terakhir)', $stale, route('admin.transactions.index', ['stale' => 1, 'mode' => 'production', 'from' => $operationsFrom])],
            ['Deposit perlu tinjauan', $deposits, route('admin.deposits.index', ['review' => 1])],
            ['Total member', $members, route('admin.members.index')],
            ['Tiket menunggu admin', $waitingTickets, route('admin.tickets.index', ['status' => 'open'])],
            ['Member dengan izin Premium', $premium, route('admin.members.index', ['premium' => 1])],
            ['Voucher lewat waktu', $overdueVouchers, route('admin.transfers.index', ['status' => 'overdue'])],
        ] as [$title, $count, $href])
            <a href="{{ $href }}" class="portal-service flex flex-col justify-between rounded-2xl border bg-white p-5 last:col-span-2 xl:last:col-span-1"><span class="text-sm font-semibold text-slate-600">{{ $title }}</span><p class="mt-2 text-3xl font-bold">{{ $count }}</p></a>
        @endforeach
    </div>
    <x-admin.card title="Antrean tinjauan · 31 hari terakhir">
        <x-admin.orders :orders="$orders" />
        <div class="flex flex-wrap gap-4 text-sm font-semibold text-indigo-700">
            <a href="{{ route('admin.transactions.index', ['mode' => 'production', 'review' => 1]) }}">Semua tinjauan</a>
            <a href="{{ route('admin.transactions.index', ['mode' => 'production', 'stale' => 1]) }}">Semua transaksi tertahan</a>
        </div>
    </x-admin.card>
</x-admin.layout>
