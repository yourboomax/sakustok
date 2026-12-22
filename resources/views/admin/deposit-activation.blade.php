<x-admin.layout title="Aktivasi deposit">
    <x-admin.card title="Status deposit">
        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-600">Saklar aktivasi</dt><dd class="font-bold">{{ $activated ? 'Menyala' : 'Mati' }}</dd></div>
            <div><dt class="text-slate-600">Layanan deposit member</dt><dd class="font-bold">{{ $enabled ? 'Terbuka' : 'Tertutup' }}</dd></div>
            <div><dt class="text-slate-600">Kesiapan pembayaran</dt><dd class="font-bold">{{ $gateway_ready ? 'Siap' : 'Belum siap' }}</dd></div>
            <div><dt class="text-slate-600">Mode</dt><dd class="font-bold">{{ $mode }}</dd></div>
            <div><dt class="text-slate-600">Kuota tagihan aktif per member</dt><dd class="font-bold">{{ $quota === 0 ? 'Tanpa batas' : $quota }}</dd></div>
        </dl>
        <p class="mt-3 text-sm text-slate-600">Deposit hanya terbuka bila saklar menyala, mode dan kredensial pembayaran siap, serta ada <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.settings') }}#metode-deposit">metode deposit aktif</a>. Aktivasi terpisah dari pembelian produk dan hanya terlihat oleh admin. Setiap perubahan dicatat di log audit tanpa menampilkan rahasia.</p>
    </x-admin.card>
    <x-admin.card title="{{ $activated ? 'Matikan deposit' : 'Nyalakan deposit' }}">
        @if (! $activated && ! $gateway_ready)
            <p class="mb-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Deposit belum bisa dinyalakan karena mode atau kredensial pembayaran belum siap di server.</p>
        @endif
        <form method="POST" action="{{ route('admin.deposits.activation.update') }}" class="grid items-end gap-4 sm:grid-cols-2">
            @csrf
            <input type="hidden" name="action" value="{{ $activated ? 'deactivate' : 'activate' }}">
            <x-admin.field name="reason" label="Alasan perubahan" minlength="5" maxlength="200" />
            <x-admin.field name="password" label="Kata sandi admin" type="password" />
            <x-admin.button>{{ $activated ? 'Matikan deposit' : 'Nyalakan deposit' }}</x-admin.button>
        </form>
        <p class="mt-2 text-sm text-slate-600">Mematikan deposit hanya menutup pembuatan tagihan baru; tagihan lama tetap diselesaikan oleh callback.</p>
    </x-admin.card>
</x-admin.layout>
