@props(['kind', 'form' => null])
<label class="variant-kind">Jenis paket
    <select class="select-control" name="jenis_paket" @if ($form) form="{{ $form }}" @endif>
        <option value="">Semua jenis</option>
        @foreach (\App\Services\VariantFilter::KINDS as $value => $label)
            <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
        @endforeach
    </select>
</label>
