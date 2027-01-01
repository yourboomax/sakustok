<x-app-layout title="Pusat Informasi">
    <x-member-page heading="Pusat Informasi" description="Pengumuman, perubahan operasional, dan jadwal pemeliharaan SakuStok.">
        <x-slot:actions>
            @can('reseller')<a class="sks-secondary" href="{{ route('tools.guide') }}">Panduan reseller</a>@endcan
            <a class="sks-secondary" href="{{ route('member.status') }}">Status layanan</a>
        </x-slot:actions>
        @forelse ($items as $item)
            <article class="member-card scroll-mt-20" id="info-{{ $item->id }}">
                <div class="flex flex-wrap items-center gap-3 text-xs text-slate-600">
                    <span class="rounded-lg bg-indigo-50 px-3 py-1.5 font-semibold text-indigo-900">{{ \App\Models\Announcement::LEVELS[$item->level] ?? 'Info' }}</span>
                    <time datetime="{{ $item->published_at->toIso8601String() }}">{{ $item->published_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</time>
                </div>
                <h2 class="my-3 break-words text-lg font-bold">{{ $item->title }}</h2>
                <p class="whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $item->body }}</p>
            </article>
        @empty
            <p class="member-card sks-empty">Belum ada pengumuman aktif. Periksa status layanan untuk melihat kesiapan pembelian dan deposit.</p>
        @endforelse
        {{ $items->links() }}
    </x-member-page>
</x-app-layout>
