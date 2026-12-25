<x-admin.layout title="Kasus anti-fraud">
    <x-admin.monitor-nav />
    <x-admin.card>
        <p class="text-sm leading-6 text-slate-600">Sinyal adalah alasan untuk memeriksa, bukan bukti penipuan. Meninjau kasus tidak mengubah saldo, status transaksi, atau akses akun. Bukti baru dapat membuka kembali kasus.</p>
        <details class="rounded-xl bg-indigo-50 p-4 text-sm">
            <summary class="cursor-pointer list-none font-bold text-indigo-800">Lihat {{ count($rules) }} aturan deteksi</summary>
            <dl class="mt-4 space-y-3">
                @foreach ($rules as [$level, $label, $description])
                    <div><dt class="font-semibold">{{ $label }}</dt><dd class="mt-1 leading-6 text-slate-700">{{ $description }}</dd></div>
                @endforeach
            </dl>
        </details>
        <form class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-3" method="GET">
            <x-admin.field name="state" label="Status" :required="false" :value="request('state')" :options="['' => 'Semua'] + $states" />
            <x-admin.field name="level" label="Prioritas" :required="false" :value="request('level')" :options="['' => 'Semua', 'critical' => 'Tinggi', 'warning' => 'Waspada']" />
            <x-admin.field name="rule" label="Aturan" :required="false" :value="request('rule')" :options="['' => 'Semua'] + array_map(fn ($rule) => $rule[1], $rules)" />
            <x-admin.field name="ip" label="Alamat IP" :required="false" :value="request('ip')" />
            <x-admin.field name="user_id" label="ID akun" type="number" min="1" :required="false" :value="request('user_id')" />
            <div class="flex items-center gap-3"><x-admin.button>Terapkan</x-admin.button><a class="py-3 text-sm font-bold text-indigo-800" href="{{ route('admin.monitor.alerts') }}">Atur ulang</a></div>
        </form>
    </x-admin.card>
    @forelse ($cases as $case)
        <x-admin.card>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-lg font-bold">#{{ $case->id }} · {{ $rules[$case->rule][1] }}</h2>
                <div class="flex flex-wrap gap-2 text-xs font-bold">
                    <span @class(['rounded-full px-3 py-2', 'bg-rose-100 text-rose-900' => $case->level === 'critical', 'bg-amber-100 text-amber-950' => $case->level !== 'critical'])>{{ $case->level === 'critical' ? 'Prioritas tinggi' : 'Waspada' }}</span>
                    <span class="rounded-full bg-indigo-50 px-3 py-2 text-indigo-900">{{ $states[$case->state] }}</span>
                </div>
            </div>
            <p>{{ $case->summary }}</p>
            <div class="flex flex-wrap gap-2 text-sm">
                @foreach (json_decode($case->evidence, true) as $key => $value)
                    <span class="max-w-full break-words rounded-lg bg-slate-100 px-3 py-2">{{ ucfirst(str_replace('_', ' ', $key)) }}: <strong>{{ $value }}</strong></span>
                @endforeach
            </div>
            <p class="break-words text-sm text-slate-600">Bukti terakhir: {{ \Illuminate\Support\Carbon::parse($case->last_seen_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB @if ($case->ip) · IP {{ $case->ip }} @endif</p>
            <div class="flex flex-wrap gap-4 text-sm font-bold text-indigo-800">
                <a class="hover:underline" href="{{ route('admin.monitor.alerts.show', $case->id) }}">Detail dan log kasus #{{ $case->id }}</a>
                @if ($case->user_id)<a class="hover:underline" href="{{ route('admin.members.show', $case->user_id) }}">Periksa member #{{ $case->user_id }}</a>@endif
                @if ($case->subject_type === 'transaction')
                    <a class="hover:underline" href="{{ route('admin.transactions.show', $case->subject_id) }}">Buka transaksi</a>
                @elseif ($case->subject_type === 'deposit')
                    <a class="hover:underline" href="{{ route('admin.monitor.logs', ['source' => 'deposits', 'id' => $case->subject_id]) }}">Periksa deposit</a>
                @elseif ($case->ip)
                    <a class="hover:underline" href="{{ route('admin.monitor.logs', ['source' => $case->rule === 'callback' ? 'callbacks' : $case->subject_type, 'ip' => $case->ip]) }}">Lihat kejadian IP ini</a>
                @endif
            </div>
            @if ($case->note)<p class="break-words rounded-xl bg-slate-50 p-3 text-sm"><strong>{{ $case->reviewer }}</strong> · {{ $case->note }}</p>@endif
            <details @if (request('case')) open @endif>
                <summary class="cursor-pointer list-none py-2 font-semibold text-indigo-700">Catat hasil pemeriksaan</summary>
                <form method="POST" action="{{ route('admin.monitor.review', $case->id) }}" class="mt-3 grid items-end gap-3 md:grid-cols-[1fr_2fr_auto]">
                    @csrf
                    <input type="hidden" name="version" value="{{ \App\Services\FraudMonitor::version($case) }}">
                    <x-admin.field name="state" label="Status kasus" :options="$states" :value="$case->state" />
                    <x-admin.field name="note" label="Catatan (tanpa data rahasia)" minlength="5" maxlength="200" />
                    @if (in_array($case->rule, \App\Services\FraudMonitor::FINANCIAL, true))
                        <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                        <x-admin.field type="password" name="password" label="Kata sandi (penutupan perlu admin kedua)" :required="false" />
                        <x-admin.field name="otp" label="Kode autentikator (wajib untuk menutup alert finansial)" :required="false" inputmode="numeric" />
                    @endif
                    <x-admin.button>Simpan</x-admin.button>
                </form>
            </details>
        </x-admin.card>
    @empty
        <x-admin.card><p class="text-sm text-slate-600">Belum ada kasus yang cocok. Jalankan pemindaian dari Ikhtisar untuk memeriksa data terbaru.</p></x-admin.card>
    @endforelse
    {{ $cases->links() }}
</x-admin.layout>
