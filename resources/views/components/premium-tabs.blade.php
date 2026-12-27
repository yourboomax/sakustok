@props(['active' => null])
<nav class="sks-groups reseller-tabs" aria-label="Jaringan dan saldo">
    @foreach (['transfers.index' => 'Transfer Saldo', 'vouchers.create' => 'Buat Voucher', 'network.index' => 'Downline', 'vouchers.index' => 'Tukar Voucher'] as $route => $label)
        <a href="{{ route($route) }}" @if ($active ? $active === $route : request()->routeIs($route)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
