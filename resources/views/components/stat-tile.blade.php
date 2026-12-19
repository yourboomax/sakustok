@props(['label', 'value', 'hint' => null])
<div class="member-card !p-4 sm:!p-5">
    <p class="text-sm font-semibold text-slate-600">{{ $label }}</p>
    <p class="mt-1 text-2xl font-bold tabular-nums tracking-tight text-[#0a1938]">{{ $value }}</p>
    @if ($hint)<p class="mt-1 text-xs text-slate-600">{{ $hint }}</p>@endif
</div>
