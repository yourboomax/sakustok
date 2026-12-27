<x-admin.layout title="Persetujuan dua admin">
    <x-admin.card title="Pengajuan">
        <p class="text-sm leading-6 text-slate-600">Pengajuan tidak mengubah saldo, status atau SN. Perubahan hanya terjadi saat admin lain menyetujui. Pengaju tidak dapat menyetujui pengajuannya sendiri. Pengajuan kedaluwarsa setelah {{ \App\Services\ApprovalService::TTL_HOURS }} jam.</p>
        @forelse ($requests as $item)
            <article class="space-y-3 rounded-xl border p-4 text-sm" data-approval="{{ $item->id }}">
                <h3 class="font-semibold">#{{ $item->id }} · {{ $types[$item->action_type] ?? $item->action_type }} · {{ $item->target_type }} {{ $item->target_id }} · <span data-approval-status>{{ $item->status }}</span></h3>
                <dl class="grid gap-2 sm:grid-cols-2">
                    <div><dt class="text-slate-600">Pengaju</dt><dd>{{ $names[$item->maker_id] ?? $item->maker_id }}</dd></div>
                    <div><dt class="text-slate-600">Pemeriksa</dt><dd>{{ $item->approver_id ? ($names[$item->approver_id] ?? $item->approver_id) : '—' }}</dd></div>
                    <div><dt class="text-slate-600">Alasan</dt><dd class="break-all">{{ $item->reason }}</dd></div>
                    <div><dt class="text-slate-600">Kedaluwarsa</dt><dd>{{ \Illuminate\Support\Carbon::parse($item->expires_at, 'UTC')->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</dd></div>
                    <div><dt class="text-slate-600">Hash isi</dt><dd class="break-all font-mono">{{ $item->payload_hash }}</dd></div>
                    <div><dt class="text-slate-600">Hash bukti</dt><dd class="break-all font-mono">{{ $item->evidence_hash ?? '—' }}</dd></div>
                </dl>
                @if ($item->action_type === \App\Services\Deposits\BinanceReview::ACTION && ($verification = \App\Services\ApprovalGrant::payload($item)))
                    <div class="space-y-2 rounded-xl bg-indigo-50 p-4 text-indigo-950">
                        <p class="font-bold">{{ $verification['result'] === 'paid' ? 'Tambahkan saldo' : 'Tutup tanpa kredit' }} · Rp{{ number_format($verification['amount'], 0, ',', '.') }} · {{ $verification['usdt'] }} USDT</p>
                        <p class="break-all">Member #{{ $verification['member'] }} · {{ $verification['reference'] }}</p>
                        <a class="reseller-link" href="{{ route('admin.binance.index', ['invoice'=>$item->target_id]) }}">Lihat bukti dan rekening penerima</a>
                    </div>
                @endif
                @if ($item->action_type === \App\Services\ApprovalService::EXCESS && ($cost = \App\Services\ApprovalGrant::payload($item)))
                    <div class="rounded-lg bg-amber-50 p-3 text-amber-950">
                        <p>Referensi {{ $cost['supplier_ref'] }} · {{ $cost['provider_sku'] }} · bukti #{{ $cost['evidence_id'] }}</p>
                        <p>Batas Rp{{ $cost['max_cost'] }}, aktual Rp{{ $cost['actual_cost'] }}, selisih Rp{{ $cost['excess'] }}.</p>
                        <p>Harga jual Rp{{ $cost['sale_price'] }}, margin Rp{{ $cost['margin'] }}, kerugian Rp{{ $cost['loss'] }}. Tidak ada debit tambahan.</p>
                        <p>{{ $cost['note'] }}</p>
                    </div>
                @endif
                @if ($held = $serials[$item->id] ?? null)
                    <div class="rounded-lg bg-amber-50 p-3 text-amber-950">
                        <p>SN asli dari bukti pemasok, ditahan sebagai <b>{{ $held[2] }}</b>:</p>
                        <p class="mt-1 break-all font-mono">{{ $held[1] }}</p>
                    </div>
                @endif
                @if ($item->action_type === 'transaction.evidence')
                    <p><a class="font-semibold text-indigo-700 hover:underline" href="{{ route('admin.approvals.artifact', $item->id) }}">Unduh artefak bukti</a>. Setiap pembukaan dicatat.</p>
                @endif
                @if ($item->action_type === 'transaction.evidence' && $item->status === 'pending' && (int) $item->maker_id !== auth()->id())
                    <p class="text-slate-600">Isian pengaju disembunyikan agar pemeriksaan Anda mandiri.</p>
                @else
                <details><summary class="cursor-pointer font-semibold">Isi pengajuan</summary>
                    <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-950 p-3 text-xs text-slate-100">{{ json_encode(json_decode($item->payload, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                </details>
                @endif
                @if ($item->status === 'pending' && (int) $item->maker_id !== auth()->id())
                    <form method="POST" action="{{ route('admin.approvals.decide', $item->id) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="decision_request_id" value="{{ Str::uuid() }}">
                        @if ($item->action_type === \App\Services\Deposits\BinanceReview::ACTION && ($verification['result'] ?? null) === 'paid')
                            <p class="text-slate-600">Periksa sendiri pembayaran di riwayat penerima. Cocokkan pengirim, Pay ID, nominal USDT dan waktu. Ketik ID penerimaan dari Binance Pay untuk menyetujui.</p>
                            <x-admin.field name="check[reference]" label="ID penerimaan dari riwayat Binance Pay" :required="false" maxlength="100" autocomplete="off" />
                        @endif
                        @if ($item->action_type === 'transaction.evidence')
                            <fieldset class="space-y-3 rounded-xl border p-4">
                                <legend class="px-1 font-semibold">Pemeriksaan sumber (wajib untuk menyetujui)</legend>
                                <p class="text-slate-600">Buka sendiri sumber resmi Digiflazz, lalu ketik nilai yang Anda lihat di sana. Bila berbeda dari pengajuan, transaksi tetap pending.</p>
                                <x-admin.field name="check[method]" label="Sumber yang Anda periksa" :required="false" :options="['' => '—', ...\App\Services\ApprovalService::EVIDENCE_SOURCES]" />
                                <x-admin.field name="check[reference]" label="Referensi pemeriksaan Anda" :required="false" maxlength="100" />
                                <x-admin.field name="check[ref_id]" label="ref_id" :required="false" maxlength="100" autocomplete="off" />
                                <x-admin.field name="check[customer_no]" label="customer_no" :required="false" maxlength="100" autocomplete="off" />
                                <x-admin.field name="check[status]" label="Status di sumber" :required="false" :options="['' => '—', 'Sukses' => 'Sukses', 'Gagal' => 'Gagal']" />
                            </fieldset>
                        @endif
                        <x-admin.field name="reason" label="Hasil pemeriksaan independen" minlength="5" maxlength="200" />
                        <x-admin.field name="password" label="Kata sandi admin" type="password" />
                        <x-admin.field name="otp" label="Kode autentikator" inputmode="numeric" autocomplete="one-time-code" />
                        <div class="flex gap-2">
                            <x-admin.button name="decision" value="approve">Setujui dan jalankan</x-admin.button>
                            <x-admin.button name="decision" value="reject" class="!bg-slate-700">Tolak</x-admin.button>
                        </div>
                    </form>
                @elseif ($item->status === 'pending')
                    <p class="text-slate-600">Menunggu admin lain.</p>
                @endif
            </article>
        @empty
            <p class="text-sm">Belum ada pengajuan.</p>
        @endforelse
        {{ $requests->links() }}
    </x-admin.card>
</x-admin.layout>
