<x-app-layout title="Riwayat deposit">
    <x-member-page heading="Riwayat deposit" description="Semua permintaan isi saldo beserta status pembayarannya.">
        @can('active-account')
            <x-slot:actions>
                <x-portal-action :href="route('deposits.create')" icon="saldo">Isi saldo</x-portal-action>
            </x-slot:actions>
        @endcan
        <section class="member-card">
            <x-deposit-rows :deposits="$deposits" />
            {{ $deposits->links() }}
        </section>
    </x-member-page>
</x-app-layout>
