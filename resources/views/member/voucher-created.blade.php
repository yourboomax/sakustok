<x-app-layout title="Voucher berhasil dibuat">
    <x-member-page heading="Voucher berhasil dibuat">
        <section class="member-card reseller-stack max-w-2xl">
            <x-tool-heading icon="ticket" :title="$transfer->reference()" />
            <p class="text-sm">Rp{{ number_format($transfer->amount, 0, ',', '.') }} untuk member #{{ $transfer->recipient_id }} · Berlaku hingga {{ $transfer->expires_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
            <p class="reseller-note">Salin sekarang. Kode hanya ditampilkan sekali. Penerima menukarkannya di menu Deposit, lalu pilih Voucher.</p>
            <x-share-code :code="$code" />
            <p class="reseller-note">Jika kode hilang sebelum ditukarkan, batalkan voucher di riwayat untuk mengembalikan saldo.</p>
            <a class="sks-primary" href="{{ route('vouchers.create') }}">Selesai</a>
        </section>
    </x-member-page>
</x-app-layout>
