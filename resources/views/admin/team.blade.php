<x-admin.layout title="Pengguna admin">
    <div class="grid items-start gap-5 xl:grid-cols-2" x-data>
        <x-admin.card title="Tim admin ({{ $admins->count() }})">
            <p class="text-sm text-slate-600">Admin dapat membuka panel. Tindakan seperti koreksi saldo dan persetujuan keuangan memerlukan autentikator.</p>
            <ul class="divide-y divide-slate-100">
                @foreach ($admins as $admin)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                        <div class="min-w-0 break-all">
                            <p class="font-semibold">{{ $admin->name }} @if ($admin->is(auth()->user()))<span class="text-sm text-indigo-700">(Anda)</span>@endif</p>
                            <p class="text-sm text-slate-600">{{ $admin->email }}</p>
                        </div>
                        <span class="admin-chip">{{ $admin->isFrozen() ? 'Dibekukan' : (! $admin->isAdmin() ? 'Email belum diverifikasi' : ($admin->hasTwoFactor() ? '2FA aktif' : (\App\Services\AdminPasswordLogin::allowed($admin) ? 'Login email dan sandi' : 'Menunggu aktivasi 2FA'))) }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($setups->isNotEmpty())
                <p class="mt-3 font-semibold">Belum membuat sandi ({{ $setups->count() }})</p>
                <p class="text-sm text-slate-600">Selama kode email masih berlaku, penerima bisa membuat sandi sendiri. Menetapkan sandi di sini akan menonaktifkan kode itu.</p>
                <ul class="divide-y divide-slate-100">
                    @foreach ($setups as $setup)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                            <div class="min-w-0 break-all">
                                <p class="font-semibold">{{ $setup->name }}</p>
                                <p class="text-sm text-slate-600">{{ $setup->email }}</p>
                                @if ($setup->password_login)
                                    <p class="text-sm font-semibold text-teal-800">Login tanpa 2FA setelah sandi dibuat</p>
                                @endif
                                @if ($setup->expires_at)
                                    <p class="text-sm text-slate-600">Kode berlaku hingga {{ \Illuminate\Support\Carbon::parse($setup->expires_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                                @else
                                    <p class="text-sm text-amber-900">Kode email kedaluwarsa. Pembuat akun dapat menetapkan sandi di sini.</p>
                                @endif
                            </div>
                            @if (auth()->user()->hasTwoFactor() && $setup->maker_id === auth()->id())
                                <button type="button" class="py-2 text-sm font-semibold text-indigo-700 hover:underline"
                                    data-name="{{ $setup->name }}" data-email="{{ $setup->email }}"
                                    @click="
                                        const fields = $refs.account.elements;
                                        fields.namedItem('name').value = $el.dataset.name;
                                        fields.email.value = $el.dataset.email;
                                        fields.password.value = fields.password_confirmation.value = fields.current_password.value = '';
                                        fields.password.focus()
                                    ">
                                    Tetapkan sandi
                                </button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-admin.card>
        <x-admin.card title="Tambah admin">
            @if (! auth()->user()->hasTwoFactor())
                <p class="text-sm text-amber-900">Aktifkan autentikator Anda untuk menambah admin.</p>
            @else
                <p class="text-sm leading-6 text-slate-600">Akun langsung dibuat. Pastikan email milik admin baru karena alamat ini akan ditandai terverifikasi. Bagikan sandi secara pribadi.</p>
                <form method="POST" action="{{ route('admin.team.store') }}" class="grid gap-4 sm:grid-cols-2" x-ref="account" autocomplete="off">
                    @csrf
                    @php($values = array_filter(old(), 'is_string'))
                    <x-admin.field name="name" label="Nama lengkap" :value="$values['name'] ?? ''" minlength="2" maxlength="100" autocomplete="off" />
                    <x-admin.field name="email" label="Email admin baru" type="email" :value="$values['email'] ?? ''" maxlength="254" autocomplete="off" />
                    <x-admin.field name="password" label="Sandi admin baru" type="password" autocomplete="new-password" minlength="14" maxlength="72" aria-describedby="syarat-sandi" />
                    <x-admin.field name="password_confirmation" label="Ulangi sandi admin baru" type="password" autocomplete="new-password" minlength="14" maxlength="72" />
                    <p id="syarat-sandi" class="text-sm text-slate-600 sm:col-span-2">Minimal 14 karakter dengan huruf dan angka, maksimal 72 byte. Gunakan sandi yang berbeda dari sandi Anda.</p>
                    <input type="text" hidden readonly autocomplete="username" value="{{ auth()->user()->email }}">
                    <x-admin.field name="current_password" type="password" label="Kata sandi Anda" />
                    <x-admin.button class="self-end">Buat akun admin</x-admin.button>
                </form>
            @endif
        </x-admin.card>
    </div>
    <x-admin.card title="Notifikasi email saya" id="email">
        <p class="break-all text-sm text-slate-600">Pilih kabar yang ingin Anda terima di {{ auth()->user()->email }}. Semua aktivitas tetap muncul di lonceng panel admin.</p>
        <form method="POST" action="{{ route('admin.notifications.email') }}" class="space-y-4">
            @csrf
            @method('PUT')
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach (\App\Services\AdminNotifications::GROUPS as $key => $label)
                    <label class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm font-medium">
                        <input type="checkbox" name="groups[]" value="{{ $key }}" @checked(in_array($key, $preferences, true)) class="rounded text-indigo-700">
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            <x-admin.button>Simpan pilihan email</x-admin.button>
        </form>
    </x-admin.card>
</x-admin.layout>
