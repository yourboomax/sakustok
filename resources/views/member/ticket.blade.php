<x-app-layout title="Tiket bantuan">
    <x-member-page heading="Tiket {{ $ticket->reference() }}">
        <x-slot:actions><a href="{{ route('tickets.index') }}" class="sks-secondary">Semua tiket</a></x-slot:actions>
        @include('tickets.thread')
    </x-member-page>
</x-app-layout>
