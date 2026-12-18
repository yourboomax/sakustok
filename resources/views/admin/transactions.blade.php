<x-admin.layout title="Transaksi">
    <x-admin.card>
        <x-admin.filter label="Referensi, transaksi, atau tujuan" :statuses="['pending' => 'Diproses', 'success' => 'Berhasil', 'failed' => 'Gagal']">
            <x-admin.field label="Mode" name="mode" :options="['' => 'Semua', 'production' => 'Saldo panel', 'sandbox' => 'Sandbox']" :value="request('mode')" :required="false" />
            @foreach (['today' => 'Hari ini', 'review' => 'Ditandai', 'stale' => 'Tertahan'] as $key => $label)
                <label class="py-3 text-sm"><input type="checkbox" name="{{ $key }}" value="1" @checked(request()->boolean($key))> {{ $label }}</label>
            @endforeach
        </x-admin.filter>
        <x-admin.orders :orders="$orders" />
        {{ $orders->links() }}
    </x-admin.card>
</x-admin.layout>
