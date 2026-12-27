@props(['route', 'group' => null])
@php
    $filters = $route === 'reports.index' ? request()->only('periode') : [];
    $canShowAll = in_array($route, ['prices.index', 'reports.index'], true);
@endphp
<nav class="sks-groups service-groups" aria-label="Kelompok layanan">
    @if ($canShowAll)
        <a href="{{ route($route, $filters) }}" @if (! $group) aria-current="page" @endif>Semua</a>
    @endif
    @foreach (\App\Services\MemberInsights::GROUPS as $key => $label)
        <a href="{{ route($route, $filters + [$canShowAll ? 'grup' : 'group' => $key]) }}" @if ($key === $group) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
