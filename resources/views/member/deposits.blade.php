<x-app-layout title="Riwayat deposit">
    <x-member-page heading="Riwayat deposit" description="Semua permintaan isi saldo beserta status pembayarannya.">
        @can('active-account')
            <x-slot:actions>
                @can('reseller')<a class="sks-secondary" href="{{ route('vouchers.index') }}">Tukar voucher</a>@endcan
                <a href="{{ route('deposits.create') }}" class="sks-primary"><x-sks-icon name="wallet" size="17" />Isi saldo</a>
            </x-slot:actions>
        @endcan
        <section class="member-card">
            <x-deposit-rows :deposits="$deposits" />
            {{ $deposits->links() }}
        </section>
    </x-member-page>
</x-app-layout>
