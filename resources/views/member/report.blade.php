@php($periods = \App\Actions\MemberPanel::PERIODS)
<x-app-layout title="Laporan transaksi">
    <x-member-page heading="Laporan transaksi" description="Ringkasan pesanan sejak {{ $start->format('d/m/Y') }} (WIB).">
        <nav aria-label="Periode laporan" class="flex flex-wrap gap-2">
            @foreach ($periods as $key => $label)
                <a href="{{ route('reports.index', ['periode' => $key]) }}" @class(['min-h-11 rounded-xl px-4 py-3 text-sm font-semibold', 'bg-indigo-700 text-white' => $period === $key, 'bg-white text-indigo-800 ring-1 ring-indigo-100' => $period !== $key]) @if ($period === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
            <x-stat-tile label="Total transaksi" :value="number_format($totals['total'], 0, ',', '.')" />
            <x-stat-tile label="Berhasil" :value="number_format($totals['success'], 0, ',', '.')" :hint="$totals['rate'] === null ? null : 'Tingkat berhasil '.$totals['rate'].'%'" />
            <x-stat-tile label="Diproses" :value="number_format($totals['pending'], 0, ',', '.')" />
            <x-stat-tile label="Gagal" :value="number_format($totals['failed'], 0, ',', '.')" hint="Saldo dikembalikan otomatis" />
            <x-stat-tile label="Pengeluaran" :value="'Rp'.number_format($totals['spent'], 0, ',', '.')" hint="Dari transaksi berhasil" />
        </div>
        <section class="member-card">
            <h2 class="text-lg font-bold">Per layanan</h2>
            <div class="mt-2 divide-y text-sm">
                <div class="grid grid-cols-[1.6fr_1fr_1fr_1.2fr] gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500">
                    <span>Layanan</span><span class="text-right">Transaksi</span><span class="text-right">Berhasil</span><span class="text-right">Pengeluaran</span>
                </div>
                @forelse ($byBrand as $row)
                    <div class="grid grid-cols-[1.6fr_1fr_1fr_1.2fr] gap-3 py-3 tabular-nums">
                        <span class="min-w-0 break-words font-semibold">{{ $row->brand ?: 'Lainnya' }}</span>
                        <span class="text-right">{{ number_format($row->total, 0, ',', '.') }}</span>
                        <span class="text-right">{{ number_format($row->success, 0, ',', '.') }}</span>
                        <span class="text-right">Rp{{ number_format($row->spent, 0, ',', '.') }}</span>
                    </div>
                @empty
                    <p class="py-4 text-slate-600">Belum ada transaksi pada periode ini.</p>
                @endforelse
            </div>
        </section>
    </x-member-page>
</x-app-layout>
