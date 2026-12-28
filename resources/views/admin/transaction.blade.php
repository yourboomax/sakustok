<x-admin.layout title="Detail transaksi">
    <x-admin.card :title="$order->trx_id">
        <div class="flex flex-wrap gap-3 text-sm"><x-admin.status :value="$order->status" />{{ $order->mode }} · {{ $order->channel }} · {{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</div>
        <p class="break-all font-semibold">{{ $order->ref_id }} · {{ $order->user->email }}</p>
        <p>{{ $order->sku }} · {{ $order->product->name }} · {{ $order->destination }} {{ $order->zone }}</p>
        @if ($order->quantity !== null)
            <p>Jumlah {{ number_format($order->quantity, 0, ',', '.') }} · Terkirim {{ $order->delivered_quantity === null ? 'Belum dilaporkan' : number_format($order->delivered_quantity, 0, ',', '.') }}</p>
            <p>Dana member kembali Rp{{ number_format($order->returnedPrice(), 0, ',', '.') }} · Biaya bersih member Rp{{ number_format($order->price - $order->returnedPrice(), 0, ',', '.') }} · Modal kembali sebagian Rp{{ number_format($order->refunded_cost, 0, ',', '.') }}</p>
        @endif
        <p>Harga Rp{{ number_format($order->price, 0, ',', '.') }} · Modal Rp{{ number_format($order->cost, 0, ',', '.') }} · SN {{ $order->sn ?: 'Belum tersedia' }}</p>
        @foreach ($entries as $entry)<p class="text-sm">{{ $entry->type }}: Rp{{ number_format($entry->amount, 0, ',', '.') }} · Saldo akhir Rp{{ number_format($entry->balance_after, 0, ',', '.') }}</p>@endforeach
    </x-admin.card>
    <x-admin.card title="Pengiriman ke pemasok">
        @forelse ($order->attempts as $attempt)
            <details class="rounded-xl border p-4">
                <summary class="cursor-pointer list-none break-all font-semibold">{{ $attempt->supplier_ref_id }} · {{ $attempt->result }}{{ $attempt->trust ? ' · '.$attempt->trust : '' }} · Lihat data asli</summary>
                <pre class="mt-3 overflow-x-auto rounded-lg bg-slate-950 p-4 text-xs leading-6 text-slate-100">{{ json_encode(['request' => $attempt->request, 'response' => $attempt->raw_response], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            </details>
        @empty<p>Belum ada pengiriman.</p>@endforelse
    </x-admin.card>
    <x-admin.card title="Webhook member" id="webhook">
        <nav class="flex flex-wrap gap-3 text-sm font-semibold" aria-label="Filter webhook">
            @foreach ([0 => 'Semua pengiriman', 1 => 'Perlu kirim ulang'] as $filter => $label)
                <a href="{{ route('admin.transactions.show', ['transaction' => $order, 'retry_only' => $filter]) }}#webhook"
                   @if ($retryOnly === (bool) $filter) aria-current="page" @endif
                   @class(['rounded-lg px-3 py-2', 'bg-indigo-700 text-white' => $retryOnly === (bool) $filter, 'bg-slate-100 text-indigo-800' => $retryOnly !== (bool) $filter])>{{ $label }}</a>
            @endforeach
        </nav>
        <p class="text-sm text-slate-600">Satu transaksi dapat memiliki beberapa event, misalnya event final lalu pelepasan SN. Setiap event dinilai dan dikirim ulang terpisah. Filter menampilkan kegagalan terakhir per event tanpa bukti penerimaan, klaim atau jadwal aktif. Cocokkan dengan log penerima sebelum mengambil tindakan. Hasil tidak pasti perlu diperiksa di semua pengiriman.</p>
        @forelse ($webhooks as $item)
            <article class="space-y-3 rounded-xl border p-4 text-sm">
                <h3 class="font-semibold">Event {{ $item->event_no }} · Pengiriman ke-{{ $item->attempt }} · HTTP {{ $item->http_status ?? 'Belum ada respons' }}</h3>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div><dt class="text-slate-600">ID event</dt><dd class="break-all font-mono">{{ $item->event_id ?? 'Belum tercatat' }}</dd></div>
                    <div><dt class="text-slate-600">Hasil</dt><dd>{{ $item->outcome ?? 'Belum tercatat' }}</dd></div>
                    @foreach (['post_started_at' => 'POST dimulai', 'delivered_at' => 'Diterima', 'next_retry_at' => 'Jadwal kirim'] as $key => $label)
                        <div><dt class="text-slate-600">{{ $label }}</dt><dd>{{ $item->{$key} ? \Illuminate\Support\Carbon::parse($item->{$key}, 'UTC')->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB' : '—' }}</dd></div>
                    @endforeach
                    <div><dt class="text-slate-600">Token klaim (potongan)</dt><dd class="font-mono">{{ $item->claim_prefix !== null ? $item->claim_prefix.'…' : '—' }}</dd></div>
                </dl>
                @if ($item->resendable)
                    <details><summary class="cursor-pointer font-semibold text-indigo-700">Kirim ulang event {{ $item->event_no }}</summary>
                        <form method="POST" action="{{ route('admin.transactions.webhook', $order) }}" class="mt-3 space-y-3">
                            @csrf
                            <input type="hidden" name="event_id" value="{{ $item->event_id }}">
                            <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                            <x-admin.field name="reason" label="Alasan" minlength="5" maxlength="200" />
                            <x-admin.field name="password" label="Kata sandi admin" type="password" />
                            <x-admin.button>Kirim ulang event {{ $item->event_no }}</x-admin.button>
                        </form>
                    </details>
                @endif
            </article>
        @empty
            <p class="text-sm">{{ $retryOnly ? 'Tidak ada kegagalan yang sesuai filter.' : 'Belum ada pengiriman webhook.' }}</p>
        @endforelse
    </x-admin.card>
    <x-admin.card title="{{ $order->needs_review ? 'Perlu tinjauan' : 'Tindakan admin' }}">
        <p class="text-sm leading-6 text-slate-600">Status akhir tidak bisa diganti. Timeout harus tetap diproses. Refund manual, bukti alternatif, pelepasan SN dan penutupan tinjauan tanpa bukti lengkap memerlukan persetujuan dua admin.</p>
        <form method="POST" action="{{ route('admin.transactions.update', $order) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
            <x-admin.field name="reason" label="Alasan atau hasil pemeriksaan" minlength="5" maxlength="200" />
            <x-admin.field type="password" name="password" label="Kata sandi admin (wajib untuk menutup tinjauan)" :required="false" />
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
        </form>
    </x-admin.card>
    <x-admin.card title="Ajukan persetujuan dua admin">
        <form method="POST" action="{{ route('admin.approvals.store', $order) }}" enctype="multipart/form-data" class="space-y-4">
            @csrf
            <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
            <x-admin.field name="type" label="Jenis pengajuan" :options="[
                'transaction.refund' => 'Refund manual (semua upaya terbukti gagal atau tidak terkirim)',
                'transaction.resolve' => 'Tutup tinjauan transaksi final',
                'transaction.release_sn' => 'Lepas SN asli pemasok yang ditahan (contact, phone_like atau unicode)',
                'transaction.reconcile_excess_cost' => 'Rekonsiliasi biaya sukses di atas batas tanpa debit tambahan',
                'transaction.evidence' => 'Bukti alternatif pemasok untuk upaya ambigu',
            ]" />
            <x-admin.field name="note" label="Catatan rekonsiliasi biaya (wajib untuk biaya di atas batas)" :required="false" minlength="5" maxlength="200" />
            <x-admin.field name="reason" label="Alasan pengajuan" minlength="5" maxlength="200" />
            <fieldset class="space-y-3 rounded-xl border p-4">
                <legend class="px-1 text-sm font-semibold">Bukti alternatif (hanya untuk jenis bukti alternatif)</legend>
                <p class="text-xs text-slate-600">Lampirkan artefak asli dan referensi resmi yang dapat diperiksa ulang. Isian Anda disimpan sebagai transkripsi admin, bukan data pemasok. SN tidak dapat diisi: SN hanya berasal dari bukti pemasok.</p>
                <x-admin.field name="source" label="Sumber" :required="false" :options="['' => '—', ...\App\Services\ApprovalService::EVIDENCE_SOURCES]" />
                <x-admin.field name="reference" label="Nomor tiket, invoice atau referensi ekspor" :required="false" minlength="3" maxlength="100" />
                <x-admin.field name="observed_at" type="datetime-local" label="Waktu bukti diambil (WIB)" :required="false" />
                <x-admin.field name="artifact" type="file" label="Artefak asli (PDF, PNG, JPG, WebP, maksimal 2 MB)" :required="false" accept=".pdf,.png,.jpg,.jpeg,.webp" />
                @foreach (['ref_id' => 'ref_id', 'customer_no' => 'customer_no', 'buyer_sku_code' => 'buyer_sku_code', 'rc' => 'rc (kosongkan bila tidak ditampilkan)'] as $field => $label)
                    <x-admin.field name="statement[{{ $field }}]" :label="$label" :required="false" maxlength="100" />
                @endforeach
                <x-admin.field name="statement[status]" label="Status di sumber" :required="false" :options="['' => '—', 'Sukses' => 'Sukses', 'Gagal' => 'Gagal']" />
            </fieldset>
            <x-admin.field type="password" name="password" label="Kata sandi admin" />
            <x-admin.field name="otp" label="Kode autentikator" inputmode="numeric" autocomplete="one-time-code" />
            <x-admin.button>Ajukan</x-admin.button>
        </form>
    </x-admin.card>
</x-admin.layout>
