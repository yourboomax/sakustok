@php
    $waiting = $state === 'unpaid';
    $remaining = max(0, $bill->expired_at->timestamp - now()->timestamp);
    $labels = [
        'unpaid' => ['Menunggu pembayaran', 'Bayar satu kali sesuai total tagihan. Saldo masuk setelah pembayaran terverifikasi.'],
        'submitted' => ['Bukti sedang diperiksa', 'Bukti Binance Pay diterima. Admin akan memeriksa dana masuk. Jangan membayar ulang.'],
        'paid' => ['Deposit berhasil', 'Pembayaran telah terverifikasi. Saldo deposit sudah ditambahkan ke akun Anda.'],
        'failed' => ['Pembayaran gagal', 'Tagihan ditutup tanpa penambahan saldo. Jika dana sudah terpotong, hubungi admin sebelum mencoba lagi.'],
        'expired' => ['Tagihan kedaluwarsa', 'Waktu pembayaran sudah habis. Jika sudah membayar, hubungi admin dan jangan membayar ulang.'],
        'review' => ['Dalam tinjauan admin', 'Jangan membayar ulang. Sertakan referensi tagihan jika Anda menghubungi admin.'],
    ];
    [$title, $message] = $labels[$state] ?? $labels['review'];
@endphp
<x-app-layout title="Tagihan deposit">
    <x-member-page heading="Tagihan deposit" description="Simpan referensi ini untuk melacak pembayaran Anda.">
        <x-slot:actions>
            <a href="{{ route('deposits.history') }}" class="sks-secondary"><x-sks-icon name="history" size="17" />Riwayat deposit</a>
            @can('reseller')
                <a href="{{ route('tickets.create', ['topic' => 'deposit', 'reference' => $bill->id]) }}" class="sks-secondary"><x-sks-icon name="chat" size="17" />Bantuan</a>
            @endcan
        </x-slot:actions>
        <div class="fund-layout">
            <section class="member-card fund-entry" x-data="depositCountdown">
                <div class="fund-title">
                    <h2>{{ $title }}</h2><span class="fund-method">{{ $method }}</span>
                </div>
                @if ($waiting)
                    <div data-remaining="{{ $remaining }}" class="fund-deadline">
                        <div>
                            <p class="fund-caption">Bayar sebelum</p>
                            <time datetime="{{ $bill->expired_at->toIso8601String() }}">{{ $bill->expired_at->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y, H:i:s') }} WIB</time>
                        </div>
                        <span class="fund-timer" role="timer" x-cloak><x-sks-icon name="clock" size="17" /><span x-text="format({{ $remaining }})"></span></span>
                    </div>
                    @if ($canPay && $summary)
                        <div x-show="elapsed < {{ $remaining }}" class="fund-pay">
                            @if ($binance)
                                <x-binance-proof :payment="$binance" :bill="$bill" />
                            @elseif ($paymentCode && $kind === 'wallet')
                                @if ($bill->method === 'OVO')
                                    <p class="fund-caption">Periksa notifikasi di aplikasi OVO. Jika sudah membayar, tunggu konfirmasi.</p>
                                @elseif ($bill->method === 'SHOPEEPAY')
                                    <p class="fund-caption">Lanjutkan dari ponsel dengan aplikasi Shopee.</p>
                                @endif
                                <a class="sks-primary" target="_blank" rel="noopener noreferrer" href="{{ $paymentCode }}">Lanjut ke TriPay</a>
                            @elseif ($paymentCode && $kind === 'qr')
                                <div x-data="paymentCode" x-init="draw()" class="fund-qr">
                                    <canvas x-cloak x-ref="canvas" data-payload="{{ $paymentCode }}" x-show="ready"
                                            role="img" aria-label="QRIS untuk tagihan ini."></canvas>
                                    <button x-cloak x-show="ready" type="button" class="reseller-link min-h-11" @click="download()">Unduh QRIS</button>
                                    <p x-cloak x-show="failed" role="alert">QRIS belum dapat ditampilkan. Muat ulang halaman ini atau hubungi admin.</p>
                                    <noscript>Aktifkan JavaScript untuk menampilkan kode QRIS.</noscript>
                                </div>
                            @elseif ($paymentCode)
                                <div x-data="paymentCode" class="fund-va">
                                    <label for="fund-account">{{ $kind === 'store' ? 'Kode bayar '.$method : $method }}</label>
                                    <div class="flex min-w-0 gap-2">
                                        <input x-ref="account" readonly id="fund-account" value="{{ $paymentCode }}" class="min-w-0 flex-1 rounded-xl border-slate-300 font-mono text-base">
                                        <button x-cloak class="sks-secondary" type="button" @click="copy()" x-text="copied ? 'Disalin' : 'Salin'">Salin</button>
                                    </div>
                                    <p x-cloak x-show="failed" role="status">Nomor sudah dipilih. Gunakan menu salin pada perangkat Anda.</p>
                                </div>
                            @else
                                <p class="reseller-note">Kode pembayaran belum tersedia. Jangan membayar ulang. Hubungi admin dengan referensi tagihan ini.</p>
                            @endif
                            @unless ($binance)
                                @if (isset($summary['cashier']))
                                    <p class="fund-caption">Tunjukkan kode bayar di kasir. Total tunai sudah termasuk biaya kasir Rp{{ number_format($summary['cashier'], 0, ',', '.') }}.</p>
                                @else
                                    <p class="fund-caption">Total bayar</p>
                                @endif
                            <strong class="fund-figure">Rp{{ number_format($summary['cash_total'] ?? $summary['total'], 0, ',', '.') }}</strong>
                            <p class="fund-caption">Cocokkan nama penerima dan nominal sebelum membayar. @if ($summary['unique']) Sertakan kode unik Rp{{ $summary['unique'] }}. @endif</p>
                            @endunless
                            @if ($paymentCode)
                                <p class="fund-caption">Halaman akan diperbarui setelah pembayaran terverifikasi.</p>
                            @endif
                        </div>
                        <p x-cloak x-show="elapsed >= {{ $remaining }}" class="reseller-note">Waktu bayar habis. Jangan lanjutkan pembayaran.</p>
                    @else
                        <p class="reseller-note">Petunjuk pembayaran tidak tersedia. Periksa riwayat atau hubungi admin sebelum membuat tagihan lain.</p>
                    @endif
                    <p class="fund-caption">{{ $message }}</p>
                    <x-deposit-watch :ids="[$bill->id]" />
                @else
                    <div class="fund-end {{ $state === 'paid' ? 'fund-success' : '' }}">
                        <div class="fund-emblem"><x-sks-icon :name="$state === 'paid' ? 'check' : 'clock'" size="34" /></div>
                        @if ($state === 'paid')
                            <span class="fund-caption">Saldo ditambahkan</span>
                            <strong class="fund-figure">+Rp{{ number_format($bill->amount, 0, ',', '.') }}</strong>
                        @endif
                        <p class="fund-caption">{{ $message }}</p>
                        @if ($state === 'paid' && $bill->paid_at)
                            <time class="fund-caption" datetime="{{ $bill->paid_at->toIso8601String() }}">{{ $bill->paid_at->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y, H:i:s') }} WIB</time>
                        @endif
                    </div>
                    <div class="fund-title"><h2>Saldo saat ini</h2><strong class="fund-balance">Rp{{ number_format($balance, 0, ',', '.') }}</strong></div>
                    @if ($state === 'submitted')
                        <x-deposit-watch :ids="[$bill->id]" :submitted="[$bill->id]" />
                    @endif
                    <div class="flex flex-wrap gap-3">
                        <a class="sks-secondary grow" href="{{ route('mutations.index', ['type' => 'deposit']) }}">Lihat mutasi</a>
                        @can('active-account')
                            @if ($state === 'paid')
                                <a class="sks-primary grow" href="{{ route('orders.create') }}">Beli produk</a>
                            @elseif (in_array($state, ['expired', 'failed'], true))
                                <a class="sks-primary grow" href="{{ route('deposits.create') }}">Deposit baru</a>
                            @endif
                        @endcan
                    </div>
                @endif
            </section>
            <section class="member-card fund-review">
                <div class="fund-title"><h2>Rincian deposit</h2><x-member-status :value="$state" /></div>
                <div>
                    <p class="fund-caption">Referensi tagihan</p>
                    <p class="break-all font-mono text-sm font-semibold">{{ $bill->merchant_ref }}</p>
                </div>
                @if ($summary)
                    <x-deposit-summary :summary="$summary" />
                    @if ($summary['unique'])
                        <p class="fund-caption">Kode unik membedakan tagihan dan tidak menambah saldo.</p>
                    @endif
                @else
                    <p class="reseller-note">Rincian perlu ditinjau admin.</p>
                @endif
                <x-deposit-terms />
            </section>
        </div>
    </x-member-page>
</x-app-layout>
