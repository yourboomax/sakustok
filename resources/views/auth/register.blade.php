<x-guest-layout>
    <h1 class="text-2xl font-bold">Buat akun reseller</h1>
    <p class="mb-5 mt-2 text-sm text-slate-600">Gunakan alamat email aktif untuk verifikasi akun.</p>
    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf
        @foreach (['name' => ['Nama lengkap', 'text', 'name'], 'email' => ['Email', 'email', 'username'], 'password' => ['Kata sandi', 'password', 'new-password'], 'password_confirmation' => ['Ulangi kata sandi', 'password', 'new-password']] as $name => [$label, $type, $autocomplete])
            <div>
                <label class="block text-sm font-semibold">{{ $label }}
                    <x-text-input :name="$name" :type="$type" :autocomplete="$autocomplete" :value="$type === 'password' ? null : old($name)" class="mt-2 min-h-11 w-full" required />
                </label>
                <x-input-error :messages="$errors->get($name)" class="mt-1" />
            </div>
        @endforeach
        <button type="submit" class="min-h-12 w-full rounded-xl bg-indigo-700 font-bold text-white hover:bg-indigo-800">Daftar gratis</button>
    </form>
    <p class="mt-5 text-center text-sm">Sudah punya akun? <a class="font-bold text-indigo-700 hover:underline" href="{{ route('login') }}">Masuk</a></p>
</x-guest-layout>
