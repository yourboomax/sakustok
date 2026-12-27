<x-admin.layout title="Transfer & voucher">
    <div class="reseller-bar">
        <p class="text-sm font-semibold {{ $transferEnabled ? 'text-emerald-800' : 'text-slate-600' }}">
            {{ $transferEnabled ? 'Pengiriman Premium aktif' : 'Pengiriman baru belum aktif' }}
        </p>
        <a class="reseller-link" href="{{ route('admin.members.index', ['premium' => 1]) }}">Kelola member Premium</a>
    </div>
    <div class="grid gap-3 sm:grid-cols-3">
        @foreach ([
            ['Dana dalam voucher', 'Rp'.number_format($held->amount, 0, ',', '.'), 'held'],
            ['Belum ditukar', $held->total, 'held'],
            ['Lewat waktu', $held->overdue, 'overdue'],
        ] as [$label, $value, $filter])
            <a href="{{ route('admin.transfers.index', ['status' => $filter]) }}"
               class="portal-service flex min-w-0 flex-col justify-between gap-2 rounded-2xl border bg-white p-4 sm:p-5">
                <span class="text-sm font-semibold text-slate-600">{{ $label }}</span>
                <strong class="break-all text-xl tabular-nums {{ $filter === 'overdue' && $value ? 'text-amber-800' : 'text-indigo-900' }}">{{ $value }}</strong>
            </a>
        @endforeach
    </div>
    <p class="reseller-note">Ringkasan mencakup semua member. Voucher yang belum ditukar menahan saldo pengirim. Jika saldo belum kembali setelah jadwal pengembalian berikutnya, periksa mutasi dan log.</p>
    <x-admin.card title="Riwayat pengiriman">
        <form method="GET" class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <x-admin.field name="reference" label="Nomor pengiriman" :value="request('reference')" :required="false" maxlength="22" placeholder="VCR-0000123" />
            <x-admin.field name="member" label="ID pengirim atau penerima" :value="request('member')" :required="false" inputmode="numeric" placeholder="Semua member" />
            <x-admin.field name="kind" label="Jenis" :value="request('kind')" :options="['' => 'Semua', 'transfer' => 'Transfer', 'voucher' => 'Voucher']" :required="false" />
            <x-admin.field name="status" label="Status" :value="request('status')" :options="['' => 'Semua', 'overdue' => 'Lewat waktu'] + \App\Models\MemberTransfer::STATUSES" :required="false" />
            <div class="reseller-inline sm:col-span-2">
                <x-admin.button>Terapkan</x-admin.button>
                <a class="reseller-link min-h-11" href="{{ route('admin.transfers.index') }}">Hapus filter</a>
            </div>
        </form>
        <ul class="divide-y divide-slate-100">
            @forelse ($history as $item)
                @php($overdue = $item->status === 'held' && $item->expires_at?->lte($observedAt))
                <li class="grid min-w-0 items-center gap-3 py-4 text-sm sm:grid-cols-2 xl:grid-cols-4">
                    <div>
                        <strong>{{ $item->reference() }}</strong>
                        <p class="mt-1 text-xs text-slate-600">{{ $item->created_at->timezone('Asia/Jakarta')->format('d/m/Y H.i') }} WIB</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <a class="reseller-link" href="{{ route('admin.members.show', $item->sender_id) }}" aria-label="Pengirim nomor {{ $item->sender_id }}">#{{ $item->sender_id }}</a>
                        <span class="text-slate-600">ke</span>
                        <a class="reseller-link" href="{{ route('admin.members.show', $item->recipient_id) }}" aria-label="Penerima nomor {{ $item->recipient_id }}">#{{ $item->recipient_id }}</a>
                    </div>
                    <div>
                        <strong class="break-all tabular-nums">Rp{{ number_format($item->amount, 0, ',', '.') }}</strong>
                        <p class="mt-1 text-xs text-slate-600">{{ $item->kind === 'voucher' ? 'Voucher' : 'Transfer' }}</p>
                    </div>
                    <div>
                        @if (! $item->isIntact())
                            <strong class="text-rose-800">Bukti tidak cocok</strong>
                        @elseif ($overdue)
                            <strong class="text-amber-800">Lewat waktu</strong>
                        @else
                            <strong>{{ \App\Models\MemberTransfer::STATUSES[$item->status] ?? 'Perlu diperiksa' }}</strong>
                        @endif
                        @if ($item->status === 'held' && $item->expires_at)
                            <p class="mt-1 text-xs text-slate-600">Batas {{ $item->expires_at->timezone('Asia/Jakarta')->format('d/m/Y H.i') }} WIB</p>
                        @endif
                    </div>
                </li>
            @empty
                <li class="reseller-note py-5 text-center">Tidak ada pengiriman yang sesuai.</li>
            @endforelse
        </ul>
        {{ $history->links() }}
    </x-admin.card>
</x-admin.layout>
