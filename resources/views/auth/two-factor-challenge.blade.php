<x-guest-layout>
    <div class="mb-6">
        <h1 class="text-xl font-bold">Verifikasi dua langkah</h1>
        <p class="mt-1 text-sm text-slate-600">Masukkan 6 digit kode dari aplikasi autentikator, atau salah satu kode pemulihan Anda.</p>
    </div>

    <x-input-error :messages="$errors->all()" class="mb-4" />

    <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="space-y-4">
        @csrf
        <label class="block text-sm font-semibold">Kode verifikasi
            <input name="code" inputmode="numeric" autocomplete="one-time-code" autofocus required maxlength="20"
                   class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 font-mono text-lg tracking-widest">
        </label>
        <button class="min-h-11 w-full rounded-xl bg-indigo-700 px-4 font-semibold text-white hover:bg-indigo-800">Verifikasi</button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-4 text-center">
        @csrf
        <button class="text-sm font-semibold text-indigo-700 hover:underline">Batal dan keluar</button>
    </form>
</x-guest-layout>
