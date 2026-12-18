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

        <div class="grid gap-5 md:grid-cols-2">
            @include('profile.partials.update-profile-information-form')
            @include('profile.partials.update-password-form')
        </div>

        @include('profile.partials.delete-user-form')
    </div>
</x-app-layout>
