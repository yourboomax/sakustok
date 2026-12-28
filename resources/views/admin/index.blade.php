@php
    $rupiah = static fn (int $value) => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.');
    $number = static fn (int $value) => number_format($value, 0, ',', '.');
    $today = end($trend);
    $scan = $lastScan ? \Illuminate\Support\Carbon::parse($lastScan)->timezone('Asia/Jakarta')->format('d/m H:i').' WIB' : null;
    $todo = [
        ['Transaksi tertahan', $stale, 'Lebih dari 15 menit', 'clock', route('admin.transactions.index', ['stale' => 1, 'mode' => 'production', 'from' => $operationsFrom])],
        ['Deposit perlu tinjauan', $deposits, 'Cocokkan pembayaran', 'wallet', route('admin.deposits.index', ['review' => 1])],
        ['Persetujuan', $approvals, 'Menunggu admin', 'check', route('admin.approvals.index')],
        ['Tiket menunggu admin', $waitingTickets, 'Belum dibalas', 'chat', route('admin.tickets.index', ['status' => 'open'])],
        ['Kasus anti-fraud', $openAlerts, $scan ? 'Dipindai '.$scan : 'Belum pernah dipindai', 'shield', route('admin.monitor.alerts')],
        ['Voucher lewat waktu', $overdueVouchers, 'Dana belum kembali', 'ticket', route('admin.transfers.index', ['status' => 'overdue'])],
        ['Webhook gagal', $failedWebhooks, '24 jam terakhir', 'api', route('admin.monitor.logs', ['source' => 'webhooks', 'recent' => 1, 'errors' => 1])],
        ['Pekerjaan gagal', $failedJobs, '24 jam terakhir', 'pulse', route('admin.monitor.logs', ['source' => 'jobs', 'recent' => 1])],
    ];
    $open = count(array_filter($todo, static fn ($item) => $item[1] > 0));
    $quick = [
        ['Atur margin', 'prices', route('admin.pricing.index')], ['Daftar produk', 'layers', route('admin.products.index')],
        ['Seller', 'transfer', route('admin.products.sellers')], ['Transaksi', 'order', route('admin.transactions.index')],
        ['Deposit', 'wallet', route('admin.deposits.index')], ['Member', 'people', route('admin.members.index')],
        ['Semua log', 'search', route('admin.monitor.logs')], ['Pengumuman', 'bell', route('admin.announcements.index')],
    ];
