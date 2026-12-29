<x-guest-layout title="Masuk ke akun" :showcase="! $private">
    <h1 class="mb-5 text-2xl font-bold tracking-tight">{{ $private ? 'Masuk sebagai administrator' : 'Masuk ke akun Anda' }}</h1>
    <x-auth-session-status class="mb-4" :status="session('status')" />
    @if($private)
        <form method="POST" class="space-y-4">
    @else
        <form method="POST" action="{{ route('login') }}" class="space-y-4">
    @endif
        @csrf
        <x-bot-guard form="login" />
        <label class="block text-sm font-semibold">Email
            <x-text-input class="mt-2 min-h-11 w-full" type="email" name="email" :value="old('email', $private ? session('admin_login_email') : null)" autofocus autocomplete="username" required />
        </label>
        <x-input-error :messages="$errors->get('email')" />
        <label class="block text-sm font-semibold">Kata sandi
            <x-text-input class="mt-2 min-h-11 w-full" type="password" name="password" required autocomplete="current-password" />
        </label>
        <x-input-error :messages="$errors->get('password')" />
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <label class="flex items-center gap-2"><input type="checkbox" name="remember" class="rounded text-indigo-700">Ingat saya</label>
            @unless($private)
                <a class="py-2 font-semibold text-indigo-700 hover:underline" href="{{ route('password.request') }}">Lupa kata sandi?</a>
            @endunless
        </div>
        <button type="submit" class="sks-primary w-full"><img src="{{ asset('images/sakustok/services/tombol/ikon-masuk.svg') }}" width="19" height="19" alt="">Masuk</button>
    </form>
    @unless($private)
        <p class="mt-5 text-center text-sm">Belum punya akun? <a class="font-bold text-indigo-700 hover:underline" href="{{ route('register') }}">Daftar gratis</a></p>
    @endunless
</x-guest-layout>
