<x-app-layout title="Verifikasi dua langkah">
    <x-member-page heading="Verifikasi dua langkah" description="Lindungi akun dengan kode dari aplikasi autentikator (TOTP).">
        <x-profile-tabs />
        @if (isset($codes))
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" role="alert">
                <p class="font-bold">Kode pemulihan (simpan di tempat aman)</p>
                <ul class="mt-2 grid grid-cols-2 gap-1 font-mono">
                    @foreach ($codes as $code)<li>{{ $code }}</li>@endforeach
                </ul>
                <p class="mt-2">Setiap kode hanya bisa dipakai sekali bila aplikasi autentikator tidak tersedia.</p>
            </div>
        @endif

        @if (\App\Services\AdminPasswordLogin::allowed(auth()->user()))
            <p class="rounded-xl bg-slate-50 p-4 text-sm text-slate-700">Saat ini Anda bisa masuk dengan email dan kata sandi. Jika 2FA diaktifkan, login berikutnya memerlukan kode autentikator.</p>
        @elseif (auth()->user()->role === 'admin' && ! $enabled && \App\Http\Middleware\RequireAdminTwoFactor::required())
            <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm font-semibold text-amber-950" role="status">Akun admin wajib memasang 2FA. Panel admin terbuka setelah kode pertama dikonfirmasi.</p>
        @endif
        @if ($enabled)
            <section class="member-card space-y-3">
                <p class="font-semibold text-teal-900">Verifikasi dua langkah aktif sejak {{ auth()->user()->two_factor_confirmed_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB.</p>
                <p class="text-sm text-slate-600">Kode pemulihan tersisa: {{ count(auth()->user()->two_factor_recovery_codes ?? []) }}.</p>
                <form method="POST" action="{{ route('two-factor.destroy') }}" class="flex flex-wrap items-end gap-3">
                    @csrf @method('DELETE')
                    <label class="block text-sm font-semibold">Sandi saat ini
                        <input name="password" type="password" required autocomplete="current-password" class="mt-2 block min-h-11 rounded-xl border-slate-300">
                    </label>
                    @if (auth()->user()->role === 'admin')
                        <label class="block text-sm font-semibold">Kode autentikator
                            <input name="code" required maxlength="20" autocomplete="one-time-code" class="mt-2 block min-h-11 rounded-xl border-slate-300 font-mono">
                        </label>
                    @endif
                    <button class="min-h-11 rounded-xl bg-white px-4 font-semibold text-rose-800 ring-1 ring-rose-200 hover:bg-rose-50">Nonaktifkan 2FA</button>
                </form>
            </section>
        @else
            <section class="member-card space-y-4">
                <ol class="list-decimal space-y-2 pl-5 text-sm text-slate-700">
                    <li>Buka aplikasi autentikator (Google Authenticator, Aegis, 1Password, dan sejenisnya).</li>
                    <li>Tambahkan akun secara manual dengan kunci di bawah ini.</li>
                    <li>Masukkan 6 digit kode yang muncul untuk mengaktifkan.</li>
                </ol>
                <div class="rounded-xl bg-slate-50 p-4">
                    <p class="text-xs font-bold uppercase text-slate-500">Kunci rahasia</p>
                    <p class="mt-1 break-all font-mono text-lg">{{ $secret }}</p>
                    <p class="mt-2 text-xs text-slate-500">URI otpauth: <span class="break-all font-mono">{{ $uri }}</span></p>
                </div>
                <form method="POST" action="{{ route('two-factor.confirm') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="block text-sm font-semibold">Kode 6 digit
                        <input name="code" inputmode="numeric" required maxlength="6" class="mt-2 block min-h-11 rounded-xl border-slate-300 font-mono text-lg tracking-widest">
                    </label>
                    @if (auth()->user()->role === 'admin')
                        <label class="block text-sm font-semibold">Sandi saat ini
                            <input name="password" type="password" required autocomplete="current-password" class="mt-2 block min-h-11 rounded-xl border-slate-300">
                        </label>
                    @endif
                    <button class="min-h-11 rounded-xl bg-indigo-700 px-4 font-semibold text-white hover:bg-indigo-800">Aktifkan 2FA</button>
                </form>
            </section>
        @endif
    </x-member-page>
</x-app-layout>
