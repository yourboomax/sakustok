<nav class="account-tabs" aria-label="Pengaturan profil">
    <a href="{{ route('profile.edit') }}" @if (request()->routeIs('profile.edit')) aria-current="page" @endif>Detail Profil</a>
    @can('active-account')<a href="{{ route('profile.edit') }}#identitas">{{ auth()->user()->role === 'member' ? 'Ganti Nama & Toko' : 'Edit Profil' }}</a>@endcan
    <a href="{{ route('profile.edit') }}#sandi">Ganti Password</a>
    @can('reseller')<a href="{{ route('pin.edit') }}" @if (request()->routeIs('pin.*')) aria-current="page" @endif>Ganti PIN Keamanan</a>@endcan
    @can('manage-two-factor')
        <a href="{{ route('two-factor.show') }}" @if (request()->routeIs('two-factor.*')) aria-current="page" @endif>Keamanan 2FA</a>
    @endcan
    @if (auth()->user()->role !== 'admin' && auth()->user()->hasVerifiedEmail())
        <a class="account-api" href="{{ route('credentials.index') }}" @if (request()->routeIs('credentials.*')) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 13a6 6 0 1 0-2-2L3 19v3h4v-3h3v-3h1z"/><circle cx="17" cy="7" r="1"/></svg>
            Pengaturan API
        </a>
    @endif
</nav>
