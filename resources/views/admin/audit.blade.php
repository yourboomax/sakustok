<x-admin.layout title="Log audit">
    <x-admin.card>
        <x-admin.filter label="Tindakan atau nama admin" />
        @forelse ($events as $event)
            <details class="border-t pt-4 text-sm">
                <summary class="cursor-pointer list-none break-words">
                    <strong class="text-indigo-800">{{ $event->action }}</strong> · {{ $event->subject_type }} #{{ $event->subject_id }}
                    <p class="mt-1 text-slate-600">{{ $event->actor ?? 'Sistem' }} · {{ \Illuminate\Support\Carbon::parse($event->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB · {{ $event->ip }}</p>
                </summary>
                <pre class="mt-3 overflow-auto rounded-xl bg-slate-950 p-4 text-xs leading-6 text-white">{{ json_encode(['sebelum' => json_decode($event->before ?? 'null'), 'sesudah' => json_decode($event->after)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            </details>
        @empty<p>Belum ada catatan yang sesuai.</p>@endforelse
        {{ $events->links() }}
    </x-admin.card>
</x-admin.layout>
