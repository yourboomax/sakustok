<x-guest-layout title="Daftar gratis" showcase>
    <h1 class="text-2xl font-bold tracking-tight">Buat akun SakuStok</h1>
    <p class="mb-5 mt-2 text-sm text-slate-600">Satu akun untuk belanja pribadi atau jualan. Gunakan email aktif untuk menerima tautan verifikasi.</p>
    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf
        <x-bot-guard form="register" />
        @foreach ([
            'name' => ['Nama lengkap', 'text', 'name', null],
            'email' => ['Email', 'email', 'username', null],
            'whatsapp' => ['Nomor WhatsApp', 'tel', 'tel', 'Contoh: 081234567890'],
            'password' => ['Kata sandi', 'password', 'new-password', null],
            'password_confirmation' => ['Ulangi kata sandi', 'password', 'new-password', null],
        ] as $name => [$label, $type, $autocomplete, $placeholder])
            <div>
                <label class="block text-sm font-semibold">{{ $label }}
                    <x-text-input :name="$name" :type="$type" :autocomplete="$autocomplete" :value="$type === 'password' ? null : old($name)" :placeholder="$placeholder" class="mt-2 min-h-11 w-full" required :inputmode="$type === 'tel' ? 'tel' : null" :aria-describedby="$name === 'whatsapp' ? 'whatsapp-help' : null" />
                </label>
                @if ($name === 'whatsapp')
                    <p id="whatsapp-help" class="mt-1 text-sm leading-5 text-slate-600">Nomor WhatsApp wajib dan hanya bisa dipakai untuk satu akun. Nomor disimpan di profil dan dapat dilihat admin sebagai kontak akun. Kami mengirim tautan verifikasi melalui email.</p>
                @endif
                <x-input-error :messages="$errors->get($name)" class="mt-1" />
            </div>
        @endforeach
        <p class="text-xs leading-5 text-slate-600">Kata sandi minimal 10 karakter berisi huruf dan angka, serta tidak termasuk sandi yang pernah bocor.</p>
        <div>
            <label class="flex items-start gap-3 text-sm text-slate-700">
                <input type="checkbox" name="terms" value="1" required @checked(old('terms')) class="mt-0.5 rounded text-indigo-700">
                <span>Saya menyetujui <a href="{{ route('company.page', 'ketentuan') }}" class="font-semibold text-indigo-700 hover:underline" target="_blank" rel="noopener">Ketentuan Layanan</a> dan <a href="{{ route('company.page', 'privasi') }}" class="font-semibold text-indigo-700 hover:underline" target="_blank" rel="noopener">Kebijakan Privasi</a>.</span>
            </label>
            <x-input-error :messages="$errors->get('terms')" class="mt-1" />
        </div>
        <button type="submit" class="sks-primary w-full"><img src="{{ asset('images/sakustok/services/tombol/ikon-daftar.svg') }}" width="19" height="19" alt="">Daftar gratis</button>
    </form>
    <p class="mt-5 text-center text-sm">Sudah punya akun? <a class="font-bold text-indigo-700 hover:underline" href="{{ route('login') }}">Masuk</a></p>
</x-guest-layout>
