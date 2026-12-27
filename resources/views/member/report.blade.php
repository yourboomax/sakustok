@php($periods = \App\Actions\MemberPanel::PERIODS)
<x-app-layout title="Laporan transaksi">
    <x-member-page heading="Laporan transaksi" description="Ringkasan pesanan sejak {{ $start->format('d/m/Y') }} (WIB).">
        <x-member-groups route="reports.index" :group="$group" />
        <nav aria-label="Periode laporan" class="report-periods">
            @foreach ($periods as $key => $label)
                <a href="{{ route('reports.index', ['periode' => $key, 'grup' => $group]) }}" @class(['min-h-11 rounded-xl px-4 py-3 text-sm font-semibold', 'bg-indigo-700 text-white' => $period === $key, 'bg-white text-indigo-800 ring-1 ring-indigo-100' => $period !== $key]) @if ($period === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="report-stats">
            <x-stat-tile label="Total transaksi" :value="number_format($totals['total'], 0, ',', '.')" />
            <x-stat-tile label="Berhasil" :value="number_format($totals['success'], 0, ',', '.')" :hint="$totals['rate'] === null ? null : 'Tingkat berhasil '.$totals['rate'].'%'" />
            <x-stat-tile label="Diproses" :value="number_format($totals['pending'], 0, ',', '.')" />
            <x-stat-tile label="Gagal" :value="number_format($totals['failed'], 0, ',', '.')" hint="Saldo dikembalikan otomatis" />
            <x-stat-tile label="Pengeluaran" :value="'Rp'.number_format($totals['spent'], 0, ',', '.')" hint="Dari transaksi berhasil" />
        </div>
        <section class="member-card report-services">
            <h2 class="text-lg font-bold">Per layanan</h2>
            <div class="mt-2 divide-y text-sm">
                <div class="report-columns text-xs font-bold uppercase tracking-wide text-slate-600" aria-hidden="true">
                    <span>Layanan</span><span class="text-right">Transaksi</span><span class="text-right">Berhasil</span><span class="text-right">Pengeluaran</span>
                </div>
                @forelse ($byBrand as $row)
                    <section class="report-service">
                        <h3 class="order-service"><x-brand-logo :brand="$row->brand" size="40" /><span>{{ \App\Support\ServiceBrand::label($row->brand) ?: 'Lainnya' }}</span></h3>
                        <dl class="tabular-nums">
                            <div><dt>Transaksi</dt><dd>{{ number_format($row->total, 0, ',', '.') }}</dd></div>
                            <div><dt>Berhasil</dt><dd>{{ number_format($row->success, 0, ',', '.') }}</dd></div>
                            <div><dt>Pengeluaran</dt><dd>Rp{{ number_format($row->spent, 0, ',', '.') }}</dd></div>
                        </dl>
                    </section>
                @empty
                    <p class="py-4 text-slate-600">Belum ada transaksi pada periode ini.</p>
                @endforelse
            </div>
        </section>
    </x-member-page>
</x-app-layout>
