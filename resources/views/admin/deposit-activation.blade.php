<x-admin.layout title="Aktivasi deposit">
    <x-admin.card title="Status deposit">
        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-600">Saklar aktivasi</dt><dd class="font-bold">{{ $activated ? 'Menyala' : 'Mati' }}</dd></div>
            <div><dt class="text-slate-600">Deposit TriPay</dt><dd class="font-bold">{{ $enabled ? 'Terbuka' : 'Tertutup' }}</dd></div>
            <div><dt class="text-slate-600">Binance Pay manual</dt><dd class="font-bold">{{ $binance_enabled ? 'Terbatas untuk akun yang disetujui' : 'Tertutup' }}</dd></div>
            <div><dt class="text-slate-600">Konfigurasi pembayaran</dt><dd class="font-bold">{{ $gateway_ready ? 'Sesuai' : 'Perlu diperiksa' }}</dd></div>
            <div><dt class="text-slate-600">Mode</dt><dd class="font-bold">{{ $mode }}</dd></div>
            <div><dt class="text-slate-600">Kuota tagihan aktif per member</dt><dd class="font-bold">{{ $quota === 0 ? 'Tanpa batas' : $quota }}</dd></div>
        </dl>
        <p class="mt-3 text-sm text-slate-600">Penerbitan tagihan memerlukan saklar aktif, mode dan kredensial pembayaran yang sesuai. TriPay memerlukan setidaknya satu <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.settings') }}#metode-deposit">metode deposit aktif</a>. Untuk Binance Pay, periksa <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.binance.index') }}">kurs dan izin terpisah</a>. Setiap perubahan aktivasi tercatat di log audit.</p>
    </x-admin.card>
    <x-admin.card title="{{ $activated ? 'Matikan deposit' : 'Nyalakan deposit' }}">
        @if ($issue)
            <p class="mb-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ $issue }}</p>
        @endif
        <form method="POST" action="{{ route('admin.deposits.activation.update') }}" class="grid items-end gap-4 sm:grid-cols-2">
            @csrf
            <input type="hidden" name="action" value="{{ $activated ? 'deactivate' : 'activate' }}">
            <x-admin.field name="reason" label="Alasan perubahan" minlength="5" maxlength="200" />
            <x-admin.field name="password" label="Kata sandi admin" type="password" />
            <x-admin.button>{{ $activated ? 'Matikan deposit' : 'Nyalakan deposit' }}</x-admin.button>
        </form>
        <p class="mt-2 text-sm text-slate-600">Mematikan deposit menutup penerbitan tagihan baru. Callback, rekonsiliasi yang telah diaktifkan dan verifikasi bukti manual tetap menangani tagihan lama. Lihat Monitoring untuk bukti operasional.</p>
    </x-admin.card>
</x-admin.layout>
