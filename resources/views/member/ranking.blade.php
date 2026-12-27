<x-app-layout title="Papan Peringkat">
    <x-member-page heading="Papan Peringkat" description="10 produk terlaris di toko Anda, dihitung dari pesanan berhasil sejak awal bulan ini (WIB).">
        <x-slot:actions><a class="sks-secondary" href="{{ route('reports.index', ['periode' => 'month']) }}">Laporan bulan ini</a></x-slot:actions>
        <x-member-groups route="member.ranking" :group="$group" />
        <section class="member-card">
            <h2 class="mb-3 text-lg font-bold">{{ \App\Services\MemberInsights::GROUPS[$group] }}</h2>
            <ol class="divide-y divide-slate-100">
                @forelse ($items as $row)
                    <li class="flex flex-wrap items-center gap-3 py-4 text-sm">
                        <span class="grid h-9 w-9 place-items-center rounded-xl bg-indigo-50 text-sm font-bold text-indigo-900">{{ $loop->iteration }}</span>
                        <x-brand-logo :brand="$row->product?->brand" size="44" />
                        <div class="min-w-0 flex-1 break-words">
                            <p class="font-bold">{{ $row->product ? \App\Support\ServiceBrand::product($row->product->name, $row->product->brand) : $row->sku }}</p>
                            <a class="mt-1 inline-block break-all text-xs font-semibold text-indigo-800 hover:underline" href="{{ route('orders.history', ['grup' => $group, 'q' => $row->sku, 'status' => 'success', 'from' => now('Asia/Jakarta')->startOfMonth()->toDateString()]) }}">{{ $row->sku }} · Riwayat</a>
                        </div>
                        <div class="text-right tabular-nums">
                            <p class="font-bold">{{ number_format($row->total, 0, ',', '.') }} pesanan</p>
                            <p class="mt-1 text-xs text-slate-600">Rp{{ number_format($row->spent, 0, ',', '.') }}</p>
                        </div>
                    </li>
                @empty
                    <li class="sks-empty">Belum ada pesanan berhasil di kelompok ini bulan ini. Peringkat akan terisi setelah transaksi pertama berhasil.</li>
                @endforelse
            </ol>
        </section>
    </x-member-page>
</x-app-layout>
