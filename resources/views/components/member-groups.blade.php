@props(['route', 'group' => null, 'counts' => null])
@php
    $filters = $route === 'reports.index' ? request()->only('periode') : [];
    $canShowAll = in_array($route, ['prices.index', 'reports.index'], true);
@endphp
<nav class="sks-groups service-groups" aria-label="Kelompok layanan">
    @if ($canShowAll)
        <a href="{{ route($route, $filters) }}" @if (! $group) aria-current="page" @endif>Semua</a>
    @endif
    @foreach (\App\Services\MemberInsights::GROUPS as $key => $label)
        {{-- Tab tanpa produk hanya membuka halaman kosong. Tab yang sedang dibuka tetap tampil. --}}
        @continue($counts !== null && $key !== $group && array_sum(array_intersect_key($counts, array_flip(\App\Services\MemberInsights::categories($key)))) === 0)
        <a href="{{ route($route, $filters + [$canShowAll ? 'grup' : 'group' => $key]) }}" @if ($key === $group) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
