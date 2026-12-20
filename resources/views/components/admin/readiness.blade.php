@props(['report', 'cases'])
<section aria-label="Kesiapan layanan" class="space-y-4">
    <div>
        <h2 class="text-xl font-bold">Kesiapan layanan produksi</h2>
        <p class="text-sm text-slate-600">Berdasarkan catatan lokal. Pemeriksaan ini tidak menghubungi penyedia atau mengubah saldo.</p>
    </div>
    <div class="grid gap-4 xl:grid-cols-2">
        @foreach ($report as $service => $group)
            <article class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-lg font-bold">{{ $service }}</h3>
                    <span @class(['rounded-full px-3 py-1 text-sm font-bold', 'bg-emerald-100 text-emerald-900' => $group['state'] === 'Siap', 'bg-rose-100 text-rose-900' => $group['state'] === 'Terhambat', 'bg-amber-100 text-amber-900' => $group['state'] === 'Belum terverifikasi'])>{{ $group['state'] }}</span>
                </div>
                <ul class="mt-3 divide-y divide-slate-100 text-sm">
                    @foreach ($group['checks'] as $check)
                        <li class="py-3">
                            <div class="flex flex-wrap justify-between gap-1 font-semibold">
                                <span>{{ $check['name'] }}</span>
                                <span @class(['text-emerald-800' => $check['state'] === 'Siap', 'text-rose-800' => $check['state'] === 'Terhambat', 'text-amber-800' => $check['state'] === 'Belum terverifikasi'])>{{ $check['state'] }}</span>
                            </div>
                            <p class="text-slate-600">{{ $check['reason'] }}</p>
                            @if ($check['state'] !== 'Siap')<p class="mt-1 text-indigo-900">{{ $check['action'] }}</p>@endif
                        </li>
                    @endforeach
                </ul>
            </article>
        @endforeach
    </div>
    <div class="rounded-2xl border border-slate-200 bg-white p-5">
        <h3 class="font-bold">Perlu ditelusuri · maksimal 10 per jenis</h3>
        <ul class="mt-2 divide-y text-sm">
            @forelse ($cases as $case)
                <li class="py-2"><strong>{{ $case[0] }} #{{ $case[1] }}</strong> · {{ $case[2] }}</li>
            @empty
                <li>Belum ada kasus.</li>
            @endforelse
        </ul>
    </div>
</section>
