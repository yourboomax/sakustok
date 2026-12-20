@props(['deposits'])
<div class="mt-2 divide-y text-sm">
    <div class="hidden grid-cols-[1.2fr_1.4fr_1fr_1fr_auto] gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500 md:grid">
        <span>Tanggal</span><span>Referensi</span><span>Metode</span><span class="text-right">Nominal</span><span>Status</span>
    </div>
    @forelse ($deposits as $deposit)
        <div class="grid grid-cols-2 gap-x-3 gap-y-1 py-3 md:grid-cols-[1.2fr_1.4fr_1fr_1fr_auto] md:items-center">
            <span class="text-slate-600">{{ $deposit->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</span>
            <span class="break-all font-mono text-xs md:text-sm">{{ $deposit->merchant_ref }}</span>
            <span>{{ config('h2h.tripay.methods.'.$deposit->method, $deposit->method) }}</span>
            <strong class="tabular-nums md:text-right">Rp{{ number_format($deposit->amount, 0, ',', '.') }}</strong>
            <span class="flex flex-wrap items-center gap-2">
                <x-member-status :value="$deposit->status" />
                @if ($deposit->status === 'unpaid' && $deposit->expired_at->isFuture() && str_starts_with((string) $deposit->checkout_url, 'https://tripay.co.id/'))
                    <a href="{{ route('deposits.continue', $deposit) }}" class="font-bold text-indigo-700 hover:underline">Bayar</a>
                @endif
            </span>
        </div>
    @empty
        <p class="py-3 text-slate-600">Belum ada deposit.</p>
    @endforelse
</div>
