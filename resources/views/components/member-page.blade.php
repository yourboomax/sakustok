@props(['heading', 'description' => null])
<div class="member-page mx-auto max-w-6xl space-y-5 px-4 pt-5 sm:px-6" data-live>
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0">
            <h1 class="break-words text-2xl font-bold tracking-tight">{{ $heading }}</h1>
            @if ($description)<p class="mt-1 break-words text-sm text-slate-600">{{ $description }}</p>@endif
        </div>
        @isset($actions)<div class="member-actions flex flex-wrap gap-2">{{ $actions }}</div>@endisset
    </div>
    @if (session('notice'))
        <p role="status" class="break-words rounded-xl border border-teal-200 bg-teal-50 p-4 font-semibold text-teal-900">{{ session('notice') }}</p>
    @endif
    @if ($errors->any())
        <div role="alert" class="break-words rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900"><x-input-error :messages="$errors->all()" /></div>
    @endif
    {{ $slot }}
</div>
