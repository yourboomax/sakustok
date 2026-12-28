<x-admin.layout title="Monitoring produk">
    <x-admin.monitor-nav />
    @php
        $names = \App\Actions\MemberPanel::CATEGORIES + ['none' => 'Perlu kurasi'];
        $number = fn ($value) => number_format((int) $value, 0, ',', '.');
    @endphp
    @unless ($accepting)
        <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950">Pembelian sedang ditutup untuk semua SKU karena jalur utama belum siap. Kondisi di bawah menunjukkan SKU yang dapat dijual setelah jalur itu dibuka.</p>
    @endunless
    <div class="grid gap-4 lg:grid-cols-3">
        @foreach ($suppliers as $supplier)
            <x-admin.card>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-bold">{{ $supplier['label'] }}</h2>
                    <span @class(['rounded-full px-3 py-1 text-xs font-bold', 'bg-emerald-50 text-emerald-900' => $supplier['open'], 'bg-amber-50 text-amber-950' => $supplier['enabled'] && ! $supplier['open'], 'bg-slate-100 text-slate-700' => ! $supplier['enabled']])>
                        {{ $supplier['open'] ? 'Menerima pesanan' : ($supplier['enabled'] ? 'Pesanan baru ditutup' : 'Belum dinyalakan') }}
                    </span>
                </div>
                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="text-slate-600">Penawaran tersedia</dt><dd class="font-bold tabular-nums">{{ $number($supplier['offers']) }}</dd></div>
                    <div><dt class="text-slate-600">SKU terpetakan</dt><dd class="font-bold tabular-nums">{{ $number($supplier['mapped']) }}@if ($supplier['held'])<span class="block font-semibold text-rose-800">{{ $number($supplier['held']) }} kode ditahan</span>@endif</dd></div>
                    <div class="col-span-2"><dt class="text-slate-600">Upaya 24 jam</dt><dd class="font-semibold tabular-nums">{{ $number($supplier['success']) }} berhasil · {{ $number($supplier['failed']) }} gagal · {{ $number($supplier['pending']) }} diproses</dd></div>
                </dl>
                <p class="text-sm leading-6 text-slate-600">
                    @if ($supplier['sync'])
                        Sinkronisasi {{ $supplier['sync']['at']->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · {{ ['success' => 'berhasil', 'failed' => 'gagal', 'running' => 'berjalan'][$supplier['sync']['status']] ?? $supplier['sync']['status'] }}
                    @else
                        Belum pernah disinkronkan.
                    @endif
                </p>
                @if ($supplier['source'] === 'omnisaku' && $notifications)
                    <p class="rounded-xl bg-slate-50 p-3 text-sm leading-6 text-slate-700">
                        <strong>Webhook masuk</strong><br>
                        @if ($notifications->latest)
                            Terakhir diterima {{ \Illuminate\Support\Carbon::parse($notifications->latest)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · {{ $number($notifications->pending) }} menunggu pemrosesan.
                        @else
                            Belum ada notifikasi yang diterima.
                        @endif
                    </p>
                @endif
                @if ($supplier['refused'])
                    <p class="rounded-xl bg-amber-50 p-3 text-sm text-amber-950">Pesanan semua produk belum dibuka di menu API Privat SakuStok pada panel Omnisaku.</p>
                @endif
                @if ($supplier['sync'] && $supplier['sync']['message'])
                    <p @class(['break-words rounded-xl p-3 text-sm', 'bg-rose-50 text-rose-900' => $supplier['sync']['status'] === 'failed', 'bg-amber-50 text-amber-950' => $supplier['sync']['status'] !== 'failed'])>{{ $supplier['sync']['message'] }}</p>
                @endif
                @if ($supplier['enabled'])
                    <a class="inline-block py-2 text-sm font-bold text-indigo-700" href="{{ route('admin.catalog.index', ['source' => $supplier['source']]) }}">Buka katalog pemasok</a>
                @endif
            </x-admin.card>
        @endforeach
    </div>
    <x-admin.card title="Kondisi jual per merek">
        <nav aria-label="Kategori produk" class="flex flex-wrap gap-2 text-sm font-semibold">
            <a href="{{ route('admin.monitor.products', request()->only('q', 'state', 'source')) }}" @if (! request('category')) aria-current="page" @endif
                @class(['rounded-xl px-4 py-3', 'bg-indigo-700 text-white' => ! request('category'), 'bg-slate-100 text-indigo-900' => request('category')])>Semua {{ $number(array_sum($tabs)) }}</a>
            @foreach ($names as $key => $label)
                @continue(! isset($tabs[$key]))
                <a href="{{ route('admin.monitor.products', ['category' => $key] + request()->only('q', 'state', 'source')) }}" @if (request('category') === $key) aria-current="page" @endif
                    @class(['rounded-xl px-4 py-3', 'bg-indigo-700 text-white' => request('category') === $key, 'bg-slate-100 text-indigo-900' => request('category') !== $key])>{{ $label }} {{ $number($tabs[$key]) }}</a>
            @endforeach
        </nav>
        <form method="GET" data-live-filter class="flex flex-wrap items-end gap-3">
            <input type="hidden" name="category" value="{{ request('category') }}">
            <x-admin.field name="q" label="Merek, nama atau SKU" :value="request('q')" :required="false" maxlength="100" />
            <x-admin.field name="state" label="Kondisi" :value="request('state')" :options="['' => 'Semua'] + $states" :required="false" />
            <x-admin.field name="source" label="Dilayani oleh" :value="request('source')" :options="['' => 'Semua'] + array_column($suppliers, 'label', 'source')" :required="false" />
            <x-live-submit />
            <a href="{{ route('admin.monitor.products') }}" class="px-2 py-3 text-sm font-bold text-indigo-700">Atur ulang</a>
        </form>
        <p class="text-sm text-slate-600">{{ $number($totals['total']) }} SKU · {{ $number($totals['ready']) }} siap dijual · {{ $number($totals['blocked']) }} aktif tanpa pemasok</p>
        <div class="divide-y">
            @forelse ($brands as $row)
                <a class="grid gap-2 rounded-xl p-3 text-sm hover:bg-indigo-50 sm:grid-cols-[1.4fr_1fr_1fr] sm:items-center"
                    href="{{ route('admin.monitor.products', ['category' => $row->category ?? 'none', 'brand' => $row->brand]) }}">
                    <span class="order-service"><x-brand-logo :brand="$row->brand" :type="$row->category" size="44" /><span class="min-w-0"><strong class="break-words text-indigo-800">{{ \App\Support\ServiceBrand::label($row->brand) }}</strong><span class="block text-slate-600">{{ $names[$row->category ?? 'none'] ?? $row->category }}</span></span></span>
                    <span class="tabular-nums">{{ $number($row->ready) }} dari {{ $number($row->total) }} siap
                        @if ($row->blocked > 0)<span class="block font-semibold text-rose-800">{{ $number($row->blocked) }} aktif tanpa pemasok</span>@endif
                    </span>
                    <span class="tabular-nums">{{ $row->lowest === null ? 'Belum ada harga jual' : 'Mulai Rp'.$number($row->lowest).($row->category === 'social' ? ' / 1.000' : '') }}
                        @if ($row->vip > 0)<span class="block text-slate-600">{{ $number($row->vip) }} dilayani VIP Payment</span>@endif
                    </span>
                </a>
            @empty
                <p class="py-4 text-sm text-slate-600">Tidak ada produk yang cocok dengan filter ini.</p>
            @endforelse
        </div>
        {{ $brands->links() }}
    </x-admin.card>
</x-admin.layout>
