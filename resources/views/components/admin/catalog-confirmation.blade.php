@if (\App\Services\CatalogConfirmation::valid(request()))
    <span class="inline-flex items-center gap-1 text-xs font-semibold text-teal-800"><x-sks-icon name="check" size="16" />Katalog terverifikasi</span>
@else
    <div class="min-w-0">
        <x-admin.field name="password" label="Kata sandi admin" type="password" />
        @if (auth()->user()->hasTwoFactor())<p class="mt-1 text-xs text-slate-600">Sekali untuk 15 menit pengelolaan katalog.</p>@endif
    </div>
@endif
