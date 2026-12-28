@props(['company' => null, 'footer' => false])
@if ($support = app(\App\Services\CompanyService::class)->supportWhatsapp($company))
    <a href="{{ $support['url'] }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer"
       {{ $attributes->class(['inline-flex min-h-11 max-w-full items-center gap-3 rounded-xl text-left text-sm leading-5 focus-visible:outline-offset-4',
           'mt-4 text-emerald-200 hover:text-white' => $footer,
           'border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-emerald-900 hover:bg-emerald-100' => ! $footer]) }}>
        <x-sks-icon name="chat" size="22" />
        <span><strong class="block">WhatsApp Support</strong><span class="block tabular-nums">{{ $support['number'] }}</span></span>
    </a>
@endif
