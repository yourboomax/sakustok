<x-admin.layout title="Rekonsiliasi">
    <x-admin.card title="Antrean biaya pemasok">
        <x-admin.financial-period :report="$reportPeriod" />
        <p class="text-sm text-slate-700">Urutan terlama berdasarkan waktu selesai, atau waktu dibuat untuk pending di atas batas. Menutup tinjauan tidak otomatis memverifikasi biaya pemasok.</p>
        <div class="overflow-x-auto" role="region" aria-label="Daftar biaya pemasok yang belum terverifikasi" tabindex="0">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">Biaya belum terverifikasi dan pending di atas batas biaya</caption>
                <thead class="bg-slate-100 text-slate-700">
                    <tr>
                        @foreach (['Referensi transaksi', 'Produk', 'Member', 'Pemasok', 'Estimasi biaya', 'Klasifikasi', 'Selesai (WIB)', 'Usia', 'Alasan tinjauan', 'Detail'] as $heading)
                            <th scope="col" class="px-3 py-3">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y">
                    @forelse ($costQueue as $item)
                        <tr class="align-top">
                            <th scope="row" class="max-w-48 break-all p-3">{{ $item->trx_id }}</th>
                            <td class="p-3">{{ $item->product ?? 'Tidak tersedia' }}</td>
                            <td class="p-3">{{ $item->member ?? 'Tidak tersedia' }}</td>
                            <td class="p-3">{{ $item->supplier ?? 'Tidak tersedia' }}</td>
                            <td class="p-3 tabular-nums">Rp{{ number_format($item->cost, 0, ',', '.') }}</td>
                            <td class="p-3 font-semibold">{{ match ($item->state) {
                                'estimated' => 'Estimasi harga', 'transcription' => 'Estimasi operator',
                                'disputed' => 'Sengketa', 'held' => 'Pending di atas batas', default => 'Tidak diketahui',
                            } }}</td>
                            <td class="p-3">{{ $item->status === 'pending' ? 'Belum selesai' : $item->since->format('d/m/Y H:i') }}</td>
                            <td class="p-3">{{ $item->since->locale('id')->diffForHumans(null, true) }}</td>
                            <td class="min-w-40 p-3">{{ $item->reason }}</td>
                            <td class="p-3"><a class="font-semibold text-indigo-700 underline" aria-label="Detail transaksi {{ $item->trx_id }}" href="{{ route('admin.transactions.show', $item->id) }}">Lihat</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="p-4 text-center">Tidak ada biaya yang perlu diperiksa pada halaman ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $costQueue->links() }}
        @if ($costQueue->currentPage() === \App\Services\FinancialReport::MAX_PAGE)
            <p class="text-sm text-slate-700">Ini halaman terakhir yang dapat dibuka. Persempit rentang tanggal untuk melihat data lainnya.</p>
        @endif
    </x-admin.card>
    <x-admin.card title="Selisih saldo member saat ini">
        <p class="text-sm text-slate-600">Saldo tersimpan dibandingkan dengan jumlah seluruh mutasi per akun, tanpa mengubah saldo.</p>
        @forelse ($wallets as $wallet)
            <p class="break-all rounded-xl bg-rose-50 p-3 text-sm text-rose-900">{{ $wallet->email }} · Saldo Rp{{ number_format($wallet->balance, 0, ',', '.') }} · Mutasi Rp{{ number_format($wallet->ledger, 0, ',', '.') }}</p>
        @empty<p class="font-semibold text-emerald-800">Tidak ada selisih saldo member.</p>@endforelse
        {{ $wallets->links() }}
    </x-admin.card>
    <x-admin.card title="Mutasi pemasok per hari">
        <p class="text-sm leading-6 text-slate-600">Masukkan total debit pembelian bersih dari laporan pemasok, tanpa top up saldo. Dibandingkan dengan modal pesanan sukses berdasarkan tanggal final WIB, tanpa transaksi Development. Laporan baru menggantikan pembanding hari yang sama dan tercatat di log audit.</p>
        <form method="POST" action="{{ route('admin.report') }}" class="flex flex-wrap items-end gap-4">
            @csrf
            <x-admin.field name="day" label="Tanggal WIB" type="date" :value="now('Asia/Jakarta')->subDay()->toDateString()" />
            <x-admin.field name="reported" label="Debit pemasok (Rp)" type="number" min="0" />
            <x-admin.button>Bandingkan</x-admin.button>
        </form>
        @forelse ($reports as $report)
            <div class="grid gap-2 border-t pt-4 text-sm sm:grid-cols-3">
                <div><strong>{{ $report->day }}</strong><p>Tertunda: {{ $report->unresolved }}</p><p>Saldo berbeda: {{ $report->wallet_mismatches }}</p></div>
                <div>Modal Rp{{ number_format($report->expected, 0, ',', '.') }}<p>Pemasok {{ is_null($report->reported) ? 'belum dilaporkan' : 'Rp'.number_format($report->reported, 0, ',', '.') }}</p></div>
                @if (!is_null($report->reported))
                    <strong @class(['text-rose-800' => $report->expected != $report->reported])>Selisih Rp{{ number_format($report->expected - $report->reported, 0, ',', '.') }}</strong>
                @endif
            </div>
        @empty<p>Belum ada rekonsiliasi harian.</p>@endforelse
        {{ $reports->links() }}
    </x-admin.card>
</x-admin.layout>
