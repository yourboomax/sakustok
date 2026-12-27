@php
    $member = auth()->user();
    $voucher = $kind === 'voucher';
    $title = $voucher ? 'Buat Voucher' : 'Transfer Saldo';
    $route = $voucher ? 'vouchers.create' : 'transfers.index';
@endphp
<x-app-layout :title="$title">
    <x-member-page :heading="$title" :description="$voucher ? 'Buat satu kode deposit untuk satu downline. Kode berlaku 24 jam.' : 'Kirim saldo deposit langsung ke akun downline yang terhubung.'">
        <x-premium-tabs />
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading :icon="$voucher ? 'ticket' : 'transfer'" :title="$voucher ? 'Detail voucher' : 'Detail transfer'" />
                @if (! $member->hasPremium())
                    <x-premium-access />
                @elseif (! $enabled)
                    <p class="reseller-note">Pengiriman saldo baru belum dibuka. Anda tetap bisa melihat riwayat dan mengelola voucher yang sudah dibuat.</p>
                    <a class="sks-secondary mt-auto" href="{{ route('network.index') }}">Kelola downline</a>
                @elseif (! $member->security_pin_hash)
                    <p class="reseller-note">Buat PIN keamanan untuk mengonfirmasi pengiriman saldo. Anda hanya perlu mengatur PIN satu kali.</p>
                    <a class="sks-primary mt-auto" href="{{ route('pin.edit') }}">Buat PIN keamanan</a>
                @elseif ($recipients->isEmpty() && ! request()->filled('q'))
                    <p class="reseller-note">Belum ada penerima aktif. Bagikan kode undangan Anda ke toko yang dituju dan tunggu sampai mereka menerima undangan.</p>
                    <a href="{{ route('network.index') }}" class="sks-primary mt-auto">Undang downline</a>
                @else
                    @if ($recipients->count() > 30 || request()->filled('q'))
                        <form class="reseller-inline" method="GET" action="{{ route($route) }}">
                            <label class="reseller-field"><span class="sr-only">Cari downline</span><input type="search" name="q" value="{{ request('q') }}" placeholder="Nama toko atau ID" maxlength="60"></label>
                            <button type="submit" class="sks-secondary">Cari</button>
                            @if (request()->filled('q'))<a class="reseller-link" href="{{ route($route) }}">Reset</a>@endif
                        </form>
                        <p class="reseller-note">{{ $recipients->isEmpty() ? 'Penerima tidak ditemukan.' : 'Menampilkan hingga 30 toko. Cari berdasarkan ID untuk hasil yang tepat.' }}</p>
                    @endif
                    @if ($recipients->isNotEmpty())
                        <form method="POST" action="{{ route('transfers.review') }}" class="reseller-stack grow">
                            @csrf
                            <input type="hidden" name="kind" value="{{ $kind }}">
                            <input type="hidden" name="request_id" value="{{ $requestId }}">
                            <label class="reseller-field">Penerima
                                <select name="recipient_id" required>
                                    <option value="">Pilih downline</option>
                                    @foreach ($recipients->take(30) as $recipient)
                                        <option value="{{ $recipient->id }}" @selected((int) old('recipient_id', request('penerima')) === $recipient->id)>{{ \App\Services\MemberNetwork::label($recipient) }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div x-data="resellerAmount(@js(is_scalar(old('amount')) ? (string) old('amount') : ''))" class="reseller-stack">
                                <div class="reseller-field">
                                    <div class="reseller-bar">
                                        <label for="nominal">Nominal</label>
                                        <output class="text-indigo-800 tabular-nums" aria-live="polite" x-text="preview" for="nominal"></output>
                                    </div>
                                    <span class="reseller-money"><span>Rp</span>
                                        <input type="text" id="nominal" name="amount" placeholder="0" inputmode="numeric" maxlength="12" pattern="[1-9][0-9]{0,11}" required x-model="nominal">
                                    </span>
                                </div>
                                <div class="reseller-nominals">
                                    @foreach ([25000,50000,100000,200000] as $amount)
                                        <button type="button" @click="nominal = '{{ $amount }}'" :aria-pressed="nominal === '{{ $amount }}'">{{ number_format($amount, 0, ',', '.') }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <button type="submit" class="sks-primary mt-auto">{{ $voucher ? 'Periksa voucher' : 'Periksa transfer' }}</button>
                        </form>
                    @endif
                @endif
            </section>
            <aside class="member-card reseller-stack">
                <x-reseller-balance :balance="$balance" />
                <div>
                    <h2 class="text-base">{{ $voucher ? 'Satu kode, satu penerima' : 'Sebelum mengirim' }}</h2>
                    <p class="reseller-note mt-2">{{ $voucher ? 'Saldo ditahan saat voucher dibuat. Salin kode yang tampil sekali dan berikan hanya ke penerima. Voucher yang dibatalkan atau kedaluwarsa mengembalikan saldo ke akun Anda.' : 'Periksa nama toko, ID, dan nominal pada langkah berikutnya. Transfer yang berhasil langsung masuk ke saldo penerima dan tidak dapat dibatalkan.' }}</p>
                </div>
                <a class="reseller-link mt-auto" href="{{ route('network.index') }}">Kelola downline</a>
            </aside>
        </div>
        <x-transfer-history :history="$history" :title="$voucher ? 'Voucher yang dibuat' : 'Riwayat transfer'" />
    </x-member-page>
</x-app-layout>
