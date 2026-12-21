<x-admin.layout :title="'Kasus anti-fraud #'.$scope->alert->id">
    <x-admin.monitor-nav />
    <x-admin.card :title="$rule[1]">
        <div class="flex flex-wrap gap-2 text-sm font-semibold">
            <span class="rounded-full bg-indigo-50 px-3 py-2 text-indigo-900">{{ $state }}</span>
            <span @class(['rounded-full px-3 py-2', 'bg-rose-100 text-rose-900' => $rule[0] === 'critical', 'bg-amber-100 text-amber-950' => $rule[0] !== 'critical'])>{{ $rule[0] === 'critical' ? 'Prioritas tinggi' : 'Waspada' }}</span>
        </div>
        <p class="text-sm leading-6 text-slate-700">{{ $rule[2] }}</p>
        <x-admin.fraud-context :scope="$scope" />
        <a href="{{ route('admin.monitor.alerts', ['case' => $scope->alert->id]) }}" class="inline-block py-2 text-sm font-bold text-indigo-800 hover:underline">Catat hasil pemeriksaan</a>
    </x-admin.card>
    <x-admin.card title="Log terkait">
        <p class="text-sm leading-6 text-slate-600">Filter mengikuti bukti terakhir kasus ini. Log yang sudah melewati masa simpan mungkin tidak tersedia.</p>
        <div class="flex flex-wrap gap-3 text-sm font-semibold">
            @foreach ($scope->sources as $source)
                @php($filters = $scope->filters($source))
                <a href="{{ route('admin.monitor.logs', $filters) }}" class="rounded-xl bg-indigo-700 px-4 py-3 text-white hover:bg-indigo-800">{{ $sources[$source] }}</a>
                @if ($scope->start && $source !== 'audit')
                    <a href="{{ route('admin.monitor.logs', $filters + ['id' => $scope->alert->subject_id]) }}" class="rounded-xl border border-indigo-200 px-4 py-3 text-indigo-800 hover:bg-indigo-50">Hanya catatan #{{ $scope->alert->subject_id }}</a>
                @endif
            @endforeach
        </div>
    </x-admin.card>
</x-admin.layout>
