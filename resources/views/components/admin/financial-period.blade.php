@props(['report'])
<div class="space-y-3">
    <p class="text-sm font-semibold text-slate-700">
        {{ $report->start->format('d/m/Y') }} – {{ $report->until->format('d/m/Y') }} WIB
    </p>
    <nav aria-label="Periode keuangan" class="flex flex-wrap gap-2">
        @foreach (\App\Services\FinancialReport::PRESETS as $key => $label)
            @continue($key === 'custom')
            <a href="{{ request()->url() }}?period={{ $key }}" @if ($report->period === $key) aria-current="page" @endif
               @class(['rounded-xl px-3 py-2 text-sm font-semibold', 'bg-indigo-700 text-white underline' => $report->period === $key, 'bg-slate-100 text-slate-700 hover:bg-indigo-100' => $report->period !== $key])>{{ $label }}</a>
        @endforeach
    </nav>
    <form method="GET" class="flex flex-wrap items-end gap-3">
        <input type="hidden" name="period" value="custom">
        @foreach (['from' => ['Dari tanggal', $report->start], 'until' => ['Sampai tanggal', $report->until]] as $name => [$label, $day])
            <label class="min-w-0 text-sm font-semibold">{{ $label }}
                <input class="mt-1 block max-w-full rounded-lg border-slate-300 text-sm" type="date" name="{{ $name }}" required value="{{ $day->toDateString() }}">
            </label>
        @endforeach
        <x-admin.button>Terapkan</x-admin.button>
        <span class="py-2 text-xs text-slate-600">Maksimal 31 hari WIB</span>
    </form>
</div>
