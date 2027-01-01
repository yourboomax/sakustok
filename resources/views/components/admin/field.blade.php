@props(['label', 'name', 'value' => null, 'options' => null, 'type' => 'text', 'required' => true])
<label class="block min-w-0 text-sm font-semibold text-slate-800">
    {{ $label }}
    @if ($options !== null)
        <select name="{{ $name }}" @required($required) {{ $attributes->class('mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal') }}>
            @foreach ($options as $key => $text)<option value="{{ $key }}" @selected((string) $value === (string) $key)>{{ $text }}</option>@endforeach
        </select>
    @else
        <input name="{{ $name }}" type="{{ $type }}" @required($required) @if ($type !== 'password') value="{{ $value }}" @elseif (! $attributes->has('autocomplete')) autocomplete="current-password" @endif {{ $attributes->class('mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal') }}>
    @endif
</label>
