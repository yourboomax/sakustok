@props(['title', 'entries'])
<section class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
    <h2 class="mb-3 text-lg font-bold">{{ $title }}</h2>
    @forelse ($entries as $entry)
        <div class="flex flex-wrap justify-between gap-2 border-t py-3 text-sm">
            <div>
                <strong>{{ ['deposit' => 'Deposit', 'purchase' => 'Pembelian', 'refund' => 'Pengembalian', 'adjustment' => 'Koreksi'][$entry->type] ?? $entry->method }}</strong>
                <p class="text-xs text-slate-600">{{ $entry->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
            </div>
            <div class="text-right tabular-nums">
                <strong>Rp{{ number_format($entry->amount, 0, ',', '.') }}</strong>
                @if ($entry->status)
                    <p>{{ ['unpaid' => 'Menunggu', 'expired' => 'Kedaluwarsa', 'paid' => 'Dibayar', 'failed' => 'Gagal'][$entry->status] }}</p>
                @else
                    <p class="text-xs text-slate-600">Saldo Rp{{ number_format($entry->balance_after, 0, ',', '.') }}</p>
                @endif
            </div>
        </div>
    @empty
        <p class="text-sm text-slate-600">Belum ada catatan.</p>
    @endforelse
</section>
