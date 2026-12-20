<x-admin.layout title="Ringkasan operasional">
    <section class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-6 sm:p-8">
        <div><h2 class="text-sm font-semibold text-indigo-100">Saldo Digiflazz</h2>
            <p class="my-2 text-3xl font-bold tabular-nums">{{ $balance ? 'Rp'.number_format($balance['amount'], 0, ',', '.') : 'Belum diperiksa' }}</p>
            <p class="text-sm text-teal-100">{{ $balance ? 'Terakhir diperiksa '.$balance['as_of'].' WIB' : 'Perbarui untuk melihat saldo pemasok.' }}</p>
        </div>
        @if (\App\Services\TradingMode::ordersEnabled())
            <form method="POST" action="{{ route('admin.balance') }}">@csrf<x-portal-action icon="saldo">Perbarui saldo</x-portal-action></form>
        @else
            <p class="max-w-md text-sm leading-6 text-teal-100">Saldo pemasok belum terhubung. Periksa kredensial resmi sebelum mengaktifkan transaksi.</p>
        @endif
    </section>
    <section class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-indigo-100 bg-white p-5">
        <div>
            <h2 class="font-bold">Keamanan dan operasional</h2>
            <p class="mt-1 text-sm text-slate-600">{{ $openAlerts }} kasus belum selesai · {{ $lastScan ? 'Terakhir dipindai '.\Illuminate\Support\Carbon::parse($lastScan)->timezone('Asia/Jakarta')->format('d/m H:i').' WIB' : 'Belum pernah dipindai' }}</p>
        </div>
        <a class="rounded-xl bg-indigo-700 px-4 py-3 text-sm font-bold text-white hover:bg-indigo-800" href="{{ route('admin.monitor.index') }}">Buka monitoring</a>
    </section>
    <h2 class="text-lg font-bold">Transaksi hari ini</h2>
    <div class="grid grid-cols-2 gap-3 xl:grid-cols-3">
        @foreach (['success' => 'Berhasil', 'pending' => 'Diproses', 'failed' => 'Gagal'] as $status => $label)
            <a class="portal-service rounded-2xl border bg-white p-5" href="{{ route('admin.transactions.index', ['mode' => 'production', 'status' => $status, 'today' => 1]) }}">
                <x-admin.status :value="$status" /><p class="mt-2 text-3xl font-bold">{{ $counts[$status] ?? 0 }}</p>
            </a>
        @endforeach
        @foreach ([['Tertahan lebih dari 15 menit', $stale, route('admin.transactions.index', ['stale' => 1, 'mode' => 'production'])], ['Deposit perlu tinjauan', $deposits, route('admin.deposits.index', ['review' => 1])], ['Total member', $members, route('admin.members.index')]] as [$title, $count, $href])
            <a href="{{ $href }}" class="portal-service rounded-2xl border bg-white p-5"><span class="text-sm font-semibold text-slate-600">{{ $title }}</span><p class="mt-2 text-3xl font-bold">{{ $count }}</p></a>
        @endforeach
    </div>
    <h2 class="text-lg font-bold">Keuangan transaksi sukses</h2>
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        @foreach (['Hari ini' => 'today', 'Bulan ini' => 'month'] as $label => $period)
            @php($omzet = $revenue[$period]) @php($modal = $cost[$period])
            <a class="portal-service rounded-2xl border bg-white p-5" href="{{ route('admin.transactions.index', ['mode' => 'production', 'status' => 'success']) }}">
                <span class="text-sm font-semibold text-slate-600">Omzet {{ $label }}</span>
                <p class="mt-2 text-2xl font-bold tabular-nums">Rp{{ number_format($omzet, 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-slate-600">Modal Rp{{ number_format($modal, 0, ',', '.') }} · Laba <strong class="text-teal-800">Rp{{ number_format($omzet - $modal, 0, ',', '.') }}</strong></p>
            </a>
        @endforeach
    </div>
    <x-admin.card title="Antrean tinjauan"><x-admin.orders :orders="$orders" /></x-admin.card>
</x-admin.layout>
