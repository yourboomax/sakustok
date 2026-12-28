<x-admin.layout title="Pengguna admin">
    @php($single = $admins->count() === 1)
    <div class="grid items-start gap-5 xl:grid-cols-2">
        <x-admin.card title="Tim admin ({{ $admins->count() }})">
            <p class="text-sm text-slate-600">Setiap admin memiliki akses penuh ke panel, termasuk transaksi, keuangan, dan pengaturan.</p>
            <ul class="divide-y divide-slate-100">
                @foreach ($admins as $admin)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                        <div class="min-w-0 break-all">
                            <p class="font-semibold">{{ $admin->name }} @if ($admin->is(auth()->user()))<span class="text-sm text-indigo-700">(Anda)</span>@endif</p>
                            <p class="text-sm text-slate-600">{{ $admin->email }}</p>
                        </div>
                        <span class="admin-chip">{{ $admin->isFrozen() ? 'Dibekukan' : (! $admin->isAdmin() ? 'Email belum diverifikasi' : ($admin->hasTwoFactor() ? '2FA aktif' : 'Menunggu aktivasi 2FA')) }}</span>
                    </li>
                @endforeach
            </ul>
        </x-admin.card>
        <x-admin.card title="Tambah admin">
            <p class="text-sm leading-6 text-slate-600">Gunakan email baru khusus admin. Penerima membuat sandi sendiri dengan kode sekali pakai yang berlaku 24 jam.</p>
            @if (! auth()->user()->hasTwoFactor())
                <p class="text-sm text-amber-900">Aktifkan autentikator Anda untuk mengundang admin.</p>
            @elseif ($single && $invitations->isNotEmpty())
                <p class="text-sm text-indigo-800">Tunggu admin kedua bergabung atau batalkan undangan aktif di bawah.</p>
            @else
                <form method="POST" action="{{ route('admin.team.store') }}" class="grid gap-4 sm:grid-cols-2">
                    @csrf
                    @php($values = array_filter(old(), 'is_string'))
                    <x-admin.field name="name" label="Nama lengkap" :value="$values['name'] ?? ''" minlength="2" maxlength="100" autocomplete="off" />
                    <x-admin.field name="email" label="Email admin baru" type="email" :value="$values['email'] ?? ''" maxlength="254" autocomplete="off" />
                    <x-admin.invitation-confirm />
                    @unless ($single)
                        <p class="text-sm text-slate-600 sm:col-span-2">Admin lain harus menyetujui pengajuan ini sebelum email dikirim.</p>
                    @endunless
                    <div class="sm:col-span-2">
                        <x-admin.button>{{ $single ? 'Kirim undangan' : 'Ajukan undangan' }}</x-admin.button>
                    </div>
                </form>
            @endif
        </x-admin.card>
    </div>
    @if ($invitations->isNotEmpty())
        <x-admin.card title="Undangan aktif">
            @foreach ($invitations as $invite)
                <article class="space-y-3 border-t border-slate-100 pt-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0 break-all">
                            <p class="font-bold">{{ $invite->name }}</p>
                            <p class="text-sm text-slate-600">{{ $invite->email }}</p>
                        </div>
                        <span class="admin-chip">{{ $invite->approved_at ? 'Menunggu aktivasi' : 'Perlu persetujuan' }}</span>
                    </div>
                    <p class="break-words text-sm text-slate-600">Diajukan oleh {{ $admins->find($invite->maker_id)?->name ?? 'admin sebelumnya' }} · Berlaku hingga {{ \Illuminate\Support\Carbon::parse($invite->expires_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                    @if (auth()->user()->hasTwoFactor())
                        @foreach (['approve' => 'Setujui dan kirim undangan', 'revoke' => 'Batalkan undangan'] as $action => $label)
                            @continue($action === 'approve' && ($invite->approved_at || $invite->maker_id === auth()->id()))
                            <details>
                                <summary class="cursor-pointer py-2 text-sm font-semibold {{ $action === 'approve' ? 'text-indigo-700' : 'text-red-700' }}">{{ $label }}</summary>
                                <form method="POST" action="{{ route('admin.team.'.$action, $invite->id) }}" class="grid gap-4 sm:grid-cols-2">
                                    @csrf
                                    <x-admin.invitation-confirm />
                                    <div class="sm:col-span-2"><x-admin.button>{{ $label }}</x-admin.button></div>
                                </form>
                            </details>
                        @endforeach
                    @endif
                </article>
            @endforeach
        </x-admin.card>
    @endif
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
