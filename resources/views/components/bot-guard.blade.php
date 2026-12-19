@props(['form'])
{{-- Kolom jebakan disembunyikan dari manusia dan pembaca layar; bot pengisi otomatis biasanya mengisinya. --}}
<div class="absolute -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
    <label>Situs web<input type="text" name="{{ \App\Services\BotGuard::HONEYPOT }}" tabindex="-1" autocomplete="off" value=""></label>
</div>
<input type="hidden" name="{{ \App\Services\BotGuard::TOKEN }}" value="{{ app(\App\Services\BotGuard::class)->token($form) }}">
@if (filled(config('security.turnstile.site_key')))
    <div class="cf-turnstile" data-sitekey="{{ config('security.turnstile.site_key') }}" data-language="id" data-theme="light"></div>
    @once
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endonce
@endif
<x-input-error :messages="$errors->get('bot')" />
