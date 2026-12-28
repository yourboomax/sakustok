<x-admin.layout title="Produk dan harga">
    <x-admin.card>
        <div class="flex flex-wrap items-end justify-between gap-4">
            <x-admin.filter label="SKU, merek, atau nama" :statuses="['active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan', 'archived' => 'Diarsipkan']" :categories="$categories" />
            <div class="admin-product-actions">
                <a class="sks-secondary" href="{{ route('admin.products.bulk', request()->only('q', 'status', 'category')) }}"><x-sks-icon name="layers" size="17" />Aksi massal</a>
                <a class="sks-secondary" href="{{ route('admin.sellers') }}"><x-sks-icon name="transfer" size="17" />Bandingkan pemasok</a>
                <a class="sks-secondary" href="{{ route('admin.simulation') }}"><x-sks-icon name="calculator" size="17" />Kalkulator harga</a>
                <a class="sks-secondary" href="{{ route('admin.catalog.index') }}"><x-sks-icon name="pages" size="17" />Katalog pemasok</a>
                <a class="sks-primary" href="{{ route('admin.products.create') }}"><x-sks-icon name="plus" size="17" />Tambah produk</a>
            </div>
        </div>
        <div class="divide-y">
            @forelse ($products as $product)
                @if ($product->trashed())
                    <form action="{{ route('admin.products.restore', $product->id) }}" method="POST" class="flex flex-wrap items-center justify-between gap-3 p-3 text-sm">
                        @csrf
                        <div class="min-w-0 break-words">
                            <strong>{{ $product->sku }} &middot; {{ $product->name }}</strong>
                            <p>Diarsipkan {{ $product->deleted_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                        </div>
                        <button class="min-h-11 rounded-xl bg-indigo-700 px-4 font-bold text-white">Pulihkan produk</button>
                    </form>
                    @continue
                @endif
                <a class="admin-product-row" href="{{ route('admin.products.show', $product) }}">
                    <x-brand-logo :brand="$product->brand" :type="$product->category?->type" size="48" />
                    <div class="min-w-0">
                        <code>{{ $product->sku }}</code>
                        <strong>{{ \App\Support\ServiceBrand::product($product->name, $product->brand) }}</strong>
                        <p>{{ \App\Support\ServiceBrand::label($product->brand) }} · {{ $product->category?->name ?? 'Kategori perlu kurasi' }}@if ($product->region) · {{ \App\Support\GameRegion::label($product->region) }}@endif</p>
                    </div>
                    <div class="min-w-0">
                        <strong class="tabular-nums">Rp{{ number_format($product->price?->price ?? 0, 0, ',', '.') }}{{ $product->perThousand() ? ' / 1.000' : '' }}</strong>
                        <p>{{ $product->sellers->count() }} seller · {{ $product->locked ? 'Dikunci' : 'Otomatis' }}</p>
                    </div>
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
