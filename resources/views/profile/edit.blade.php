<x-app-layout panel title="Profil saya">
    <div class="mx-auto max-w-6xl space-y-5 px-4 pb-12 pt-5 sm:px-6">
        <header class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-5 shadow-lg shadow-indigo-950/10 sm:p-8">
            <div class="min-w-0">
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Profil saya</h1>
                <p class="mt-2 break-words text-indigo-50">{{ $user->email }}</p>
            </div>
            <span @class([
                'rounded-xl px-4 py-2 text-sm font-semibold',
                'bg-teal-100 text-teal-950' => $user->hasVerifiedEmail(),
                'bg-amber-100 text-amber-950' => ! $user->hasVerifiedEmail(),
            ])>{{ $user->hasVerifiedEmail() ? 'Email terverifikasi' : 'Email belum terverifikasi' }}</span>
        </header>
        <x-profile-tabs />

        <div class="grid gap-5 md:grid-cols-2">
            @can('active-account')
                @include('profile.partials.update-profile-information-form')
            @endcan
            @include('profile.partials.update-password-form')
        </div>

        @can('manage-two-factor')
        <section class="member-card flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-bold">Verifikasi dua langkah</h2>
                <p class="mt-1 text-sm text-slate-600">{{ $user->hasTwoFactor() ? 'Aktif. Kode autentikator diminta saat masuk.' : 'Belum aktif. Tambahkan lapisan keamanan dengan aplikasi autentikator.' }}</p>
            </div>
            <a href="{{ route('two-factor.show') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50">{{ $user->hasTwoFactor() ? 'Kelola 2FA' : 'Aktifkan 2FA' }}</a>
        </section>
        @endcan

        @can('active-account')
            @include('profile.partials.delete-user-form')
        @endcan
    </div>
</x-app-layout>
