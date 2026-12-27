<x-guest-layout title="Konfirmasi kata sandi">
    <h1 class="mb-2 text-2xl font-bold tracking-tight">Konfirmasi kata sandi</h1>
    <div class="mb-4 text-sm text-gray-600">
        Masukkan kata sandi akun untuk melanjutkan.
    </div>

    <form method="POST" action="{{ route('password.confirm') }}">
        @csrf

        <!-- Password -->
        <div>
            <x-input-label for="password" value="Kata sandi" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="current-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="flex justify-end mt-4">
            <button type="submit" class="sks-primary w-full">Konfirmasi</button>
        </div>
    </form>
</x-guest-layout>
