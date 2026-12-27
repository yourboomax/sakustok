@props(['label', 'statuses' => [], 'categories' => null])
<form method="GET" data-live-filter class="flex flex-wrap items-end gap-3">
    <x-admin.field name="q" :label="$label" :value="request('q')" :required="false" maxlength="100" />
    @if ($statuses)
        <x-admin.field name="status" label="Status" :value="request('status')" :options="['' => 'Semua'] + $statuses" :required="false" />
    @endif
    @isset($categories)
        <x-admin.field name="category" label="Kategori" :value="request('category')" :options="['' => 'Semua'] + $categories->pluck('name', 'id')->all()" :required="false" />
    @endisset
    {{ $slot }}
    <x-live-submit />
    <a href="{{ url()->current() }}" class="px-2 py-3 text-sm font-bold text-indigo-700">Atur ulang</a>
</form>
