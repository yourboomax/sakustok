<x-admin.layout title="Transaksi">
    <x-admin.card>
        <x-admin.filter label="Referensi, transaksi, atau tujuan" :statuses="['pending' => 'Diproses', 'success' => 'Berhasil', 'failed' => 'Gagal']">
            <x-admin.field label="Mode" name="mode" :options="['' => 'Semua', 'production' => 'Production', 'sandbox' => 'Development']" :value="request('mode')" :required="false" />
            <x-admin.field label="Dari tanggal" name="from" type="date" :value="request('from')" :required="false" />
            <x-admin.field label="Sampai tanggal" name="until" type="date" :value="request('until')" :required="false" />
            @foreach (['today' => 'Hari ini', 'review' => 'Ditandai', 'stale' => 'Tertahan'] as $key => $label)
                <label class="py-3 text-sm"><input type="checkbox" name="{{ $key }}" value="1" @checked(request()->boolean($key))> {{ $label }}</label>
            @endforeach
        </x-admin.filter>
        <x-admin.orders :orders="$orders" />
        {{ $orders->links() }}
        <div class="mt-3 flex flex-wrap gap-3">
            <a class="rounded-xl bg-white px-4 py-2 text-sm font-bold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50" href="{{ route('admin.transactions.export', request()->only('q', 'status', 'mode', 'today', 'from', 'until', 'review', 'stale')) }}">Unduh CSV (filter ini)</a>
        </div>
    </x-admin.card>
</x-admin.layout>
