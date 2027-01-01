@use('App\Support\AuditLabel')
<x-admin.layout title="Log audit" description="Siapa mengubah apa, kapan, dan nilainya sebelum serta sesudah. Catatan ini tidak bisa diubah atau dihapus dari panel.">
    <x-slot:actions><a class="sks-secondary" href="{{ route('admin.monitor.logs') }}"><x-sks-icon name="search" size="17" />Semua log</a></x-slot:actions>
    <x-admin.card>
        <x-admin.filter label="Tindakan atau nama admin">
            <x-admin.field name="group" label="Jenis" :value="request('group')" :options="['' => 'Semua'] + array_map(fn ($group) => $group[0], AuditLabel::GROUPS)" :required="false" />
            <x-admin.field type="date" name="from" label="Dari tanggal" :value="request('from')" :required="false" />
            <x-admin.field type="date" name="until" label="Sampai tanggal" :value="request('until')" :required="false" />
        </x-admin.filter>
        <p class="text-sm text-slate-600" data-live-summary>{{ number_format($events->total(), 0, ',', '.') }} catatan</p>
        <ol class="admin-audit">
            @forelse ($events as $event)
                @php($changes = AuditLabel::changes($event->before, $event->after))
                <li>
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <h2>{{ AuditLabel::action($event->action) }}</h2>
                        <time class="text-sm tabular-nums text-slate-600">{{ \Illuminate\Support\Carbon::parse($event->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB</time>
                    </div>
                    <p class="break-words text-sm text-slate-600"><strong class="text-slate-900">{{ $event->actor ?? 'Sistem' }}</strong>{{ $event->ip ? ' · '.$event->ip : '' }} · <code>{{ $event->action }}</code>{{ $event->subject_id ? ' · '.$event->subject_type.' #'.$event->subject_id : '' }}</p>
                    @if ($changes)
                        <dl>
                            @foreach ($changes as $field => [$was, $is])
                                <div>
                                    <dt>{{ AuditLabel::field($field) }}</dt>
                                    <dd>@if ($was !== null)<del>{{ $was }}</del>@if ($is !== null)<x-sks-icon name="arrow" size="14" />@endif @endif @if ($is !== null)<ins>{{ $is }}</ins>@endif</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                </li>
            @empty<li class="text-sm text-slate-600">Belum ada catatan yang sesuai.</li>@endforelse
        </ol>
        {{ $events->links() }}
    </x-admin.card>
</x-admin.layout>
