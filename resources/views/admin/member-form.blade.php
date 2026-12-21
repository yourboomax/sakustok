<x-admin.layout :title="$member ? 'Edit member' : 'Tambah member'">
    <x-admin.card title="Data member">
        @if ($member)
            <p class="break-all text-sm text-slate-600">Email <strong>{{ $member->email }}</strong> tidak dapat diubah di sini. Perubahan data tercatat di log audit.</p>
        @else
            <p class="text-sm text-slate-600">Member baru mulai dengan saldo Rp0. Member akan menerima dua tautan lewat email untuk mengatur kata sandi sendiri, lalu memverifikasi email setelah masuk.</p>
        @endif
        <form method="POST" action="{{ $member ? route('admin.members.profile', $member) : route('admin.members.store') }}" class="grid gap-4 sm:grid-cols-2">
            @csrf
            @php($values = array_filter(old(), 'is_string'))
            <x-admin.field name="name" label="Nama lengkap" :value="$values['name'] ?? $member?->name" minlength="3" maxlength="100" autocomplete="off" />
            @unless ($member)
                <x-admin.field name="email" label="Email" type="email" :value="$values['email'] ?? ''" maxlength="255" autocomplete="off" />
            @endunless
            <x-admin.field name="whatsapp" label="Nomor WhatsApp" type="tel" :value="$values['whatsapp'] ?? $member?->whatsapp" placeholder="081234567890" autocomplete="off" />
            <div>
                <x-admin.field name="status" label="Status" :options="['active' => 'Aktif', 'frozen' => 'Dibekukan']"
                    :value="$values['status'] ?? $member?->status ?? 'active'" />
                <p class="mt-1 text-sm text-slate-600">Pembekuan memblokir transaksi, deposit baru, dan akses API.</p>
            </div>
            @if ($member)
                <x-admin.field name="reason" label="Alasan jika status berubah" :required="false" :value="$values['reason'] ?? ''" minlength="5" maxlength="200" />
                <x-admin.field name="password" label="Kata sandi admin" type="password" />
            @endif
            <div class="flex flex-wrap items-center gap-4 sm:col-span-2">
                <x-admin.button>{{ $member ? 'Simpan perubahan' : 'Buat member' }}</x-admin.button>
                <a href="{{ $member ? route('admin.members.show', $member) : route('admin.members.index') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-indigo-700 hover:underline">Batal</a>
            </div>
        </form>
    </x-admin.card>
</x-admin.layout>
