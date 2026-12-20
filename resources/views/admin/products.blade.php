<x-admin.layout title="Produk dan harga">
    <x-admin.card>
        <div class="flex flex-wrap items-end justify-between gap-4">
            <x-admin.filter label="SKU, merek, atau nama" :statuses="['active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan']" :categories="$categories" />
            <div class="flex flex-wrap gap-3">
                <x-portal-action :href="route('admin.products.bulk', request()->only('q', 'status', 'category'))" icon="panel" tone="putih">Aksi massal</x-portal-action>
                <x-portal-action :href="route('admin.sellers')" icon="panel" tone="putih">Bandingkan pemasok</x-portal-action>
                <x-portal-action :href="route('admin.simulation')" icon="panel" tone="putih">Simulasi harga</x-portal-action>
                <x-portal-action :href="route('admin.catalog.index')" icon="panduan" tone="putih">Katalog pemasok</x-portal-action>
                <x-portal-action :href="route('admin.products.create')" icon="panel">Tambah produk</x-portal-action>
            </div>
        </div>
        <div class="divide-y">
            @forelse ($products as $product)
                <a class="grid items-center gap-2 rounded-xl p-3 text-sm hover:bg-indigo-50 sm:grid-cols-[1.5fr_1fr_auto]" href="{{ route('admin.products.show', $product) }}">
                    <div><strong class="break-words text-indigo-800">{{ $product->sku }} · {{ $product->name }}</strong><p>{{ $product->brand }} · {{ $product->category?->name }}</p></div>
                    <div>Rp{{ number_format($product->price?->price ?? 0, 0, ',', '.') }}<p class="text-slate-600">{{ $product->sellers->count() }} seller · {{ $product->locked ? 'Dikunci' : 'Otomatis' }}</p></div>
                    <div><x-admin.status :value="$product->status" /></div>
                </a>
            @empty<p>Belum ada produk yang sesuai.</p>@endforelse
        </div>
        {{ $products->links() }}
    </x-admin.card>
    <x-admin.card title="Kategori">
        @foreach ($categories as $category)
            <details class="border-t pt-3">
                <summary class="cursor-pointer list-none font-semibold text-indigo-800">{{ $category->name }} · Edit</summary>
                <x-admin.category :category="$category" />
            </details>
        @endforeach
        <h3 class="font-bold">Buat kategori</h3>
        <x-admin.category />
    </x-admin.card>
</x-admin.layout>
