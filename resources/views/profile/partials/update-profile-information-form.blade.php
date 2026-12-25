<section class="member-card flex flex-col">
    <h2 class="text-xl font-bold">Informasi akun</h2>
    <p class="mt-2 text-sm leading-6 text-slate-600">Jika alamat email berubah, Anda perlu memverifikasi alamat baru.</p>

    <form method="post" action="{{ route('profile.update') }}" class="mt-5 flex flex-1 flex-col gap-4">
        @csrf
        @if (auth()->user()->role === 'admin')
            <label>Kata sandi saat ini <input type="password" name="current_password" autocomplete="current-password" required></label>
            <label>Kode autentikator <input name="otp" inputmode="numeric" autocomplete="one-time-code" required></label>
            <x-input-error :messages="$errors->get('otp')" />
        @endif

        @method('patch')
        <div>
            <x-input-label for="name" value="Nama lengkap" />
            <x-text-input id="name" name="name" type="text" class="mt-2 block w-full" :value="old('name', $user->name)" required autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>
        <div>
            <x-input-label for="email" value="Alamat email" />
            <x-text-input id="email" name="email" type="email" class="mt-2 block w-full" :value="old('email', $user->email)" required autocomplete="email" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />
        </div>
        <div>
            <x-input-label for="whatsapp" value="Nomor WhatsApp" />
            <x-text-input id="whatsapp" name="whatsapp" type="tel" class="mt-2 block w-full" :value="old('whatsapp', $user->whatsapp)" required autocomplete="tel" placeholder="081234567890" />
            <x-input-error class="mt-2" :messages="$errors->get('whatsapp')" />
        </div>
        @if (! $user->hasVerifiedEmail())
            <div class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-950">
                <x-verification-delivery-error />
                @if (session('status') === 'verification-link-sent')
                    <p role="status">Tautan verifikasi baru sudah dikirim ke email Anda.</p>
                @endif
                <button type="submit" form="send-verification" class="font-semibold underline underline-offset-4">Kirim ulang tautan verifikasi</button>
            </div>
        @endif
        @if (session('status') === 'profile-updated')
            <p role="status" class="font-medium text-sm text-teal-800">Profil berhasil disimpan.</p>
        @endif
        <x-portal-action icon="simpan" class="mt-auto w-full">Simpan profil</x-portal-action>
    </form>
    @if (! $user->hasVerifiedEmail())
        <form id="send-verification" method="post" action="{{ route('verification.send') }}">@csrf</form>
    @endif
</section>
