<x-admin.layout title="Deposit">
    <x-admin.card title="Aktivasi deposit">
        <p class="text-sm text-slate-600">Saklar aktivasi, kesiapan pembayaran, dan kuota tagihan aktif diatur terpisah dari pembelian.</p>
        <a href="{{ route('admin.deposits.activation') }}" class="inline-flex min-h-11 items-center rounded-xl bg-indigo-700 px-4 text-sm font-bold text-white hover:bg-indigo-800">Buka pengaturan aktivasi</a>
    </x-admin.card>
    <x-admin.card title="Riwayat deposit">
        <p class="text-sm text-slate-600">Tanggal mengikuti waktu pembuatan tagihan dalam WIB. CSV memuat seluruh hasil filter di semua halaman.</p>
        <x-admin.filter label="Referensi tagihan atau pembayaran" :statuses="['unpaid' => 'Belum dibayar', 'paid' => 'Lunas', 'expired' => 'Kedaluwarsa', 'failed' => 'Gagal']">
            <x-admin.field label="Dari tanggal" name="from" type="date" :value="request('from')" :required="false" />
            <x-admin.field label="Sampai tanggal" name="until" type="date" :value="request('until')" :required="false" />
            <label class="py-3 text-sm"><input type="checkbox" name="review" value="1" @checked(request()->boolean('review'))> Perlu tinjauan</label>
        </x-admin.filter>
        <a class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 py-2 text-sm font-bold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50"
           href="{{ route('admin.deposits.export', request()->only('q', 'status', 'from', 'until', 'review')) }}">Unduh CSV (filter ini)</a>
        @forelse ($deposits as $deposit)
            <details class="border-t pt-4">
                <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 text-sm">
                    <div class="min-w-0 break-all">
                        <strong>{{ $deposit->merchant_ref }}</strong>
                        <p>{{ $deposit->user->email }}</p>
                        <p class="text-slate-600">{{ $deposit->created_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                    </div>
                    <span>{{ $deposit->method }} · Rp{{ number_format($deposit->amount, 0, ',', '.') }}</span>
                    <x-admin.status :value="$deposit->status" />
                    @if ($deposit->needs_review)<b class="text-rose-800">Perlu tinjauan</b>@endif
                    <span class="font-bold text-indigo-700">Periksa</span>
                </summary>
                <div class="mt-3 space-y-3 rounded-xl bg-slate-50 p-4 text-sm">
                    <p class="break-all">Referensi pembayaran: {{ $deposit->gateway_ref ?: 'Belum diterima' }} · Biaya Rp{{ number_format($deposit->fee, 0, ',', '.') }}</p>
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
                </div>
            </details>
        @empty<p>Tidak ada deposit yang sesuai.</p>@endforelse
        {{ $deposits->links() }}
    </x-admin.card>
</x-admin.layout>
