<x-admin.layout title="Detail transaksi">
    <x-admin.card :title="$order->trx_id">
        <div class="flex flex-wrap gap-3 text-sm"><x-admin.status :value="$order->status" />{{ $order->mode }} · {{ $order->channel }} · {{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</div>
        <p class="break-all font-semibold">{{ $order->ref_id }} · {{ $order->user->email }}</p>
        <p>{{ $order->sku }} · {{ $order->product->name }} · {{ $order->destination }} {{ $order->zone }}</p>
        <p>Harga Rp{{ number_format($order->price, 0, ',', '.') }} · Modal Rp{{ number_format($order->cost, 0, ',', '.') }} · SN {{ $order->sn ?: 'Belum tersedia' }}</p>
        @foreach ($entries as $entry)<p class="text-sm">{{ $entry->type }}: Rp{{ number_format($entry->amount, 0, ',', '.') }} · Saldo akhir Rp{{ number_format($entry->balance_after, 0, ',', '.') }}</p>@endforeach
    </x-admin.card>
    <x-admin.card title="Percobaan ke pemasok">
        @forelse ($order->attempts as $attempt)
            <details class="rounded-xl border p-4">
                <summary class="cursor-pointer list-none break-all font-semibold">{{ $attempt->supplier_ref_id }} · {{ $attempt->result }} · Lihat data asli</summary>
                <pre class="mt-3 overflow-x-auto rounded-lg bg-slate-950 p-4 text-xs leading-6 text-slate-100">{{ json_encode(['request' => $attempt->request, 'response' => $attempt->raw_response], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            </details>
        @empty<p>Belum ada percobaan.</p>@endforelse
    </x-admin.card>
    <x-admin.card title="Webhook member" id="webhook">
        <nav class="flex flex-wrap gap-3 text-sm font-semibold" aria-label="Filter webhook">
            @foreach ([0 => 'Semua percobaan', 1 => 'Perlu kirim ulang'] as $filter => $label)
                <a href="{{ route('admin.transactions.show', ['transaction' => $order, 'retry_only' => $filter]) }}#webhook"
                   @if ($retryOnly === (bool) $filter) aria-current="page" @endif
                   @class(['rounded-lg px-3 py-2', 'bg-indigo-700 text-white' => $retryOnly === (bool) $filter, 'bg-slate-100 text-indigo-800' => $retryOnly !== (bool) $filter])>{{ $label }}</a>
            @endforeach
        </nav>
        <p class="text-sm text-slate-600">Filter menampilkan kegagalan terakhir tanpa bukti penerimaan, klaim atau jadwal aktif. Cocokkan dengan log penerima sebelum mengambil tindakan. Hasil tidak pasti perlu diperiksa di semua percobaan.</p>
        @forelse ($webhooks as $item)
            <article class="space-y-3 rounded-xl border p-4 text-sm">
                <h3 class="font-semibold">Percobaan {{ $item->attempt }} · HTTP {{ $item->http_status ?? 'Belum ada respons' }}</h3>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div><dt class="text-slate-600">ID event</dt><dd class="break-all font-mono">{{ $item->event_id ?? 'Belum tercatat' }}</dd></div>
                    <div><dt class="text-slate-600">Hasil</dt><dd>{{ $item->outcome ?? 'Belum tercatat' }}</dd></div>
                    @foreach (['post_started_at' => 'POST dimulai', 'delivered_at' => 'Diterima', 'next_retry_at' => 'Jadwal kirim'] as $key => $label)
                        <div><dt class="text-slate-600">{{ $label }}</dt><dd>{{ $item->{$key} ? \Illuminate\Support\Carbon::parse($item->{$key}, 'UTC')->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB' : '—' }}</dd></div>
                    @endforeach
                    <div><dt class="text-slate-600">Token klaim (potongan)</dt><dd class="font-mono">{{ $item->claim_prefix !== null ? $item->claim_prefix.'…' : '—' }}</dd></div>
                </dl>
            </article>
        @empty
            <p class="text-sm">{{ $retryOnly ? 'Tidak ada kegagalan yang sesuai filter.' : 'Belum ada percobaan webhook.' }}</p>
        @endforelse
    </x-admin.card>
    <x-admin.card title="{{ $order->needs_review ? 'Perlu tinjauan' : 'Tindakan admin' }}">
        <p class="text-sm leading-6 text-slate-600">Status akhir tidak bisa diganti. Refund manual hanya untuk debit transaksi gagal yang belum dikembalikan. Timeout harus tetap diproses.</p>
        <form method="POST" action="{{ route('admin.transactions.update', $order) }}" class="space-y-4">
            @csrf
            <x-admin.field name="reason" label="Alasan atau hasil pemeriksaan" minlength="5" maxlength="200" />
            <div class="flex flex-wrap gap-2">
                <x-admin.button name="action" value="flag">Tandai untuk ditinjau</x-admin.button>
                @if ($order->status === 'pending' && $order->created_at->lt(now()->subMinutes(15)))
                    <x-admin.button name="action" value="check">Evaluasi bukti dan pulihkan pesanan</x-admin.button>
                    <p>Referensi yang diakui tertunda oleh pemasok dapat dicek ulang. Hasil tidak pasti tetap menunggu konfirmasi.</p>
                @elseif ($order->status === 'pending' && $order->attempts->last()?->result === 'pending' && $order->created_at->gte(now()->subMinutes(15)))
                    <x-admin.button name="action" value="check">Cek referensi yang sama</x-admin.button>
                @elseif ($order->status !== 'pending' && $order->needs_review)
                    <x-admin.button name="action" value="resolve">Selesaikan tinjauan</x-admin.button>
                @endif
            </div>
            @if ($order->status === 'failed' && $order->mode === 'production' && $entries->contains('type', 'purchase') && ! $entries->contains('type', 'refund'))
                <x-admin.field type="password" name="password" label="Kata sandi admin untuk refund" :required="false" />
                <x-admin.button name="action" value="refund">Kembalikan Rp{{ number_format($order->price, 0, ',', '.') }}</x-admin.button>
            @endif
        </form>
    </x-admin.card>
</x-admin.layout>
