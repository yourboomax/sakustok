@props(['panel', 'heading', 'lead', 'title' => null, 'description' => null, 'canonical' => null])
@if ($panel)
    <x-app-layout :title="$heading">
        <x-member-page :$heading :description="$lead">
            <x-slot:actions>{{ $actions ?? '' }}</x-slot:actions>
            <div class="member-card min-w-0 space-y-6 break-words [&_h2]:font-bold [&_h3]:font-semibold">
                {{ $slot }}
            </div>
        </x-member-page>
    </x-app-layout>
@else
    <x-public-layout :$title :$description :$canonical :$heading :$lead>
        <x-slot:actions>{{ $actions ?? '' }}</x-slot:actions>
        <main>{{ $slot }}</main>
    </x-public-layout>
@endif
