@php
    $first = array_key_first($methodGroups);
    $previous = old('method');
    $method = '';
    foreach ($methodGroups as $group => $options) {
        if (is_string($previous) && isset($options[$previous])) {
            $first = $group;
            $method = $previous;
            break;
        }
    }
@endphp
<x-app-layout title="Isi saldo">
    <x-member-page heading="Isi saldo" description="Saldo bertambah otomatis setelah pembayaran terverifikasi.">
        <x-slot:actions>
            <a href="{{ route('deposits.history') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50">Riwayat deposit</a>
        </x-slot:actions>
        <x-service-status service="Deposit" />
        <section class="rounded-2xl border border-indigo-200 bg-indigo-50 p-4 text-sm leading-6 text-indigo-950">
            <p>Biaya layanan ditampilkan di halaman pembayaran. Saldo yang diterima sesuai nominal deposit.</p>
        </section>
        <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <section id="deposit" class="member-card">
                <div class="flex flex-wrap items-baseline justify-between gap-2 border-b pb-3">
                    <h2 class="text-lg font-bold uppercase tracking-wide">Top-up saldo</h2>
                    <p class="text-sm text-slate-600">Saldo <strong class="tabular-nums text-[#0a1938]">Rp{{ number_format($balance, 0, ',', '.') }}</strong></p>
                </div>
                @if ($invoiceQuota > 0)
                    <p class="mt-3 text-sm text-slate-600" role="note">Tagihan aktif: {{ $activeInvoices }} dari {{ $invoiceQuota }}. Tagihan yang belum lunas, termasuk yang sedang ditinjau, memakai kuota sampai ditutup atau kedaluwarsa.</p>
                @endif
                @if ($quotaFull)
                    <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-950">Kuota tagihan penuh. Periksa <a href="{{ route('deposits.history') }}" class="font-semibold underline">riwayat deposit</a>. Jika pembayaran sedang ditinjau, hubungi admin dan jangan membayar ulang.</p>
                @elseif ($depositsEnabled)
                    <form method="POST" action="{{ route('deposits.store') }}" class="mt-4 space-y-4"
                          x-data="{ group: @js($first), method: @js($method), amount: @js((int) old('amount', $minimum)), sent: false, groups: @js($methodGroups) }" @submit="sent ? $event.preventDefault() : sent = true">
                        @csrf
                        <fieldset>
                            <legend class="mb-2 text-sm font-semibold">Pembayaran</legend>
                            <div class="flex flex-wrap gap-2">
                                @foreach (array_keys($methodGroups) as $group)
                                    <button type="button" @click="group = @js($group); method = ''" :aria-pressed="group === @js($group)"
                                            :class="group === @js($group) ? 'border-indigo-700 bg-indigo-50 text-indigo-900' : 'border-slate-300 text-slate-700'"
                                            class="min-h-11 rounded-xl border px-4 text-sm font-semibold hover:border-indigo-500">{{ $group }}</button>
                                @endforeach
                            </div>
                        </fieldset>
                        <label class="block text-sm font-semibold">Metode
                            <select name="method" x-model="method" required class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                                <option value="">- Pilih satu -</option>
                                <template x-for="(label, code) in groups[group]" :key="code"><option :value="code" x-text="label"></option></template>
                            </select>
                        </label>
                        <label class="block text-sm font-semibold">Nominal (rupiah)
                            <x-text-input name="amount" type="number" class="mt-2 min-h-11 w-full" :min="$minimum" max="10000000" step="1000" required x-model.number="amount" />
                        </label>
                        <div class="flex flex-wrap gap-2" aria-label="Nominal cepat">
                            @foreach ([50000, 100000, 250000, 500000, 1000000] as $quick)
                                @if ($quick >= $minimum)
                                    <button type="button" @click="amount = {{ $quick }}" :class="amount === {{ $quick }} ? 'border-teal-600 bg-teal-50 text-teal-900' : 'border-slate-300'" class="min-h-10 rounded-lg border px-3 text-sm font-semibold tabular-nums">{{ number_format(intdiv($quick, 1000), 0, ',', '.') }}rb</button>
                                @endif
                            @endforeach
                        </div>
                        <p class="text-xs text-slate-600">Minimal Rp{{ number_format($minimum, 0, ',', '.') }}, maksimal Rp10.000.000 per deposit.</p>
                        <div class="flex justify-end">
                            <x-portal-action icon="saldo" x-bind:disabled="sent || !method || amount < {{ $minimum }}">
                                <span x-text="sent ? 'Memproses…' : 'Topup'">Topup</span>
                            </x-portal-action>
                        </div>
                    </form>
                @elseif (! $methodGroups)
                    <p class="mt-3 text-sm text-slate-700">Belum ada metode pembayaran yang tersedia untuk tagihan baru. Anda tetap dapat memeriksa tagihan sebelumnya di riwayat deposit.</p>
                @endif
            </section>
            <aside class="member-card space-y-4 text-sm leading-6">
                <h2 class="text-lg font-bold">Informasi</h2>
                @if ($depositsEnabled && ! $quotaFull)
                    <div>
                        <p class="font-semibold">Langkah-langkah deposit</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5 text-slate-700">
                            <li>Pilih jenis pembayaran <strong>{{ implode(' atau ', array_keys($methodGroups)) }}</strong>.</li>
                            <li>Pilih metode pembayaran yang Anda inginkan.</li>
                            <li>Masukkan jumlah deposit.</li>
                            <li>Klik Topup, lalu selesaikan pembayaran di halaman yang muncul.</li>
                        </ul>
                    </div>
                @endif
                <div class="border-t pt-4">
                    <p class="font-semibold">Penting:</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5 text-slate-700">
                        <li>Bayar sesuai nominal dan sebelum batas waktu.</li>
                        <li>Pembayaran yang terlambat atau tidak sesuai ditinjau admin.</li>
                        <li>Hanya bayar melalui tautan resmi dari panel ini.</li>
                    </ul>
                </div>
            </aside>
        </div>
        <section class="member-card">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-bold">Deposit terakhir</h2>
                <a href="{{ route('deposits.history') }}" class="py-2 text-sm font-bold text-indigo-700 hover:underline">Lihat semua</a>
            </div>
            <x-deposit-rows :deposits="$recent" />
        </section>
    </x-member-page>
</x-app-layout>
