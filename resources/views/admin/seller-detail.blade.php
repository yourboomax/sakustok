<x-admin.layout title="Bandingkan pemasok">
    @php
        $filters = request()->only('q', 'status', 'page');
        $rupiah = fn ($amount) => $amount === null ? '—' : 'Rp'.number_format($amount, 0, ',', '.');
        $options = \App\Services\SellerComparison::OPTIONS;
    @endphp
    <a href="{{ route('admin.sellers', $filters) }}" class="font-semibold text-indigo-800">← Kembali ke hasil</a>
    <x-admin.card class="break-words">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="min-w-0 text-xl font-bold">{{ $product->sku }} · {{ $product->name }}</h2>
            <x-admin.status :value="$product->status" />
        </div>
        <p>Harga jual <strong>{{ $rupiah($price > 0 ? $price : null) }}</strong> · Margin minimum <strong>{{ $rupiah($price !== null ? $minimum : null) }}</strong></p>
        <p class="rounded-xl bg-indigo-50 p-3 text-sm text-indigo-950">Perbandingan ini tidak mengubah harga, prioritas aktif, atau pesanan. Ketersediaan mengikuti katalog tanpa memperhitungkan akses transaksi global.</p>
        <nav aria-label="Strategi" class="flex flex-wrap gap-2">
            @foreach ($options as $key => $label)
                <a href="{{ route('admin.sellers', ['id' => $product->id, 'pilih' => $key] + $filters) }}"
                    aria-current="{{ $strategy === $key ? 'true' : 'false' }}"
                    @class(['rounded-xl px-4 py-3 text-sm font-bold', 'bg-indigo-700 text-white' => $strategy === $key, 'bg-slate-100 text-indigo-900' => $strategy !== $key])>{{ $label }}</a>
            @endforeach
        </nav>
        <p class="text-sm">Urutan berdasarkan {{ strtolower($options[$strategy]) }} dari kandidat layak. Jika seri, dahulukan biaya, prioritas aktif lalu ID terkecil. Pembaruan seller wajib dalam 24 jam terakhir.</p>
        @if (!$rows || $rows[0]['issues'])
            <p class="font-bold text-amber-900">Tidak ada kandidat layak untuk strategi ini.</p>
        @elseif (!isset($rows[1]) || $rows[1]['issues'])
            <p>Belum ada cadangan yang layak.</p>
        @endif
    </x-admin.card>
    <div class="space-y-1 text-sm text-slate-700">
        <strong>{{ $product->environment === 'live' ? 'Riwayat transaksi' : 'Data pengembangan' }} · {{ $product->environment }} · 30 hari</strong>
        <p>{{ $start->format('d/m/Y H:i') }} – {{ $end->format('d/m/Y H:i T') }}. Sukses dari upaya final. Latensi rata-rata dari awal upaya sampai final sukses. Masing-masing perlu 5 sampel untuk pemeringkatan kinerja.</p>
    </div>
    <div class="grid gap-4 xl:grid-cols-2">
        @forelse ($rows as $i => $row)
            @php($seller = $row['seller'])
            <x-admin.card class="break-words text-sm">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <strong class="text-lg">{{ $seller->supplier }} #{{ $seller->id }}</strong>
                    @if ($row['issues'])
                        <strong class="text-amber-900">Tidak layak</strong>
                    @else
                        <strong class="rounded-lg bg-teal-100 px-3 py-2 text-teal-900">{{ ['Utama', 'Cadangan'][$i] ?? 'Alternatif' }} · #{{ $i + 1 }}</strong>
                    @endif
                </div>
                <p>Prioritas aktif {{ $seller->priority }} · {{ $seller->is_active ? 'Aktif' : 'Nonaktif' }} · {{ $row['available'] ? 'Tersedia' : 'Tidak tersedia' }}</p>
                <div class="grid grid-cols-2 gap-3 rounded-xl bg-slate-50 p-3">
                    <p>Biaya total<br><strong>{{ $rupiah($seller->cost > 0 ? $seller->cost : null) }}</strong></p>
                    <p>Margin<br><strong>{{ $rupiah($row['margin']) }}</strong></p>
                    <p>Sukses<br><strong>{{ $row['rate'] === null ? '—' : number_format($row['rate'], 2, ',', '.').'%' }}</strong><br>{{ $row['sample']->wins ?? 0 }}/{{ $row['attempts'] }} · {{ $row['attempts'] >= 5 ? 'Cukup' : 'Terbatas' }}</p>
                    <p>Latensi<br><strong>{{ $row['seconds'] === null ? '—' : $row['seconds'].' dtk' }}</strong><br>{{ $row['timed'] }} sampel · {{ $row['timed'] >= 5 ? 'Cukup' : 'Terbatas' }}</p>
                </div>
                <p class="text-slate-600">Pembaruan seller atau konfirmasi katalog {{ $row['updated'] ?? '—' }}<br>Upaya final terakhir dalam periode {{ $row['sample']->latest ?? '—' }}</p>
                @if ($row['issues'])
                    <p class="font-semibold text-amber-900">{{ implode(' · ', $row['issues']) }}</p>
                @elseif ($i < 2)
                    <p class="font-semibold text-teal-900">
                        {{ $i === 0 ? 'Pilihan pertama' : 'Pilihan kedua' }} berdasarkan
                        @if ($strategy === 'cepat')
                            latensi terendah ({{ $row['seconds'] }} dtk dari {{ $row['timed'] }} sampel).
                        @elseif ($strategy === 'andal')
                            tingkat sukses tertinggi ({{ $row['sample']->wins }} dari {{ $row['attempts'] }} upaya).
                        @else
                            biaya terendah ({{ $rupiah($seller->cost) }}).
                        @endif
                        Margin memenuhi minimum.
                    </p>
                @endif
            </x-admin.card>
        @empty
            <p>Belum ada seller untuk produk ini.</p>
        @endforelse
    </div>
</x-admin.layout>
