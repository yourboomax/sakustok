<x-admin.layout title="Tiket {{ $ticket->reference() }}">
    <a class="sks-secondary" href="{{ route('admin.tickets.index') }}">Semua tiket</a>
    @include('tickets.thread')
</x-admin.layout>
