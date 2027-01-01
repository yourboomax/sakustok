<x-app-layout title="Akses Login">
    <x-member-page heading="Akses Login" description="Periksa perangkat yang masuk ke akun Anda.">
        <x-slot:actions>
            @if (auth()->user()->hasVerifiedEmail())
                <a class="sks-secondary" href="{{ route('member.activity') }}"><x-sks-icon name="history" size="17" />Aktivitas Login</a>
            @endif
            @can('manage-two-factor')
                <a class="sks-primary" href="{{ route('two-factor.show') }}"><x-sks-icon name="shield" size="17" />Keamanan 2FA</a>
            @endcan
        </x-slot:actions>
        <section class="member-card">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="flex min-w-0 items-start gap-3">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700">
                        <x-sks-icon name="devices" size="24" />
                    </span>
                    <div class="min-w-0">
                        <h2 class="text-lg">Perangkat ini</h2>
                        <p class="mt-2 text-sm font-semibold">{{ $current['device'] }}</p>
                        <p class="mt-1 break-all font-mono text-xs text-slate-600">{{ $current['ip'] ?? 'IP tidak tersedia' }}</p>
                    </div>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="sks-secondary" type="submit"><x-sks-icon name="logout" size="17" />Keluar dari perangkat ini</button>
                </form>
            </div>
        </section>
        <section class="member-card">
            <h2 class="text-lg">Perangkat lain</h2>
            @if ($others === null)
                <p class="mt-3 text-sm leading-6 text-slate-600">Daftar perangkat lain tidak tersedia di server ini.</p>
            @else
                <p class="mt-1 text-sm leading-6 text-slate-600">Setiap sesi yang belum kedaluwarsa tampil terpisah. Satu perangkat bisa memiliki beberapa sesi.</p>
                <ul class="mt-4 divide-y divide-slate-100 text-sm">
                    @forelse ($others as $item)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-4">
                            <div class="min-w-0">
                                <p class="font-semibold">{{ $item['device'] }}</p>
                                <p class="mt-1 break-all font-mono text-xs text-slate-600">{{ $item['ip'] ?? 'IP tidak tersedia' }}</p>
                            </div>
                            <p class="text-xs text-slate-600">Terakhir aktif {{ $item['last'] }} WIB</p>
                        </li>
                    @empty
                        <li class="sks-empty">Tidak ada sesi lain yang aktif.</li>
                    @endforelse
                </ul>
                {{ $others->links() }}
            @endif
        </section>
        <p class="text-sm leading-6 text-slate-600">Ada perangkat yang tidak Anda kenal?
            <a class="font-semibold text-indigo-800 underline" href="{{ route('profile.edit') }}#sandi">Ganti kata sandi</a>
            dan <a class="font-semibold text-indigo-800 underline" href="{{ route('member.guide', 'kontak') }}">hubungi admin</a>.
        </p>
    </x-member-page>
</x-app-layout>
