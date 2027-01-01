@props(['summary' => null])
@php
    $rupiah = static fn ($key) => ! $summary ? '—' :
        (($summary[$key] === 0 ? '' : ($key === 'deduction' ? '−' : (in_array($key, ['admin', 'channel', 'unique', 'cashier']) ? '+' : '')))
        .'Rp'.number_format($summary[$key], 0, ',', '.'));
@endphp
<div class="fund-summary" aria-live="polite" aria-atomic="true" @if (! $summary) :aria-busy="loading" @endif>
    @if (! $summary || isset($summary['conversion']))
        <div class="fund-exchange" @if (! $summary) x-cloak x-show="summary?.conversion" @endif>
            <span>Tagihan Binance Pay</span>
            <strong @if (! $summary) x-text="(summary?.conversion?.usdt || '—') + ' USDT'" @endif>{{ $summary ? $summary['conversion']['usdt'].' USDT' : '' }}</strong>
            <span>Kurs efektif 1 USDT ≈ <b @if (! $summary) x-text="summary?.conversion?.rate" @endif>{{ $summary['conversion']['rate'] ?? '' }}</b></span>
            @if (! $summary || isset($summary['valid_for']))
                <span>Nominal dikunci <b @if (! $summary) x-text="summary?.conversion?.minutes" @endif>{{ $summary['conversion']['minutes'] ?? '' }}</b> menit sejak tagihan dibuat.</span>
            @endif
        </div>
    @endif
    <dl class="fund-lines">
        <div><dt>Nominal deposit</dt><dd @if (! $summary) x-text="money('nominal')" @endif>{{ $rupiah('nominal') }}</dd></div>
        <div><dt>Biaya admin</dt><dd @if (! $summary) x-text="money('admin')" @endif>{{ $rupiah('admin') }}</dd></div>
        <div><dt>Biaya kanal pembayaran</dt><dd @if (! $summary) x-text="money('channel')" @endif>{{ $rupiah('channel') }}</dd></div>
        @if (! $summary || $summary['unique'])
            <div @if (! $summary) x-cloak x-show="summary?.unique > 0" @endif><dt>Kode unik</dt>
                <dd @if (! $summary) x-text="money('unique')" @endif>{{ $rupiah('unique') }}</dd>
            </div>
        @endif
        @if (! $summary || isset($summary['cashier']))
            <div @if (! $summary) x-cloak x-show="summary?.cashier" @endif><dt>Tagihan TriPay</dt><dd @if (! $summary) x-text="money('total')" @endif>{{ $rupiah('total') }}</dd></div>
            <div @if (! $summary) x-cloak x-show="summary?.cashier" @endif><dt>Biaya kasir</dt><dd @if (! $summary) x-text="money('cashier')" @endif>{{ $rupiah('cashier') }}</dd></div>
        @endif
        <div class="fund-total">
            <dt @if (! $summary) x-text="summary?.cashier ? 'Total tunai di kasir' : 'Total bayar'" @endif>{{ isset($summary['cashier']) ? 'Total tunai di kasir' : 'Total bayar' }}</dt>
            <dd @if (! $summary) x-text="money(summary?.cashier ? 'cash_total' : 'total')" @endif>{{ isset($summary['conversion']) ? $summary['conversion']['usdt'].' USDT' : $rupiah(isset($summary['cashier']) ? 'cash_total' : 'total') }}</dd>
        </div>
    </dl>
    @if (! $summary || isset($summary['phone_hint']))
        <p class="fund-caption" @if (! $summary) x-cloak x-show="summary?.phone_hint" @endif>Nomor profil <strong @if (! $summary) x-text="summary?.phone_hint" @endif>{{ $summary['phone_hint'] ?? '' }}</strong> digunakan untuk pembayaran ini. <a class="reseller-link" href="{{ route('profile.edit') }}#identitas">Periksa nomor</a></p>
    @endif
    <dl class="fund-lines fund-credit">
        <div>
            <dt>Potongan layanan <span @if (! $summary) x-text="summary ? '(' + summary.percent + '%)' : ''" @endif>{{ $summary ? '('.$summary['percent'].'%)' : '' }}</span></dt>
            <dd @if (! $summary) x-text="money('deduction')" @endif>{{ $rupiah('deduction') }}</dd>
        </div>
        <div class="fund-total"><dt>Saldo masuk</dt><dd @if (! $summary) x-text="money('credit')" @endif>{{ $rupiah('credit') }}</dd></div>
    </dl>
</div>
