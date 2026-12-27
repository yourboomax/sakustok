<x-guest-layout title="Lupa kata sandi">
    <h1 class="mb-2 text-2xl font-bold tracking-tight">Lupa kata sandi?</h1>
    <div class="mb-4 text-sm text-gray-600">
        Masukkan email akun SakuStok. Kami akan mengirim tautan untuk membuat kata sandi baru.
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <x-bot-guard form="forgot" />

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <button type="submit" class="sks-primary w-full">Kirim tautan pemulihan</button>
        </div>
    </form>
    <a href="{{ route('login') }}" class="mt-5 block text-center text-sm font-bold text-indigo-700 hover:underline">Kembali ke halaman masuk</a>
</x-guest-layout>
