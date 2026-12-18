<x-admin.layout title="Ringkasan operasional">
    <section class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-6 sm:p-8">
        <div><h2 class="text-sm font-semibold text-indigo-100">Saldo Digiflazz{{ config('h2h.driver') === 'mock' ? ' · simulasi' : '' }}</h2>
            <p class="my-2 text-3xl font-bold tabular-nums">{{ $balance ? 'Rp'.number_format($balance['amount'], 0, ',', '.') : 'Belum diperiksa' }}</p>
            <p class="text-sm text-teal-100">{{ $balance ? 'Terakhir diperiksa '.$balance['as_of'].' WIB' : 'Perbarui untuk melihat saldo pemasok.' }}</p>
        </div>
        <form method="POST" action="{{ route('admin.balance') }}">@csrf<x-portal-action icon="saldo">Perbarui saldo</x-portal-action></form>
    </section>
    <h2 class="text-lg font-bold">Transaksi panel hari ini</h2>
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
    <x-admin.card title="Antrean tinjauan"><x-admin.orders :orders="$orders" /></x-admin.card>
</x-admin.layout>