@endphp
<x-admin.layout title="Ringkasan operasional">
    <div class="member-board">
        <div class="board-row board-summary">
            <section class="wallet-face" aria-label="Omzet">
                <svg class="wallet-rings" aria-hidden="true" viewBox="0 0 420 300" fill="none">
                    @for ($r = 0; $r < 12; $r++)
                        <ellipse cx="310" cy="146" rx="{{ 77 + $r * 11 }}" ry="{{ 110 + $r * 8 }}" transform="rotate({{ 19 + $r * 4 }} 310 146)" stroke="currentColor"/>
                    @endfor
                </svg>
                <div>
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm font-semibold">
                        <h2 class="text-sm font-semibold">Omzet penjualan sukses</h2>
                        <span class="wallet-chip"><x-sks-icon name="clock" size="15" />{{ \App\Services\FinancialReport::PRESETS[$report->period] }}</span>
                    </div>
                    <p class="wallet-amount tabular-nums">{{ $rupiah($finance['revenue']) }}</p>
                    <p class="mt-1 text-sm text-indigo-100">{{ $report->start->format('d/m/Y') }}{{ $report->until->equalTo($report->start) ? '' : ' – '.$report->until->format('d/m/Y') }} · berdasarkan waktu selesai</p>
                </div>
                <div class="wallet-links">
                    <a href="#keuangan"><x-sks-icon name="chart" size="18" />Rincian keuangan</a>
                    <a href="{{ route('admin.reconciliation') }}"><x-sks-icon name="bank" size="18" />Rekonsiliasi</a>
                </div>
            </section>
            <section class="board-card board-metrics">
                <div class="board-title"><h2>Transaksi hari ini</h2><a href="{{ route('admin.transactions.index', ['mode' => 'production', 'today' => 1]) }}">Lihat semua <x-sks-icon name="arrow" size="16" /></a></div>
                <dl>
                    @foreach (['success' => 'Berhasil', 'pending' => 'Diproses', 'failed' => 'Gagal'] as $status => $label)
                        <div>
                            <dt><span class="dot-{{ $status }}"></span>{{ $label }}</dt>
                            <dd><a class="hover:underline" href="{{ route('admin.transactions.index', ['mode' => 'production', 'status' => $status, 'today' => 1]) }}">{{ $number($counts[$status] ?? 0) }}</a></dd>
                        </div>
                    @endforeach
                </dl>
                <div class="board-total"><span>Nilai pesanan berhasil</span><strong class="tabular-nums">{{ $rupiah($today['sales']) }}</strong></div>
            </section>
        </div>

        <section class="board-card" aria-labelledby="todo-heading">
            <div class="board-title">
                <h2 id="todo-heading">Perlu tindakan</h2>
                <span class="text-sm font-semibold text-slate-600">{{ $open ? $open.' jenis menunggu' : 'Tidak ada yang menunggu' }}</span>
            </div>
            <div class="admin-todo">
                @foreach ($todo as [$label, $total, $hint, $icon, $href])
                    <a href="{{ $href }}" @if ($total > 0) data-open @endif>
                        <span class="admin-todo-icon"><x-sks-icon :name="$icon" size="19" /></span>
                        <span class="min-w-0"><strong>{{ $label }}</strong><small>{{ $hint }}</small></span>
                        <b>{{ $number($total) }}</b>
                    </a>
                @endforeach
            </div>
        </section>

        <div class="admin-split">
            <section class="board-card" aria-labelledby="trend-heading">
                <div class="board-title"><h2 id="trend-heading">Pesanan 14 hari terakhir</h2></div>
                <x-admin.trend :days="$trend" />
            </section>
            <section class="board-card admin-source">
                @if ($source)
                    <div class="board-title"><h2>Sumber produk · Omnisaku</h2></div>
                    <p class="admin-figure">{{ $number($source['ready']) }} SKU aktif</p>
                    <p class="text-sm leading-6 text-slate-600">{{ $source['at'] ? 'Katalog diperbarui '.$source['at']->timezone('Asia/Jakarta')->format('d/m/Y H:i').' WIB' : 'Katalog belum pernah disinkronkan.' }}</p>
                    <p @class(['rounded-xl p-3 text-sm leading-6', 'bg-amber-50 text-amber-950' => $source['issue'], 'bg-emerald-50 text-emerald-900' => ! $source['issue']])>{{ $source['issue'] ?? 'Pesanan baru diterima.' }}</p>
                @else
                    <div class="board-title"><h2>Saldo Digiflazz</h2></div>
                    <p class="admin-figure">{{ $balance ? $rupiah($balance['amount']) : 'Belum diperiksa' }}</p>
                    <p class="text-sm leading-6 text-slate-600">{{ $balance ? 'Terakhir diperiksa '.$balance['as_of'].' WIB' : 'Perbarui untuk melihat saldo pemasok.' }}</p>
                    @if (\App\Services\TradingMode::ordersEnabled())
                        <form method="POST" action="{{ route('admin.balance') }}">@csrf<button type="submit" class="sks-secondary"><x-sks-icon name="wallet" size="18" />Perbarui saldo</button></form>
                    @else
                        <p class="text-sm leading-6 text-slate-600">Saldo pemasok belum terhubung. Periksa kredensial resmi sebelum mengaktifkan transaksi.</p>
                    @endif
                @endif
                <dl class="admin-facts mt-auto">
                    <div><dt>Total member</dt><dd><a class="hover:underline" href="{{ route('admin.members.index') }}">{{ $number($members) }}</a></dd></div>
                    <div><dt>Izin Premium</dt><dd><a class="hover:underline" href="{{ route('admin.members.index', ['premium' => 1]) }}">{{ $number($premium) }}</a></dd></div>
                </dl>
                <a class="sks-secondary" href="{{ route('admin.monitor.index') }}"><x-sks-icon name="pulse" size="17" />Buka monitoring</a>
            </section>
        </div>

        <nav class="board-card" aria-labelledby="quick-heading">
            <div class="board-title"><h2 id="quick-heading">Akses cepat</h2></div>
            <div class="admin-quick">
                @foreach ($quick as [$label, $icon, $href])
                    <a href="{{ $href }}"><span class="admin-todo-icon"><x-sks-icon :name="$icon" size="21" /></span>{{ $label }}</a>
                @endforeach
            </div>
        </nav>

        <div class="admin-split">
            <section class="board-card">
                <div class="board-title"><h2>Antrean tinjauan · 31 hari terakhir</h2><a href="{{ route('admin.transactions.index', ['mode' => 'production', 'review' => 1]) }}">Semua tinjauan <x-sks-icon name="arrow" size="16" /></a></div>
                <x-admin.orders :orders="$orders" />
            </section>
            <x-admin.notifications :panel="true" />
        </div>
    </div>

    <x-admin.card title="Rincian keuangan" id="keuangan">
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
        <dl class="admin-tiles">
            <div class="admin-tile"><dt>Total omzet</dt><dd>{{ $rupiah($finance['revenue']) }}</dd><p>Tanpa deposit dan transaksi pending</p></div>
            <div class="admin-tile" data-state="good"><dt>Laba kotor terverifikasi</dt><dd>{{ $rupiah($finance['verifiedProfit']) }}</dd><p>Margin {{ $finance['margin'] === null ? 'Tidak tersedia' : number_format($finance['margin'], 2, ',', '.').'%' }}</p></div>
        </dl>
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ([
                'Biaya terverifikasi' => [
                    'Omzet terverifikasi' => $rupiah($finance['verifiedRevenue']),
                    'Biaya pemasok terverifikasi' => $rupiah($finance['verifiedCost']),
                ],
                'Biaya belum terverifikasi' => [
                    'Omzet sukses dengan biaya belum terverifikasi' => $rupiah($finance['unverifiedRevenue']),
                    'Omzet dengan biaya estimasi' => $rupiah($finance['estimatedRevenue']),
                    'Biaya estimasi' => $rupiah($finance['estimatedCost']),
                    'Laba sementara' => $rupiah($finance['provisionalProfit']),
                ],
                'Yang masih perlu dicocokkan' => [
                    'Eksposur biaya belum terverifikasi' => $rupiah($finance['exposure']),
                    'Transaksi sukses belum terverifikasi' => $number($finance['unverifiedCount']),
                    'Biaya tidak diketahui' => $number($finance['counts']['unknown']),
                    'Biaya dalam sengketa' => $number($finance['counts']['disputed']),
                ],
                'Yang belum selesai' => [
                    'Transaksi pending' => $number($finance['pending']),
                    'Pending di atas batas biaya' => $number($finance['counts']['held']),
                    'Usia tertua yang belum selesai' => $finance['oldest']?->locale('id')->diffForHumans(null, true) ?? 'Tidak ada',
                ],
            ] as $title => $metrics)
                <section class="admin-ledger">
                    <h3>{{ $title }}</h3>
                    <dl>
                        @foreach ($metrics as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
                    </dl>
                </section>
            @endforeach
        </div>
        <p class="text-sm leading-6 text-slate-600">Laba sementara bisa berubah setelah biaya pemasok dicocokkan. Biaya yang tidak diketahui atau dalam sengketa tidak masuk hitungan laba.</p>
        <a class="sks-primary" href="{{ route('admin.reconciliation', ['from' => $report->start->toDateString(), 'until' => $report->until->toDateString()]) }}">Periksa biaya pemasok</a>
    </x-admin.card>
</x-admin.layout>
