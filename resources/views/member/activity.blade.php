<x-app-layout title="Aktivitas Login">
    <x-member-page heading="Aktivitas Login" description="Riwayat masuk, keluar, dan perubahan pengaturan API pada akun Anda.">
        <x-profile-tabs />
        <section class="member-card">
            <h2 class="font-bold">Aktivitas akun</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @forelse ($items as $item)
                    <li class="flex flex-wrap justify-between gap-2 py-4">
                        <div>
                            <p class="font-semibold">{{ \App\Services\MemberInsights::EVENTS[$item->event] }}</p>
                            <p class="mt-1 text-xs text-slate-600">{{ \Illuminate\Support\Carbon::parse($item->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB</p>
                        </div>
                        <span class="break-all font-mono text-xs text-slate-600">{{ $item->ip ?? 'IP tidak tersedia' }}</span>
                    </li>
                @empty
                    <li class="sks-empty">Belum ada aktivitas yang tercatat.</li>
                @endforelse
            </ul>
        </section>
        {{ $items->links() }}
        <p class="text-sm text-slate-600">Tidak mengenali aktivitas ini? <a class="font-semibold text-indigo-800 underline" href="{{ route('profile.edit') }}#sandi">Ganti kata sandi</a> dan <a class="font-semibold text-indigo-800 underline" href="{{ route('member.guide', 'kontak') }}">hubungi admin</a>.</p>
    </x-member-page>
</x-app-layout>
