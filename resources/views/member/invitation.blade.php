<x-app-layout title="Periksa undangan">
    <x-member-page heading="Periksa undangan">
        <section class="member-card reseller-stack max-w-xl">
            <x-tool-heading icon="people" title="Toko pengundang" />
            <strong>{{ \App\Services\MemberNetwork::label($sponsor) }}</strong>
            <p class="reseller-note">Toko ini dapat melihat nama toko, ID member, status keanggotaan, dan tanggal Anda bergabung. Saldo, data pelanggan, dan kunci API Anda tetap privat.</p>
            <form class="reseller-stack" method="POST" action="{{ route('network.join') }}">
                @csrf
                <input type="hidden" name="partner_code" value="{{ $code }}">
                <input type="hidden" name="sponsor_id" value="{{ $sponsor->id }}">
                <label class="reseller-check"><input type="checkbox" name="consent" value="1" required> Saya setuju menjadi downline toko ini.</label>
                <div class="reseller-choices">
                    <a class="sks-secondary" href="{{ route('network.index') }}">Batal</a>
                    <button class="sks-primary">Terima undangan</button>
                </div>
            </form>
        </section>
    </x-member-page>
</x-app-layout>
