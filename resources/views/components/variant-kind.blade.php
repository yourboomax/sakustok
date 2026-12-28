@props(['kinds', 'kind', 'form' => null])
<label class="variant-kind">Jenis paket
    <select class="select-control" name="jenis_paket" @if ($form) form="{{ $form }}" @endif>
        <option value="">Semua jenis</option>
        @foreach (array_intersect_key(\App\Services\VariantFilter::KINDS, array_flip($kinds)) as $value => $label)
            <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
        @endforeach
    </select>
</label>
