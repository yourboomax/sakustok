@php
    $voucher = $kind === 'voucher';
    $route = $voucher ? 'vouchers.create' : 'transfers.index';
    $title = $voucher ? 'Periksa voucher' : 'Periksa transfer';
@endphp
<x-app-layout :title="$title">
    <x-member-page :heading="$title" description="Cocokkan toko dan nominal. Konfirmasi ini berlaku 10 menit.">
        <x-premium-tabs :active="$route" />
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading :icon="$voucher ? 'ticket' : 'transfer'" title="Ringkasan" />
                <dl class="reseller-summary">
                    <div><dt>Penerima</dt><dd>{{ $label }}</dd></div>
                    <div><dt>Nominal</dt><dd>Rp{{ number_format($amount, 0, ',', '.') }}</dd></div>
                    <div><dt>Biaya</dt><dd>Rp0</dd></div>
                    <div><dt>Saldo sekarang</dt><dd>Rp{{ number_format($balance, 0, ',', '.') }}</dd></div>
                    @if ($amount <= $balance)
                        <div><dt>Sisa saldo</dt><dd>Rp{{ number_format($balance - $amount, 0, ',', '.') }}</dd></div>
                    @endif
                </dl>
                <a class="reseller-link" href="{{ route($route) }}">Ubah pengiriman</a>
            </section>
            <section class="member-card reseller-stack">
                <x-tool-heading icon="shield" title="Konfirmasi" />
                @if ($amount > $balance)
                    <p role="alert" class="text-sm text-rose-800">Saldo kurang Rp{{ number_format($amount - $balance, 0, ',', '.') }}. Kurangi nominal atau isi saldo Anda.</p>
                    <a class="sks-primary mt-auto" href="{{ route('deposits.create') }}">Isi saldo</a>
                @else
                    <p class="reseller-note">{{ $voucher ? 'Saldo ditahan sampai kode ditukarkan, dibatalkan, atau kedaluwarsa dalam 24 jam.' : 'Saldo langsung berpindah. Transfer yang sudah berhasil tidak dapat dibatalkan.' }}</p>
                    <form method="POST" action="{{ route('transfers.confirm') }}" class="reseller-stack grow" x-data="submitState" @submit="begin">
                        @csrf
                        <input type="hidden" name="review" value="{{ $review }}">
                        <x-security-code-input />
                        @if (auth()->user()->hasTwoFactor())<x-security-code-input name="otp" label="Kode aplikasi autentikator" />@endif
                        <button class="sks-primary mt-auto" type="submit" :disabled="submitting">{{ $voucher ? 'Buat voucher' : 'Kirim' }} Rp{{ number_format($amount, 0, ',', '.') }}</button>
                    </form>
                @endif
            </section>
        </div>
    </x-member-page>
</x-app-layout>
