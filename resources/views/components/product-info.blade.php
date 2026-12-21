@props(['product'])
@if (filled(data_get($product, 'description')))
    <span class="mt-1 block whitespace-pre-line break-words text-sm text-slate-700">{{ data_get($product, 'description') }}</span>
@endif
@if (filled(data_get($product, 'process_estimate')))
    <span class="mt-1 block text-xs font-semibold text-teal-800">Estimasi proses {{ data_get($product, 'process_estimate') }} menit</span>
@endif
@if (filled(data_get($product, 'notes')))
    <span class="mt-1 block whitespace-pre-line break-words text-sm text-slate-700"><strong>Catatan</strong> {{ data_get($product, 'notes') }}</span>
@endif
