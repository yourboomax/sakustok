<x-admin.layout title="Member">
    <x-admin.card>
        <a href="{{ route('admin.members.create') }}" class="inline-flex min-h-11 items-center rounded-xl bg-indigo-700 px-4 text-sm font-bold text-white hover:bg-indigo-800">Tambah member</a>
        <x-admin.filter label="Nama atau alamat email" :statuses="['active' => 'Aktif', 'frozen' => 'Dibekukan']" />
        <div class="divide-y">
            @forelse ($members as $member)
                <a href="{{ route('admin.members.show', $member) }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl p-3 hover:bg-indigo-50">
                    <div class="min-w-0 break-all"><strong class="text-indigo-800">{{ $member->name }}</strong><p class="text-sm text-slate-600">{{ $member->email }}</p></div>
                    <span class="font-bold tabular-nums">Rp{{ number_format($member->balance?->amount ?? 0, 0, ',', '.') }}</span>
                    <x-admin.status :value="$member->status" />
                </a>
            @empty<p>Tidak ada member yang sesuai.</p>@endforelse
        </div>
        {{ $members->links() }}
    </x-admin.card>
</x-admin.layout>
