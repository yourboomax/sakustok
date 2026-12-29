@props(['brands', 'value' => null, 'label' => 'Merek'])
@php
    $choice = is_string(old('brand', $value)) ? old('brand', $value) : '';
    $custom = empty($brands) || ($choice !== '' && !in_array($choice, $brands, true));
@endphp
<div class="min-w-0" x-data="{ custom: @js($custom) }">
    <div class="flex items-baseline justify-between gap-1 text-sm font-semibold text-slate-800">
        <label :for="custom ? 'brand-custom' : 'product-brand'">{{ $label }}</label>
        @if ($brands)
            <button type="button" class="py-1 text-xs font-semibold text-indigo-700" @click="custom = !custom" x-text="custom ? 'Pilih dari daftar' : '+ Merek baru'">{{ $custom ? 'Pilih dari daftar' : '+ Merek baru' }}</button>
        @endif
    </div>
    @if ($brands)
        <select id="product-brand" name="brand" class="mt-1 block w-full" x-show="!custom" :disabled="custom" @disabled($custom) required>
            <option value="">Pilih merek</option>
            @foreach ($brands as $name)<option value="{{ $name }}" @selected($choice === $name)>{{ $name }}</option>@endforeach
        </select>
    @endif
    <template x-if="custom">
        <input id="brand-custom" type="text" name="brand" value="{{ $custom ? $choice : '' }}" maxlength="100" placeholder="Nama merek baru" aria-label="Nama merek baru" required class="mt-1 block w-full">
    </template>
</div>
