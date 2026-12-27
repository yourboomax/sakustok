<section id="sandi" class="member-card flex flex-col">
    <h2 class="text-xl font-bold">Ubah kata sandi</h2>
    <p class="mt-2 text-sm leading-6 text-slate-600">Gunakan kata sandi yang berbeda dari akun Anda di layanan lain.</p>
    <form method="post" action="{{ route('password.update') }}" class="mt-5 flex flex-1 flex-col gap-4">
        @csrf
        @if (auth()->user()->role === 'admin')
            <label>Kode autentikator <input name="otp" inputmode="numeric" autocomplete="one-time-code" required></label>
            <x-input-error :messages="$errors->get('otp')" />
        @endif

        @method('put')
        @foreach (['current_password' => 'Kata sandi saat ini', 'password' => 'Kata sandi baru', 'password_confirmation' => 'Ulangi kata sandi baru'] as $field => $label)
            <div>
                <x-input-label :for="'update_password_'.$field" :value="$label" />
                <x-text-input :id="'update_password_'.$field" :name="$field" type="password" required
                    class="mt-2 block w-full" :autocomplete="$field === 'current_password' ? 'current-password' : 'new-password'" />
                <x-input-error :messages="$errors->updatePassword->get($field)" class="mt-2" />
            </div>
        @endforeach
        @if (session('status') === 'password-updated')
            <p role="status" class="text-sm font-medium text-teal-800">Kata sandi berhasil diubah.</p>
        @endif
        <button type="submit" class="sks-primary mt-auto w-full"><x-sks-icon name="shield" size="18" /> Simpan kata sandi</button>
    </form>
</section>
