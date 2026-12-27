@props(['code', 'label' => 'Salin kode'])
<div class="share-code" x-data="copyField">
    <code x-ref="value">{{ $code }}</code>
    <button type="button" @click="copy" class="sks-secondary">
        <x-sks-icon name="copy" size="16" />
        <span aria-live="polite" x-text="status === 'copied' ? 'Tersalin' : (status === 'failed' ? 'Salin manual' : @js($label))">{{ $label }}</span>
    </button>
</div>
