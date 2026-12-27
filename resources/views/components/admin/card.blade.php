@props(['title' => null])
<section {{ $attributes->class(['member-card min-w-0 space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-6']) }}>
    @if ($title)<h2 class="break-words text-lg font-bold">{{ $title }}</h2>@endif
    {{ $slot }}
</section>
