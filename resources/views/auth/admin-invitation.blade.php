<x-guest-layout title="Undangan admin">
    <h1 class="text-2xl font-bold tracking-tight">Buat akun admin</h1>
    <p class="mt-2 text-sm text-slate-600">Masukkan email dan kode dari undangan, lalu buat kata sandi untuk login. Setelah aktivasi, simpan alamat halaman masuk admin yang terbuka.</p>
    <form method="POST" action="{{ route('invitation.redeem') }}" class="mt-5 space-y-4">
        @csrf
        <x-input-error :messages="$errors->all()" role="alert" />
        <label class="block text-sm font-semibold">Email undangan
            <x-text-input type="email" name="email" class="mt-1 block w-full font-normal" :value="is_string(old('email')) ? old('email') : ''" required autocomplete="username" maxlength="254" />
        </label>
        <label class="block text-sm font-semibold">Kode sekali pakai dari email
            <x-text-input type="password" name="code" class="mt-1 block w-full font-normal" required autocomplete="one-time-code" minlength="40" maxlength="40" />
        </label>
        <label class="block text-sm font-semibold">Kata sandi baru
            <x-text-input type="password" name="password" class="mt-1 block w-full" required autocomplete="new-password" minlength="14" maxlength="72" />
            <span class="mt-1 block text-sm font-normal text-slate-600">Minimal 14 karakter dengan huruf dan angka, maksimal 72 byte.</span>
        </label>
        <label class="block text-sm font-semibold">Ulangi kata sandi baru
            <x-text-input type="password" name="password_confirmation" class="mt-1 block w-full" required autocomplete="new-password" minlength="14" maxlength="72" />
        </label>
        <button type="submit" class="sks-primary w-full">Buat akun dan lanjut masuk</button>
    </form>
</x-guest-layout>
