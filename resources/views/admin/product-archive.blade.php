<x-admin.layout :title="'Arsipkan '.$product->sku">
    <x-slot:actions><a class="sks-secondary" href="{{ route('admin.products.archived') }}">Lihat arsip</a></x-slot:actions>
    <x-admin.card><x-admin.product-tabs :$product /></x-admin.card>
    <x-admin.card title="Arsipkan produk">
        <p class="text-sm leading-6 text-slate-600">Produk hilang dari katalog dan tidak bisa dibeli. Riwayat, harga, dan seller tetap tersimpan. Anda bisa memulihkannya dari menu Arsip produk.</p>
        <form method="POST" action="{{ route('admin.products.archive', $product) }}" class="max-w-xl space-y-4">
            @csrf
            <x-admin.field name="reason" label="Alasan pengarsipan" maxlength="500" :value="old('reason')" />
            <button class="min-h-11 rounded-xl bg-rose-700 px-5 text-sm font-bold text-white hover:bg-rose-800">Arsipkan produk</button>
        </form>
    </x-admin.card>
</x-admin.layout>
