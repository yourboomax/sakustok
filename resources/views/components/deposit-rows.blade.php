@props(['deposits'])
@php($now = now()->timestamp)
<div x-data="depositCountdown" class="deposit-list mt-2 divide-y text-sm">
    <div class="deposit-heading hidden gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500">
        <span>Tanggal</span><span>Referensi</span><span>Metode</span><span class="text-right">Nominal</span><span>Status</span>
    </div>
    @forelse ($deposits as $deposit)
        <div class="deposit-row grid grid-cols-2 gap-x-3 gap-y-1 py-3">
            <span class="text-slate-600">{{ $deposit->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</span>
            <span class="break-all font-mono text-xs md:text-sm">{{ $deposit->merchant_ref }}</span>
            <span>{{ config('h2h.tripay.methods.'.$deposit->method, $deposit->method) }}</span>
            <strong class="tabular-nums md:text-right">Rp{{ number_format($deposit->amount, 0, ',', '.') }}</strong>
            @php($remaining = $deposit->status === 'unpaid' ? $deposit->expired_at->timestamp - $now : null)
            <div class="deposit-status col-span-2">
                @if ($remaining > 0)
                    <div data-remaining="{{ $remaining }}" x-show="elapsed < {{ $remaining }}" class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-member-status value="unpaid" />
                            @if (app(\App\Services\Deposits\DepositService::class)->canReopen(auth()->user(), $deposit))
                                <a href="{{ route('deposits.continue', $deposit) }}" class="font-bold text-indigo-700 hover:underline">Bayar</a>
                            @endif
                        </div>
                        <p x-cloak class="text-xs font-semibold">Sisa waktu <span role="timer" class="tabular-nums" x-text="format({{ $remaining }})"></span></p>
                        <p class="text-xs text-slate-600">Batas <time datetime="{{ $deposit->expired_at->toIso8601String() }}">{{ $deposit->expired_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB</time></p>
                    </div>
                    <div x-cloak x-show="elapsed >= {{ $remaining }}"><x-member-status value="expired" /></div>
                @else
                    <x-member-status :value="$remaining === null ? $deposit->status : 'expired'" />
                @endif
            </div>
        </div>
    @empty
        <p class="py-3 text-slate-600">Belum ada deposit.</p>
    @endforelse
</div>
