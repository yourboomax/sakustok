<x-app-layout title="Tukar Voucher">
    <x-member-page heading="Tukar Voucher" description="Masukkan kode voucher untuk menambahkan saldo ke akun Anda.">
        <x-premium-tabs />
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="ticket" title="Voucher deposit" />
                <form method="POST" action="{{ route('vouchers.redeem') }}" class="reseller-stack grow" x-data="submitState" @submit="begin">
                    @csrf
                    <label class="reseller-field">Kode voucher
                        <input type="text" name="voucher_code" placeholder="Tempel kode dari pengirim" maxlength="64" autocomplete="off" required spellcheck="false" autocapitalize="characters">
                    </label>
                    <p class="reseller-note">Kode berlaku satu kali untuk penerima yang dipilih pengirim. Jangan berikan PIN Anda kepada siapa pun.</p>
                    <button type="submit" class="sks-primary mt-auto" :disabled="submitting">Tukar voucher</button>
                </form>
            </section>
            <aside class="member-card reseller-stack">
                <x-reseller-balance :balance="$balance" />
                <p class="reseller-note">Lihat nominal dan batas waktu penukaran voucher di riwayat. Saldo dari voucher hanya bisa dipakai untuk belanja dan tidak dapat ditarik tunai.</p>
            </aside>
        </div>
        <x-transfer-history :history="$history" title="Voucher untuk saya" :incoming="true" />
    </x-member-page>
</x-app-layout>
