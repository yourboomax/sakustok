@props(['deposits'])
@php
    $now = now()->timestamp;
    $states = collect(method_exists($deposits, 'items') ? $deposits->items() : $deposits)
        ->mapWithKeys(fn ($row) => [$row->id => \App\Services\Deposits\DepositTracker::state($row)]);
    $pending = $states->filter(fn ($state) => in_array($state, ['unpaid','submitted'], true))->keys()->all();
    $submitted = $states->filter(fn ($state) => $state === 'submitted')->keys()->all();
@endphp
<x-deposit-watch :ids="$pending" :submitted="$submitted" />
<div x-data="depositCountdown" class="deposit-list mt-2 divide-y text-sm">
    <div class="deposit-heading hidden gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500">
        <span>Tanggal</span><span>Referensi</span><span>Metode</span><span class="text-right">Saldo</span><span>Status</span>
    </div>
    @forelse ($deposits as $deposit)
        @php($breakdown = \App\Services\Deposits\DepositTracker::summary($deposit))
        <div class="deposit-row grid grid-cols-2 gap-x-3 gap-y-1 py-3">
            <span class="text-slate-600">{{ $deposit->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</span>
            <a class="break-all font-mono text-xs font-semibold text-indigo-800 hover:underline md:text-sm" href="{{ route('deposits.show', $deposit) }}">{{ $deposit->merchant_ref }}</a>
            <span>{{ \App\Services\Deposits\DepositMethods::label($deposit->method) }}</span>
            <strong class="tabular-nums md:text-right"><span class="sr-only">Saldo </span>Rp{{ number_format($deposit->amount, 0, ',', '.') }}</strong>
            @php($remaining = $deposit->status === 'unpaid' ? $deposit->expired_at->timestamp - $now : null)
            <div class="deposit-status col-span-2">
                @if ($states[$deposit->id] === 'submitted')
                    <p class="text-xs font-bold text-amber-800">Bukti sedang diperiksa</p>
                @elseif ($deposit->needs_review)
                    <p class="text-xs font-bold text-amber-800">Dalam tinjauan admin</p>
                @endif
                @if ($states[$deposit->id] === 'submitted')
                    <p class="text-xs text-slate-600">Jangan membayar ulang.</p>
                @elseif ($remaining > 0)
                    <div data-remaining="{{ $remaining }}" x-show="elapsed < {{ $remaining }}" class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-member-status value="unpaid" />
                            @if (app(\App\Services\Deposits\DepositService::class)->canReopen(auth()->user(), $deposit))
                                <a href="{{ route('deposits.continue', $deposit) }}" @click.prevent="$dispatch('deposit-resume', $el.href)" class="font-bold text-indigo-700 hover:underline">Bayar</a>
                            @endif
                        </div>
                        <p x-cloak class="text-xs font-semibold">Sisa waktu <span role="timer" class="tabular-nums" x-text="format({{ $remaining }})"></span></p>
                        <p class="text-xs text-slate-600">Batas <time datetime="{{ $deposit->expired_at->toIso8601String() }}">{{ $deposit->expired_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB</time></p>
                    </div>
                    <div x-cloak x-show="elapsed >= {{ $remaining }}"><x-member-status value="expired" /></div>
                @else
                    <x-member-status :value="$remaining === null ? $deposit->status : 'expired'" />
                @endif
                <a href="{{ route('deposits.show', $deposit) }}" class="reseller-link mr-2">Lihat tagihan<span class="sr-only"> {{ $deposit->merchant_ref }}</span></a>
                @if (request()->routeIs('deposits.history'))
                    @can('reseller')
                        <a class="reseller-link" href="{{ route('tickets.create', ['topic' => 'deposit', 'reference' => $deposit->id]) }}">Bantuan<span class="sr-only"> untuk {{ $deposit->merchant_ref }}</span></a>
                    @endcan
                @endif
            </div>
            @if ($breakdown)
                <details class="fund-history col-span-full">
                    <summary>Rincian biaya <span class="sr-only">untuk {{ $deposit->merchant_ref }}</span><x-sks-icon name="down" size="15" /></summary>
                    <div class="grid items-start gap-4 sm:grid-cols-2">
                        <x-deposit-summary :summary="$breakdown" />
                        <div class="fund-caption">
                            @if ($deposit->paid_at)
                                <p>Dibayar {{ $deposit->paid_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB.</p>
                            @endif
                            <p>Saldo masuk setelah pembayaran terverifikasi. Saldo deposit tidak dapat ditarik tunai.</p>
                            @if ($deposit->needs_review)
                                <p>Jangan membayar ulang. Hubungi admin dengan referensi tagihan ini.</p>
                            @endif
                        </div>
                    </div>
                </details>
            @endif
        </div>
    @empty
        <p class="py-3 text-slate-600">Belum ada deposit.</p>
    @endforelse
</div>
