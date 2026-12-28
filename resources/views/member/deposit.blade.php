@php
    $methods = collect($methodGroups)->collapse()->all();
    $previous = old('method');
    $selected = is_string($previous) && isset($methods[$previous]) ? $previous : array_key_first($methods);
    $value = is_scalar(old('amount')) && preg_match('/^[1-9]\d{0,7}$/D', (string) old('amount')) ? (string) old('amount') : '';
@endphp
<x-app-layout title="Isi saldo">
    <x-member-page heading="Isi saldo" :description="isset($tripayEntry) ? null : 'Pilih metode dan nominal untuk melihat total bayar serta saldo yang akan masuk.'">
        <x-slot:actions>
            @can('reseller')<a href="{{ route('vouchers.index') }}" class="sks-secondary"><x-sks-icon name="ticket" size="17" />Tukar voucher</a>@endcan
            <a href="{{ route('deposits.history') }}" class="sks-secondary"><x-sks-icon name="history" size="17" />Riwayat deposit</a>
        </x-slot:actions>
        @if (isset($tripayEntry))
            <div class="fund-layout" x-data="{ choice: null }" @tripay-choice="choice = $event.detail">
                <section id="deposit" class="member-card fund-entry">
                    <div class="fund-title">
                        <h2>Deposit TriPay</h2>
                        <span class="fund-balance"><x-sks-icon name="wallet" size="17" /><span class="sr-only">Saldo saat ini</span>Rp{{ number_format($balance, 0, ',', '.') }}</span>
                    </div>
                    <x-tripay-notice />
                    @if ($tripayEntry['active'])
                        <p class="fund-caption">Anda masih memiliki tagihan aktif. Buka tagihan untuk melihat rincian dan status pembayaran.</p>
                        <a class="sks-primary w-full" href="{{ route('tripay.sandbox.show', $tripayEntry['active']) }}">Lihat tagihan</a>
                    @else
                        <x-tripay-amounts :amounts="$tripayEntry['amounts']" :channels="$tripayEntry['channels']" />
                    @endif
                </section>
                <section class="member-card fund-review">
                    <div class="fund-title"><h2>Rincian deposit</h2></div>
                    <dl class="fund-lines">
                        <div><dt>Penyedia</dt><dd>TriPay</dd></div>
                        @if ($tripayEntry['channels'])
                            <div x-cloak x-show="choice"><dt>Metode</dt><dd x-text="choice?.label"></dd></div>
                            <div x-cloak x-show="choice" class="fund-total"><dt>Nominal deposit</dt><dd x-text="'Rp' + choice?.nominal.toLocaleString('id-ID')"></dd></div>
                        @endif
                    </dl>
                    @unless ($tripayEntry['active'])
                        <p class="fund-caption">Biaya kanal dan total bayar ditampilkan sebelum Anda membuat tagihan.</p>
                    @endunless
                    <a class="reseller-link" href="{{ route('member.guide', 'ketentuan') }}#deposit">Ketentuan deposit</a>
                </section>
            </div>
        @elseif ($depositsEnabled && ! $quotaFull)
            <form method="POST" action="{{ route('deposits.store') }}" class="fund-layout"
                  @if ($channelLimits) data-merchant-channels @endif
                  x-data="depositForm(@js(route('deposits.preview')), {{ (int) $minimum }}, @js($selected), @js($value), @js($channelLimits))"
                  @submit="submit($event)" @pageshow.window="if ($event.persisted) { sent = false; refresh(0) }">
                @csrf
                <section id="deposit" class="member-card fund-entry">
                    <div class="fund-title">
                        <h2>Top-up saldo</h2>
                        <span class="fund-balance"><x-sks-icon name="wallet" size="17" /><span class="sr-only">Saldo saat ini</span>Rp{{ number_format($balance, 0, ',', '.') }}</span>
                    </div>
                    @if ($channelLimits)
                        <x-deposit-channels :groups="$methodGroups" :held="$heldChannels" :selected="$selected" />
                    @else
                        <fieldset x-cloak>
                            <legend class="fund-label">Pembayaran</legend>
                            <div @class(['fund-methods','fund-methods-trio' => count($methodGroups) === 3])>
                                @foreach ($methodGroups as $group => $options)
                                    <button type="button" :aria-pressed="@js(array_keys($options)).includes(method)"
                                            @click="if (!@js(array_keys($options)).includes(method)) method = @js(array_key_first($options))">
                                        @if ($group === 'Binance Pay')
                                            <x-binance-symbol />
                                        @else
                                            <x-sks-icon :name="$group === 'QRIS' ? 'qr' : 'bank'" size="21" />
                                        @endif
                                        {{ $group }}
                                        <x-sks-icon class="fund-picked" name="check" size="16" />
                                    </button>
                                @endforeach
                            </div>
                        </fieldset>
                        <label class="fund-label">Metode pembayaran
                            <select name="method" x-model="method" required>
                                @foreach ($methods as $code => $label)
                                    <option value="{{ $code }}" @selected($code === $selected)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    @isset($methodGroups['Dompet digital'])
                        <div class="fund-caption" x-cloak x-show="kind === 'wallet'">
                            <p x-show="method === 'OVO'">Pastikan nomor WhatsApp di profil terhubung ke OVO. Periksa notifikasi pembayaran di aplikasi OVO.</p>
                            <p x-show="method === 'SHOPEEPAY'">Buka tagihan dari ponsel yang terpasang aplikasi Shopee.</p>
                            <p x-show="method === 'DANA'">Lanjutkan dari tagihan ke halaman resmi TriPay untuk membayar dengan DANA.</p>
                        </div>
                    @endisset
                    @isset($methodGroups['Gerai'])
                        <p class="fund-caption" x-cloak x-show="kind === 'store'">Tunjukkan kode bayar di kasir gerai yang dipilih. Biaya kasir Rp3.000 sudah termasuk dalam total tunai di rincian.</p>
                    @endisset
                    <div>
                        <label class="fund-label" for="fund-amount">Jumlah deposit</label>
                        <div class="fund-amount"><span aria-hidden="true">Rp</span>
                            <input id="fund-amount" type="text" name="amount" inputmode="numeric" pattern="[1-9][0-9]{0,7}"
                                   @paste="pasteAmount($event)" value="{{ $value }}" placeholder="Masukkan nominal" autocomplete="off"
                                   aria-describedby="fund-limits" x-model="amount" required>
                        </div>
                        <div class="fund-quick" aria-label="Nominal cepat" x-cloak>
                            @foreach ([50000, 100000, 250000, 500000, 1000000] as $quick)
                                @if ($quick >= $minimum)
                                    <button type="button" x-show="{{ $quick }} >= lowest && {{ $quick }} <= highest" @click="amount = '{{ $quick }}'" :aria-pressed="amount === '{{ $quick }}'">{{ $quick === 1000000 ? '1 jt' : intdiv($quick, 1000).' rb' }}</button>
                                @endif
                            @endforeach
                        </div>
                        <p class="fund-caption mt-2" id="fund-limits" :class="{ 'text-rose-800': amount && !valid }">
                            Minimal <span x-text="'Rp' + lowest.toLocaleString('id-ID')">Rp{{ number_format($minimum, 0, ',', '.') }}</span>. Maksimal <span x-text="'Rp' + highest.toLocaleString('id-ID')">Rp10.000.000</span> sebelum biaya kanal. Total tagihan maksimal Rp10.000.000.
                        </p>
                        @isset($methods['BINANCE'])
                            <p class="fund-caption mt-2" x-show="method === 'BINANCE'">Masukkan nominal rupiah. Kami akan menampilkan jumlah USDT dan kurs yang berlaku. Admin memeriksa bukti sebelum menambahkan saldo.</p>
                        @endisset
                    </div>
                    <div class="fund-at-glance" x-cloak x-show="summary">
                        <div>Total bayar <strong x-text="money(summary?.cashier ? 'cash_total' : 'total')"></strong></div>
                        <div>Saldo masuk <strong x-text="money('credit')"></strong></div>
                    </div>
                    <div class="fund-information">
                        <p class="fund-caption">
                            @if (\App\Services\TradingMode::current() === 'mock')
                                <strong>Mode pengembangan.</strong>
                            @else
                                <strong x-show="method !== 'BINANCE'">{{ app(\App\Services\ServiceReadiness::class)->message('Deposit') }}</strong>
                                @isset($methods['BINANCE'])
                                    <strong x-cloak x-show="method === 'BINANCE'">Verifikasi manual.</strong>
                                @endisset
                            @endif
                            @if ($invoiceQuota > 0)
                                Tagihan aktif: {{ $activeInvoices }} dari {{ $invoiceQuota }}.
                            @endif
                        </p>
                        <details>
                            <summary>Panduan pembayaran <x-sks-icon name="down" size="16" /></summary>
                            @if (isset($methodGroups['QRIS']))
                                <p x-show="method.startsWith('QRIS')">Buka aplikasi pembayaran, pindai QRIS pada tagihan, lalu cocokkan nama penerima dan jumlahnya.</p>
                            @endif
                            @if (isset($methodGroups['Virtual Account']))
                                <p x-show="method.endsWith('VA')">Pilih Virtual Account di aplikasi bank Anda. Gunakan nomor dan jumlah pada tagihan.</p>
                            @endif
                            @isset($methods['BINANCE'])
                                <p x-show="method === 'BINANCE'">Gunakan Binance Pay. Cocokkan nama dan Pay ID, kirim jumlah USDT sesuai tagihan lalu salin Order ID atau TxID dari riwayat pembayaran. Jangan mengirim lewat jaringan blockchain.</p>
                            @endisset
                            <p>Bayar hanya lewat tagihan resmi sebelum batas waktu. Jika status belum berubah, periksa riwayat atau hubungi admin. Jangan membayar dua kali.</p>
                        </details>
                    </div>
                </section>
                <section class="member-card fund-review" id="rincian-deposit">
                    <div class="fund-title">
                        <h2>Rincian deposit</h2>
                        <span class="fund-method" x-text="(@js($methods))[method] || ''"></span>
                    </div>
                    <x-deposit-summary />
                    <div class="fund-caption" role="status">
                        <p x-show="!loading && !summary && !error">Isi nominal untuk memeriksa biaya. Tagihan belum dibuat.</p>
                        <p x-cloak x-show="loading">Memeriksa biaya…</p>
                        <p x-cloak x-show="summary" x-text="summary ? 'Rincian berlaku sampai ' + summary.until + '.' : ''"></p>
                        <p x-cloak x-show="summary?.unique > 0">Bayar tepat sampai tiga digit terakhir. Kode unik tidak masuk ke saldo.</p>
                        <p x-cloak x-show="error" x-text="error" class="font-semibold text-rose-800"></p>
                    </div>
                    <input type="hidden" name="quote" :value="summary?.quote || ''">
                    <x-deposit-terms confirm live />
                    <button type="submit" class="sks-primary mt-auto w-full" :disabled="sent || loading || !valid || !!error || (!!summary && !accepted)" x-show="!error">
                        <img src="{{ asset('images/sakustok/services/tombol/ikon-saldo.svg') }}" width="19" height="19" alt="">
                        <span x-text="sent ? 'Memproses…' : (summary ? paymentAction : 'Periksa rincian')">Periksa rincian</span>
                    </button>
                    <button type="button" class="sks-secondary mt-auto w-full" x-cloak x-show="error" @click="refresh(0)">Periksa lagi</button>
                </section>
            </form>
        @else
            <div class="fund-layout">
                <section id="deposit" class="member-card fund-entry">
                    <div class="fund-title"><h2>Top-up saldo</h2><span class="fund-balance">Rp{{ number_format($balance, 0, ',', '.') }}</span></div>
                    @if ($quotaFull)
                        <p class="fund-caption">Tagihan aktif: {{ $activeInvoices }} dari {{ $invoiceQuota }}. Tagihan aktif, termasuk yang sedang ditinjau, memakai kuota sampai dibayar, kedaluwarsa atau ditutup. Jika bukti manual sudah terkirim, kuota tetap terpakai sampai admin menyelesaikan pemeriksaan.</p>
                        <p class="reseller-note">Kuota tagihan penuh. Periksa <a href="{{ route('deposits.history') }}" class="reseller-link">riwayat deposit</a>. Jika pembayaran sedang ditinjau, hubungi admin dan jangan membayar ulang.</p>
                    @else
                        <x-service-status service="Deposit" />
                        @if ($heldChannels)
                            <x-deposit-channels :groups="[]" :held="$heldChannels" :selected="null" />
                        @endif
                        @if ($channelsUnavailable)
                            <p class="fund-caption">Kanal pembayaran belum dapat dimuat. <a class="reseller-link" href="{{ route('deposits.create') }}">Muat ulang</a></p>
                        @elseif (! $methodGroups)
                            <p class="fund-caption">Belum ada metode pembayaran yang tersedia untuk tagihan baru. Anda tetap dapat memeriksa tagihan sebelumnya di riwayat deposit.</p>
                        @endif
                    @endif
                </section>
                <section class="member-card fund-review">
                    <div class="fund-title"><h2>Ketentuan deposit</h2></div>
                    <p class="text-sm leading-6 text-slate-700">Periksa total bayar dan saldo masuk sebelum menyetujui tagihan. Jika sudah membayar, tunggu verifikasi sebelum mencoba lagi.</p>
                    <x-deposit-terms />
                </section>
            </div>
        @endif
        <section class="member-card">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-bold">Deposit terakhir</h2>
                <a href="{{ route('deposits.history') }}" class="py-2 text-sm font-bold text-indigo-700 hover:underline">Lihat semua</a>
            </div>
            <x-deposit-rows :deposits="$recent" />
        </section>
        <x-support-whatsapp class="mt-4" />
    </x-member-page>
</x-app-layout>
