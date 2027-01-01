<x-admin.layout title="Deposit">
    <x-admin.card title="Aktivasi deposit">
        <p class="text-sm text-slate-600">Saklar aktivasi, kesiapan pembayaran, dan kuota tagihan aktif diatur terpisah dari pembelian.</p>
        <a href="{{ route('admin.deposits.activation') }}" class="inline-flex min-h-11 items-center rounded-xl bg-indigo-700 px-4 text-sm font-bold text-white hover:bg-indigo-800">Buka pengaturan aktivasi</a>
        <a href="{{ route('admin.binance.index') }}" class="inline-flex min-h-11 items-center rounded-xl border border-indigo-200 px-4 text-sm font-bold text-indigo-800 hover:bg-indigo-50">Verifikasi Binance Pay</a>
    </x-admin.card>
    <x-admin.card title="Riwayat deposit">
        <p class="text-sm text-slate-600">Tanggal mengikuti waktu pembuatan tagihan dalam WIB. CSV memuat seluruh hasil filter di semua halaman.</p>
        @if (request()->filled('deposit_id'))
            <p class="text-sm text-slate-700">Menampilkan deposit #{{ request()->integer('deposit_id') }} dari notifikasi.
                <a href="{{ route('admin.deposits.index') }}" class="font-semibold text-indigo-700 underline">Lihat semua deposit</a>
            </p>
        @endif
        <x-admin.filter label="Referensi tagihan atau pembayaran" :statuses="['unpaid' => 'Belum dibayar', 'paid' => 'Lunas', 'expired' => 'Kedaluwarsa', 'failed' => 'Gagal']">
            <x-admin.field label="Dari tanggal" name="from" type="date" :value="request('from')" :required="false" />
            <x-admin.field label="Sampai tanggal" name="until" type="date" :value="request('until')" :required="false" />
            <label class="py-3 text-sm"><input type="checkbox" name="review" value="1" @checked(request()->boolean('review'))> Perlu tinjauan</label>
        </x-admin.filter>
        <a class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 py-2 text-sm font-bold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50"
           href="{{ route('admin.deposits.export', request()->only('q', 'status', 'from', 'until', 'review', 'deposit_id')) }}">Unduh CSV (filter ini)</a>
        <a class="inline-flex min-h-11 items-center rounded-xl bg-indigo-50 px-4 py-2 text-sm font-bold text-indigo-800 hover:bg-indigo-100"
           href="{{ route('admin.deposits.export', request()->only('q', 'status', 'from', 'until', 'review', 'deposit_id') + ['breakdown' => 1]) }}">CSV dengan rincian biaya</a>
        @if ($settlements)
            <details class="rounded-xl border border-slate-200 p-4">
                <summary class="cursor-pointer text-sm font-bold text-indigo-900">Rekap penyelesaian per metode</summary>
                <p class="mt-2 text-xs leading-5 text-slate-600">Sesuai filter, hanya tagihan baru yang lunas, cocok dengan mutasi dan bebas tinjauan. Selisih adalah penerimaan setelah biaya pemrosesan dikurangi saldo yang dikreditkan. Biaya operasional lainnya belum diperhitungkan.</p>
                @foreach ($settlements as $line)
                    <div class="mt-3 rounded-xl bg-slate-50 p-4">
                        <p class="font-semibold">{{ $line['method'] }} · {{ number_format($line['count'], 0, ',', '.') }} tagihan</p>
                        <dl class="mt-3 grid gap-3 text-sm text-slate-600 sm:grid-cols-2 xl:grid-cols-4">
                            @foreach (['Penerimaan' => 'received', 'Biaya merchant' => 'cost', 'Saldo dikreditkan' => 'credited', 'Selisih' => 'net'] as $label => $key)
                                <div>
                                    <dt>{{ $label }}</dt>
                                    <dd @class(['mt-1 text-base font-bold tabular-nums', 'text-slate-900' => $key !== 'net', 'text-rose-800' => $key === 'net' && $line[$key] < 0, 'text-teal-800' => $key === 'net' && $line[$key] >= 0])>
                                        {{ $line[$key] < 0 ? '−' : '' }}Rp{{ number_format(abs($line[$key]), 0, ',', '.') }}
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endforeach
            </details>
        @endif
        @forelse ($deposits as $deposit)
            @php($amounts = \App\Services\Deposits\DepositAmounts::stored($deposit))
            <details class="border-t pt-4" @if (request()->filled('deposit_id')) open @endif>
                <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 text-sm">
                    <div class="min-w-0 break-all">
                        <strong>{{ $deposit->merchant_ref }}</strong>
                        <p>{{ $deposit->user->email }}</p>
                        <p class="text-slate-600">{{ $deposit->created_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                    </div>
                    <span>{{ $deposit->method }} · Saldo Rp{{ number_format($deposit->amount, 0, ',', '.') }}</span>
                    @if ($deposit->manual_submitted_at && $deposit->status === 'unpaid')
                        <x-member-status value="submitted" />
                    @else
                        <x-admin.status :value="$deposit->status" />
                    @endif
                    @if ($deposit->needs_review)<b class="text-rose-800">Perlu tinjauan</b>@endif
                    <span class="font-bold text-indigo-700">Periksa</span>
                </summary>
                <div class="mt-3 space-y-3 rounded-xl bg-slate-50 p-4 text-sm">
                    @if ($deposit->method === \App\Services\Deposits\BinancePay::METHOD)
                        @if ($deposit->manual_submitted_at)
                            <a class="reseller-link" href="{{ route('admin.binance.index',['invoice'=>$deposit->id]) }}">Periksa bukti Binance Pay</a>
                        @else
                            <p>Belum ada bukti pembayaran dari member.</p>
                        @endif
                    @else
                    <p class="break-all">Referensi pembayaran {{ $deposit->gateway_ref ?: 'belum diterima' }}</p>
                    @if ($amounts)
                        <dl class="grid gap-3 rounded-xl bg-white p-4 text-slate-600 sm:grid-cols-2 xl:grid-cols-4">
                            @foreach (['Nominal deposit' => $amounts->nominal, 'Biaya admin' => $amounts->admin,
                                'Kode unik' => $amounts->unique, 'Biaya kanal member' => $amounts->customer, 'Total bayar' => $amounts->total(),
                                'Potongan layanan' => $amounts->deduction, 'Saldo member' => $amounts->credit(),
                                'Biaya merchant' => $amounts->merchant, 'Penerimaan merchant' => $amounts->received()] as $label => $amount)
                                <div><dt>{{ $label }}</dt><dd class="font-semibold tabular-nums text-slate-900">Rp{{ number_format($amount, 0, ',', '.') }}</dd></div>
                            @endforeach
                        </dl>
                        @if ($deposit->terms_accepted_at)
                            <p>Persetujuan member pada {{ $deposit->terms_accepted_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB.</p>
                        @endif
                    @else
                        <p class="font-semibold text-rose-800">Rincian nominal perlu diperiksa.</p>
                    @endif
                    <p>Batas waktu: {{ $deposit->expired_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · Dibayar: {{ $deposit->paid_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') ?? 'Belum' }}</p>
                    <p>Tinjauan tidak mengubah saldo atau status pembayaran.</p>
                    <form method="POST" action="{{ route('admin.deposits.update', $deposit) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                        <x-admin.field name="reason" label="Catatan pemeriksaan" minlength="5" maxlength="200" />
                        <x-admin.field name="password" label="Kata sandi admin" type="password" />
                        @if ($deposit->needs_review)
                            <p class="text-slate-600">Tinjauan baru ditutup setelah admin lain menyetujui di halaman Persetujuan.</p>
                            <x-admin.field name="otp" label="Kode autentikator" inputmode="numeric" autocomplete="one-time-code" />
                        @endif
                        <x-admin.button name="action" value="{{ $deposit->needs_review ? 'resolve' : 'flag' }}">{{ $deposit->needs_review ? 'Ajukan penutupan tinjauan' : 'Tandai untuk ditinjau' }}</x-admin.button>
                    </form>
                    @endif
                </div>
            </details>
        @empty<p>Tidak ada deposit yang sesuai.</p>@endforelse
        {{ $deposits->links() }}
    </x-admin.card>
</x-admin.layout>
