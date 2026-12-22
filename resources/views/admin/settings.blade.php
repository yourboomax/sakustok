<x-admin.layout title="Pengaturan">
    <x-admin.card title="Saldo dan harga">
        <form method="POST" action="{{ route('admin.configure') }}" class="grid items-end gap-4 sm:grid-cols-2">
            @csrf
            <x-admin.field name="min_deposit" label="Minimal deposit (Rp)" type="number" :value="$min_deposit" min="10000" max="10000000" />
            <x-admin.field name="default_margin" label="Margin awal produk baru (Rp)" type="number" :value="$default_margin" min="0" max="10000000" />
            <x-admin.field name="site_name" label="Nama situs di header publik (kosongkan untuk bawaan)" :value="$site_name" :required="false" maxlength="60" />
            <x-admin.field name="maintenance_message" label="Pesan pemeliharaan (kosongkan untuk menonaktifkan banner)" :value="$maintenance_message" :required="false" maxlength="300" />
            <x-admin.field name="password" label="Kata sandi admin" type="password" />
            <x-admin.button>Simpan pengaturan</x-admin.button>
        </form>
        <p class="text-sm text-slate-600">Perubahan minimum berlaku untuk deposit berikutnya. Margin produk yang sudah ada tidak ikut berubah.</p>
    </x-admin.card>
    <x-admin.card title="Metode deposit" id="metode-deposit">
        <p class="text-sm text-slate-600">Pilih metode yang boleh dipakai untuk tagihan baru. Tagihan yang sudah terbit tetap dapat dibayar sampai batas waktunya.</p>
        @if ($depositMethods)
            <form method="POST" action="{{ route('admin.deposit-methods.update') }}" class="space-y-4">
                @csrf
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($depositMethods as $code => $label)
                        <x-admin.field :name="'methods['.$code.']'" :label="$label"
                            :options="['on' => 'Aktif', 'off' => 'Nonaktif']"
                            :value="isset($activeMethods[$code]) ? 'on' : 'off'" />
                    @endforeach
                </div>
                <p class="text-sm text-slate-600">Jika semua metode nonaktif, member tidak dapat membuat tagihan baru. <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.deposits.activation') }}">Saklar aktivasi deposit</a> tetap diatur terpisah.</p>
                <div class="grid items-end gap-4 sm:grid-cols-2">
                    <x-admin.field name="password" label="Kata sandi admin" type="password" />
                    <x-admin.button>Simpan metode deposit</x-admin.button>
                </div>
            </form>
        @else
            <p class="text-sm text-amber-800">Belum ada metode deposit yang dikonfigurasi di server.</p>
        @endif
    </x-admin.card>
    <x-admin.card title="Retensi log">
        <p class="text-sm text-slate-600">Atur berapa lama log operasional disimpan sebelum dihapus otomatis.</p>
        <a href="{{ route('admin.retention') }}" class="inline-flex min-h-11 items-center font-bold text-indigo-700 hover:underline">Atur retensi log</a>
    </x-admin.card>
    <x-admin.card title="Integrasi">
        <p>Driver: {{ config('h2h.driver') }} · Antrean: {{ config('queue.default') }}</p>
        <p class="text-sm text-slate-600">Mode dan kredensial pembayaran hanya bisa dikonfigurasi di server. Panel tidak menampilkan rahasia.</p>
    </x-admin.card>
</x-admin.layout>
