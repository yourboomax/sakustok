<x-admin.layout title="Verifikasi Binance Pay">
    <x-admin.card title="Kurs dan penerima">
        <div class="grid items-stretch gap-3 text-sm sm:grid-cols-3">
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-slate-600">Kurs USDT ke rupiah</p>
                <p class="my-1 text-lg font-bold tabular-nums">{{ $options['market']['price'] ?? 'Belum tersedia' }}</p>
                @if ($options['market'])
                    <p class="text-xs leading-5 text-slate-600">{{ $options['market']['source'] }} · {{ $options['market']['at'] }}</p>
                @endif
            </div>
            <div class="rounded-xl bg-indigo-50 p-4 text-indigo-950">
                <p>Contoh saldo Rp500.000</p>
                <p class="my-1 text-lg font-bold tabular-nums">{{ $options['example'] ? $options['example'].' USDT' : '—' }}</p>
                <p class="text-xs">Nominal dikunci {{ $options['minutes'] ?? '—' }} menit</p>
            </div>
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-slate-600">Pay ID {{ $options['id'] ?: 'belum diatur' }}</p>
                <p class="my-1 break-all text-lg font-bold">{{ $options['account'] ?: 'Belum tersedia' }}</p>
                <p class="text-xs leading-5 text-slate-600">{{ ! $options['configured'] ? 'Akses server belum aktif' : ($options['paused'] ? 'Tagihan baru dijeda' : 'Terbatas untuk akun yang disetujui') }}</p>
            </div>
        </div>
        <form method="POST" action="{{ route('admin.binance.rate') }}">
            @csrf
            <x-admin.button>Perbarui kurs</x-admin.button>
        </form>
        <details>
            <summary class="cursor-pointer py-2 text-sm font-bold text-indigo-700">Pengaturan Binance Pay</summary>
            <form method="POST" action="{{ route('admin.binance.settings') }}" class="mt-3 grid gap-4 sm:grid-cols-2">
                @csrf @method('PUT')
                <x-admin.field name="spread" label="Penyesuaian kurs (%)" :value="$options['spread']" maxlength="5" inputmode="decimal" />
                <x-admin.field name="minutes" label="Durasi penguncian (menit)" :value="$options['minutes']" type="number" min="5" max="180" />
                <x-admin.field name="paused" label="Penerbitan tagihan baru" :value="(int)$options['paused']" :options="[0=>'Ikuti izin server',1=>'Jeda']" />
                <x-admin.field name="reason" label="Alasan perubahan" minlength="5" maxlength="200" />
                <p class="text-sm leading-6 text-slate-600 sm:col-span-2">Gunakan 0–20% dan 5–180 menit. Pay ID, nama penerima, dan daftar akun luar negeri yang disetujui diatur di server. Perubahan berlaku untuk tagihan baru.</p>
                <x-admin.field name="password" label="Kata sandi admin" type="password" />
                <x-admin.button class="self-end">Simpan pengaturan Binance Pay</x-admin.button>
            </form>
        </details>
    </x-admin.card>
    <x-admin.card title="Bukti pembayaran manual">
        <div class="flex flex-wrap items-center gap-4 text-sm">
            <a class="reseller-link" href="{{ route('admin.deposits.index') }}">Semua deposit</a>
            <a class="reseller-link" href="{{ route('admin.binance.index') }}">Semua bukti Binance</a>
            <a class="reseller-link" href="{{ route('admin.approvals.index') }}">Persetujuan dua admin</a>
        </div>
        <p class="max-w-3xl text-sm leading-6 text-slate-600">Buka riwayat akun penerima di Binance Pay. Cocokkan pengirim, waktu, Pay ID, mata uang, jumlah dan status dana masuk. Order ID dari member saja belum membuktikan pembayaran.</p>
        @forelse ($bills as $bill)
            @php
                $detail = \App\Services\Deposits\BinancePay::invoice($bill);
                $reference = \App\Services\Deposits\BinanceReview::proof($bill);
            @endphp
            <article class="space-y-4 rounded-2xl border p-4 text-sm sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <h3 class="break-all font-bold">{{ $bill->merchant_ref }}</h3>
                        <a class="reseller-link break-all" href="{{ route('admin.members.show', $bill->user_id) }}">#{{ $bill->user_id }} · {{ $bill->user?->name }}</a>
                    </div>
                    @if ($bill->status === 'unpaid')
                        <x-member-status value="submitted" />
                    @else
                        <x-admin.status :value="$bill->status" />
                    @endif
                </div>
                @if ($reference && $detail)
                    <dl class="grid gap-4 rounded-xl bg-slate-50 p-4 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ([
                            'Dana yang harus diterima' => $detail['usdt'].' USDT',
                            'Saldo member' => 'Rp'.number_format($bill->amount, 0, ',', '.'),
                            'Penerima' => $detail['account'].' · '.$detail['payId'],
                            'Order ID atau TxID member' => $reference,
                            'Bukti dikirim' => $bill->manual_submitted_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB',
                            'Batas kirim bukti' => $bill->expired_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB',
                        ] as $label => $value)
                            <div class="min-w-0"><dt class="text-xs text-slate-600">{{ $label }}</dt><dd class="mt-1 break-all font-bold tabular-nums">{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($bill->status === 'unpaid')
                        <details @if(request()->has('invoice')) open @endif>
                            <summary class="cursor-pointer py-2 font-bold text-indigo-700">Ajukan hasil pemeriksaan</summary>
                            <form method="POST" action="{{ route('admin.binance.propose', $bill->id) }}" class="mt-3 grid gap-4 sm:grid-cols-2" x-data="{ result: '' }">
                                @csrf
                                <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                                <x-admin.field name="result" label="Hasil pemeriksaan" x-model="result" :options="[''=>'Pilih hasil', 'paid'=>'Dana diterima sesuai tagihan', 'failed'=>'Tutup tanpa kredit saldo']" />
                                <div x-show="result !== 'failed'">
                                    <x-admin.field name="receipt" label="ID penerimaan di riwayat Binance Pay" :required="false" x-bind:required="result === 'paid'" x-bind:disabled="result === 'failed'" autocomplete="off" minlength="6" maxlength="100" />
                                </div>
                                <div class="sm:col-span-2">
                                    <x-admin.field name="reason" label="Alasan dan hasil pencocokan" minlength="5" maxlength="200" />
                                </div>
                                <x-admin.field type="password" name="password" label="Kata sandi admin" />
                                <x-admin.field name="otp" label="Kode autentikator" autocomplete="one-time-code" inputmode="numeric" />
                                <p class="text-sm leading-6 text-slate-600">Admin lain memeriksa ulang dan memutuskan. Pengajuan ini belum mengubah saldo.</p>
                                <x-admin.button>Ajukan ke admin kedua</x-admin.button>
                            </form>
                        </details>
                    @else
                        <p class="text-slate-600">Persetujuan #{{ $bill->manual_approval_id }}</p>
                    @endif
                @else
                    <p class="rounded-xl bg-rose-50 p-3 font-semibold text-rose-900">Integritas bukti tidak dapat diverifikasi. Tahan pembayaran dan periksa catatan audit.</p>
                @endif
            </article>
        @empty
            <p class="rounded-xl bg-slate-50 p-4 text-sm">Belum ada bukti Binance Pay untuk diperiksa.</p>
        @endforelse
        {{ $bills->links() }}
    </x-admin.card>
</x-admin.layout>
