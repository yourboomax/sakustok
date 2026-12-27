@php($member = auth()->user())
<x-app-layout title="PIN keamanan">
    <x-member-page heading="PIN keamanan" description="Lindungi pengiriman saldo dan pembuatan voucher dengan PIN enam angka.">
        <x-profile-tabs />
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="shield" :title="$member->security_pin_hash ? 'Ganti PIN keamanan' : 'Buat PIN keamanan'" />
                <form method="POST" action="{{ route('pin.save') }}" class="reseller-stack">
                    @csrf
                    @method('PUT')
                    <label class="reseller-field">Kata sandi akun
                        <input name="current_password" type="password" autocomplete="current-password" required>
                    </label>
                    @if ($member->security_pin_hash)<x-security-code-input name="current_pin" label="PIN saat ini" />@endif
                    <div class="reseller-pair">
                        <x-security-code-input label="PIN baru" />
                        <x-security-code-input name="pin_confirmation" label="Ulangi PIN baru" />
                    </div>
                    @if ($member->hasTwoFactor())<x-security-code-input name="otp" label="Kode aplikasi autentikator" />@endif
                    <button class="sks-primary" type="submit">Simpan PIN</button>
                </form>
            </section>
            <aside class="member-card reseller-stack">
                <x-tool-heading icon="key" title="Keamanan akun" />
                <p class="reseller-note">Hindari tanggal lahir, angka berurutan, dan angka berulang. Simpan PIN sendiri. Tim SakuStok tidak akan meminta PIN Anda.</p>
                <p class="reseller-note">Saat 2FA aktif, masukkan juga kode dari aplikasi autentikator untuk menyimpan PIN dan mengirim saldo.</p>
                <a class="sks-secondary mt-auto" href="{{ route('two-factor.show') }}">{{ $member->hasTwoFactor() ? 'Kelola 2FA' : 'Aktifkan 2FA' }}</a>
            </aside>
        </div>
    </x-member-page>
</x-app-layout>
