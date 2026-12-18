@props(['product', 'seller' => null])
<form method="POST" action="{{ route('admin.sellers.save', $seller ? [$product, $seller] : [$product]) }}" class="mt-4 grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-3">
    @csrf
    @unless ($seller)<x-admin.field name="buyer_sku_code" label="Kode pembeli" maxlength="64" />@endunless
    <x-admin.field name="seller_name" label="Nama seller" :value="$seller?->seller_name" maxlength="100" />
    <x-admin.field name="cost" type="number" label="Modal (Rp)" min="1" :value="$seller?->cost" />
    <x-admin.field name="priority" type="number" label="Prioritas" min="1" max="9999" :value="$seller?->priority ?? 100" />
    <x-admin.field name="is_active" label="Status pemasok" :value="(int) $seller?->is_active" :options="[0 => 'Nonaktif', 1 => 'Aktif']" />
    <x-admin.field name="is_blocked" label="Akses seller" :value="(int) $seller?->is_blocked" :options="[0 => 'Izinkan', 1 => 'Blokir']" />
    <x-admin.field name="password" label="Kata sandi admin" type="password" />
    <x-admin.button>Simpan pemetaan</x-admin.button>
</form>
