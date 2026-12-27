<x-app-layout title="Monitor callback">
    <div class="mx-auto max-w-6xl space-y-5 px-4 py-6 text-sm sm:px-6">
        <a href="{{ route('credentials.index') }}" class="font-semibold text-indigo-700">Kembali ke Pengaturan API</a>
        <header class="portal-hero rounded-3xl p-6 sm:p-8">
            <h1 class="text-2xl font-bold sm:text-3xl">Monitor callback</h1>
            <p class="mt-2">Riwayat pengiriman status transaksi ke server Anda. Setiap pengiriman ulang dihitung terpisah.</p>
            @can('active-account')
                <a class="mt-3 inline-block font-semibold underline" href="{{ route('integration.callback') }}">Lihat contoh isi callback</a>
            @endcan
        </header>
        @if ($invalid ?? false)
            <p role="alert" class="member-card">Filter tidak valid. Gunakan huruf, angka, garis bawah atau tanda hubung untuk referensi.
                <a class="font-bold text-indigo-700" href="{{ route('integration.monitor') }}">Atur ulang</a>
            </p>
        @else
            @php
                $isFrozen = auth()->user()->isFrozen();
                $wib = static fn ($value) => \Illuminate\Support\Carbon::parse($value)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB';
            @endphp
            @if (session('notice') || $errors->has('webhook'))
                <p role="status" class="member-card">{{ session('notice') ?: $errors->first('webhook') }}</p>
            @endif
            <form class="member-card grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-5" action="{{ route('integration.monitor') }}">
                <label class="font-semibold">Cari referensi
                    <input class="mt-2 w-full rounded-xl border-slate-300 text-sm" name="ref" maxlength="100" placeholder="Contoh INV-123" value="{{ $filters['ref'] ?? '' }}">
                </label>
                @foreach (['mode' => ['Mode', ['sandbox' => 'Development', 'production' => 'Production']], 'hours' => ['Waktu dibuat', [24 => '24 jam terakhir', 168 => '7 hari terakhir', 720 => '30 hari terakhir']], 'result' => ['Hasil', $labels]] as $field => [$title, $options])
                    <label class="font-semibold">{{ $title }}
                        <select class="mt-2 w-full rounded-xl border-slate-300 text-sm" name="{{ $field }}">
                            <option value="">Semua</option>
                            @foreach ($options as $key => $option)
                                <option value="{{ $key }}" @selected(($filters[$field] ?? '') === (string) $key)>{{ $option }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
                <div class="flex items-center gap-3">
                    <button class="rounded-xl bg-indigo-700 px-4 py-2.5 font-bold text-white">Terapkan</button>
                    <a class="font-semibold text-indigo-700" href="{{ route('integration.monitor') }}">Reset</a>
                </div>
            </form>
            <section aria-label="Ringkasan semua hasil untuk mode, waktu dan referensi terpilih" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($labels as $key => $label)
                    <div class="member-card">
                        <p class="text-slate-600">{{ $label }}</p>
                        <strong class="text-2xl text-indigo-800">{{ $counts[$key] ?? 0 }}</strong>
                    </div>
                @endforeach
            </section>
            <h2 class="text-lg font-bold">{{ $attempts->total() }} pengiriman sesuai filter</h2>
            @forelse ($attempts as $row)
                <article class="member-card space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="break-all font-mono font-bold">{{ $row->ref_id }}</h3>
                        <span class="rounded-lg bg-indigo-50 px-3 py-1 font-semibold text-indigo-800">{{ $row->mode === 'sandbox' ? 'Development' : 'Production' }} · {{ $labels[$row->result] }}</span>
                    </div>
                    <p class="text-slate-600">Pengiriman ke-{{ $row->attempt }} · HTTP {{ $row->http_status ?? '—' }} · Dibuat {{ $wib($row->created_at) }}</p>
                    @foreach (['post_started_at' => 'POST dimulai', 'delivered_at' => 'Diterima', 'next_retry_at' => 'Jadwal'] as $field => $title)
                        @if ($row->$field)
                            <p>{{ $title }} {{ $wib($row->$field) }}</p>
                        @endif
                    @endforeach
                    <p>{{ $isFrozen && $row->result === 'waiting' ? 'Pengiriman diproses otomatis. Hubungi dukungan jika tertahan.' : $row->hint }}</p>
                    @if (! $isFrozen && $row->result === 'waiting' && ! $row->claimed && ! $row->post_started_at && ! $row->outcome && $row->next_retry_at > now()->toDateTimeString())
                        <form method="POST" action="{{ route('webhooks.resend', $row->id) }}">
                            @csrf
                            <button class="font-bold text-indigo-700">Kirim ulang sekarang</button>
                        </form>
                    @endif
                </article>
            @empty
                <p class="member-card">Tidak ada pengiriman yang cocok. Periksa referensi atau perluas rentang waktu.</p>
            @endforelse
            {{ $attempts->links() }}
        @endif
    </div>
</x-app-layout>
