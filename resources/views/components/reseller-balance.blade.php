@props(['balance'])
<div class="reseller-balance">
    <div class="flex items-center gap-2"><x-sks-icon name="wallet" size="18" /> Saldo tersedia</div>
    <strong class="tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</strong>
    <div class="reseller-balance-links">
        <a href="{{ route('deposits.create') }}"><x-sks-icon name="plus" size="16" /> Isi saldo</a>
        <a href="{{ route('mutations.index') }}"><x-sks-icon name="history" size="16" /> Mutasi</a>
    </div>
</div>
