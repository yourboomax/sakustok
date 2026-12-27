<x-app-layout title="Tiket bantuan">
    <x-member-page heading="Tiket bantuan" description="Pantau kendala pesanan, deposit, dan permintaan layanan Anda.">
        <x-slot:actions>
            <a class="sks-primary" href="{{ route('tickets.create') }}"><x-sks-icon name="plus" size="17" />Buat tiket</a>
        </x-slot:actions>
        @include('tickets.list')
    </x-member-page>
</x-app-layout>
