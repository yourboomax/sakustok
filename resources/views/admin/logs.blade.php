<x-admin.layout title="Log aktivitas">
    <x-admin.monitor-nav />
    @if ($scope)
        <x-admin.card>
            <a href="{{ route('admin.monitor.alerts.show', $scope->alert->id) }}" class="inline-block font-bold text-indigo-800 hover:underline">Kasus anti-fraud #{{ $scope->alert->id }}</a>
            <x-admin.fraud-context :scope="$scope" />
            <p class="text-sm text-slate-600">Filter kasus terkunci. Pilih Atur ulang untuk melihat seluruh log sumber ini.</p>
        </x-admin.card>
    @endif
    <x-admin.card title="Sumber log">
        <nav aria-label="Sumber log" class="flex flex-wrap gap-2">
            @foreach ($sources as $key => $label)
                <a href="{{ route('admin.monitor.logs', ['source' => $key]) }}" @class(['rounded-xl border px-3 py-3 text-sm font-semibold', 'border-indigo-700 bg-indigo-50 text-indigo-900' => $source === $key, 'border-slate-200 hover:border-indigo-400' => $source !== $key])>{{ $label }}</a>
            @endforeach
        </nav>
        <form class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-3 [&_input[readonly]]:bg-slate-100" method="GET">
            <input type="hidden" name="source" value="{{ $source }}">
            @if ($scope)
                <input type="hidden" name="case" value="{{ $scope->alert->id }}">
                <input type="hidden" name="subject_id" value="{{ $scope->alert->subject_id }}">
            @endif
            <div class="flex flex-wrap gap-4 text-sm sm:col-span-2 xl:col-span-3">
                <label class="flex items-center gap-2"><input type="checkbox" name="recent" value="1" @checked(request()->boolean('recent'))>24 jam terakhir</label>
                @if (in_array($source, ['api', 'webhooks']))<label class="flex items-center gap-2"><input type="checkbox" name="errors" value="1" @checked(request()->boolean('errors'))>Hanya galat</label>@endif
            </div>
            <x-admin.field type="date" name="from" label="Mulai (WIB)" :value="$filters['from'] ?? null" :readonly="isset($fixed['from'])" :required="false" />
            <x-admin.field type="date" name="until" label="Sampai (WIB)" :value="$filters['until'] ?? null" :readonly="isset($fixed['until'])" :required="false" />
            <x-admin.field type="number" name="id" label="ID catatan" :value="$filters['id'] ?? null" :readonly="isset($fixed['id'])" min="1" :required="false" />
            @if ($ip)<x-admin.field name="ip" label="Alamat IP" :value="$filters['ip'] ?? null" :readonly="isset($fixed['ip'])" :required="false" />@endif
            @if ($user)<x-admin.field type="number" name="user_id" label="ID akun" :value="$filters['user_id'] ?? null" :readonly="isset($fixed['user_id'])" min="1" :required="false" />@endif
            @if ($http)<x-admin.field type="number" name="http" label="Kode HTTP" :value="$filters['http'] ?? null" :readonly="isset($fixed['http'])" min="100" max="599" :required="false" />@endif
            <div class="flex items-center gap-3"><x-admin.button>Terapkan</x-admin.button><a class="py-3 text-sm font-bold text-indigo-800" href="{{ route('admin.monitor.logs', ['source' => $source]) }}">Atur ulang</a></div>
        </form>
    </x-admin.card>
    <x-admin.card :title="$sources[$source].' · '.$logs->total().' catatan'">
        <p class="text-sm text-slate-600">Urutan terbaru dahulu. Tampilan dibatasi ke metadata, tanpa isi permintaan, kunci, URL webhook, atau detail pengecualian.</p>
        @php
            $labels = ['user_id' => 'Akun', 'actor_id' => 'Pelaku', 'event' => 'Kejadian', 'ip' => 'IP', 'http_status' => 'HTTP', 'status_code' => 'HTTP', 'duration_ms' => 'Durasi (ms)', 'method' => 'Metode', 'path' => 'Rute', 'transaction_id' => 'Transaksi', 'attempt' => 'Percobaan', 'delivered_at' => 'Terkirim', 'next_retry_at' => 'Jadwal', 'trx_id' => 'Transaksi', 'sku' => 'SKU', 'price' => 'Harga', 'status' => 'Status', 'mode' => 'Mode', 'channel' => 'Kanal', 'result' => 'Hasil', 'supplier_product_id' => 'ID seller', 'merchant_ref' => 'Referensi', 'amount' => 'Nominal', 'needs_review' => 'Tinjauan', 'type' => 'Jenis', 'balance_after' => 'Saldo akhir', 'reference_type' => 'Jenis rujukan', 'reference_id' => 'ID rujukan', 'source' => 'Sumber', 'environment' => 'Lingkungan', 'received' => 'Diterima', 'repriced' => 'Harga berubah', 'action' => 'Aksi', 'subject_type' => 'Objek', 'subject_id' => 'ID objek', 'queue' => 'Antrean', 'connection' => 'Koneksi'];
        @endphp
        @forelse ($logs as $log)
            <article class="grid gap-3 border-t border-slate-200 pt-4 text-sm lg:grid-cols-[175px_1fr]">
                <div>
                    <strong>#{{ $log->id }}</strong>
                    <p class="text-xs text-slate-600">{{ \Illuminate\Support\Carbon::parse($log->occurred_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB</p>
                    @if ($source === 'orders' || isset($log->transaction_id))
                        <a class="mt-2 inline-block font-semibold text-indigo-700 hover:underline" href="{{ route('admin.transactions.show', $log->transaction_id ?? $log->id) }}">Buka transaksi</a>
                    @elseif ($source === 'deposits')
                        <a class="mt-2 inline-block font-semibold text-indigo-700 hover:underline" href="{{ route('admin.deposits.index', ['q' => $log->merchant_ref]) }}">Buka deposit</a>
                    @endif
                </div>
                <dl class="flex min-w-0 flex-wrap gap-x-5 gap-y-2">
                    @foreach ((array) $log as $field => $value)
                        @continue(!isset($labels[$field]) || is_null($value))
                        <div class="min-w-0 break-words"><dt class="text-xs text-slate-500">{{ $labels[$field] }}</dt><dd class="font-semibold">
                            @if (in_array($field, ['amount', 'price', 'balance_after']))
                                Rp{{ number_format($value, 0, ',', '.') }}
                            @elseif (in_array($field, ['delivered_at', 'next_retry_at']))
                                {{ \Illuminate\Support\Carbon::parse($value)->timezone('Asia/Jakarta')->format('d/m H:i:s') }} WIB
                            @elseif ($field === 'needs_review')
                                {{ $value ? 'Ya' : 'Tidak' }}
                            @else
                                {{ $value }}
                            @endif
                        </dd></div>
                    @endforeach
                </dl>
            </article>
        @empty<p class="py-4 text-sm text-slate-600">Tidak ada log yang cocok.</p>@endforelse
        {{ $logs->links() }}
    </x-admin.card>
</x-admin.layout>
