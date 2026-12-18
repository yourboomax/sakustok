<x-admin.layout title="Rekonsiliasi">
    <x-admin.card title="Selisih saldo member saat ini">
        <p class="text-sm text-slate-600">Saldo tersimpan dibandingkan dengan jumlah seluruh mutasi per akun, tanpa mengubah saldo.</p>
        @forelse ($wallets as $wallet)
            <p class="break-all rounded-xl bg-rose-50 p-3 text-sm text-rose-900">{{ $wallet->email }} · Saldo Rp{{ number_format($wallet->balance, 0, ',', '.') }} · Mutasi Rp{{ number_format($wallet->ledger, 0, ',', '.') }}</p>
        @empty<p class="font-semibold text-emerald-800">Tidak ada selisih saldo member.</p>@endforelse
        {{ $wallets->links() }}
    </x-admin.card>
    <x-admin.card title="Mutasi pemasok per hari">
        <p class="text-sm leading-6 text-slate-600">Masukkan total debit pembelian bersih dari laporan pemasok, tanpa top up saldo. Dibandingkan dengan modal pesanan sukses berdasarkan tanggal final WIB, tanpa sandbox. Laporan baru menggantikan pembanding hari yang sama dan tercatat di log audit.</p>
        <form method="POST" action="{{ route('admin.report') }}" class="flex flex-wrap items-end gap-4">
            @csrf
            <x-admin.field name="day" label="Tanggal WIB" type="date" :value="now('Asia/Jakarta')->subDay()->toDateString()" />
            <x-admin.field name="reported" label="Debit pemasok (Rp)" type="number" min="0" />
            <x-admin.button>Bandingkan</x-admin.button>
        </form>
        @forelse ($reports as $report)
            <div class="grid gap-2 border-t pt-4 text-sm sm:grid-cols-3">
                <div><strong>{{ $report->day }}</strong><p>Tertunda: {{ $report->unresolved }}</p><p>Saldo berbeda: {{ $report->wallet_mismatches }}</p></div>
                <div>Modal Rp{{ number_format($report->expected, 0, ',', '.') }}<p>Pemasok {{ is_null($report->reported) ? 'belum dilaporkan' : 'Rp'.number_format($report->reported, 0, ',', '.') }}</p></div>
                @if (!is_null($report->reported))
                    <strong @class(['text-rose-800' => $report->expected != $report->reported])>Selisih Rp{{ number_format($report->expected - $report->reported, 0, ',', '.') }}</strong>
                @endif
            </div>
        @empty<p>Belum ada rekonsiliasi harian.</p>@endforelse
        {{ $reports->links() }}
    </x-admin.card>
</x-admin.layout>
