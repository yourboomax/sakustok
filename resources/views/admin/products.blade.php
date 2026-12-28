<x-admin.layout title="Daftar produk">
    <x-slot:actions>
        <a class="sks-secondary" href="{{ route('admin.pricing.index') }}"><x-sks-icon name="prices" size="17" />Atur margin</a>
        <a class="sks-secondary" href="{{ route('admin.products.bulk', request()->only('q', 'status', 'category')) }}"><x-sks-icon name="layers" size="17" />Aksi massal</a>
        <a class="sks-primary" href="{{ route('admin.products.create') }}"><x-sks-icon name="plus" size="17" />Tambah produk</a>
    </x-slot:actions>
    <x-admin.card>
        <x-admin.filter label="SKU, merek, atau nama" :statuses="['active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan']" :categories="$categories" />
        <p class="text-sm text-slate-600" data-live-summary>{{ number_format($products->total(), 0, ',', '.') }} produk</p>
        <div class="divide-y">
            @forelse ($products as $product)
                <article class="admin-product-row">
                    <x-brand-logo :brand="$product->brand" :type="$product->category?->type" size="48" />
                    <div class="min-w-0">
                        <code>{{ $product->sku }}</code>
                        <a class="font-bold hover:underline" href="{{ route('admin.products.show', $product) }}">{{ \App\Support\ServiceBrand::product($product->name, $product->brand) }}</a>
                        <p>{{ \App\Support\ServiceBrand::label($product->brand) }} · {{ $product->category?->name ?? 'Kategori perlu kurasi' }}@if ($product->region) · {{ \App\Support\GameRegion::label($product->region) }}@endif</p>
                    </div>
                    <div class="min-w-0">
                        <x-admin.price-pair :price="$product->price" :per="$product->perThousand()" />
                        <p>{{ $product->locked ? 'Harga dikunci' : 'Harga otomatis' }}</p>
                    </div>
                    <div class="admin-row-side">
                        <x-admin.status :value="$product->status" />
                        <span class="flex gap-1">
                            <a class="admin-row-link" href="{{ route('admin.products.show', $product) }}" aria-label="Edit {{ $product->sku }}">Edit</a>
                            <a class="admin-row-link" href="{{ route('admin.products.mapping', $product) }}" aria-label="Seller {{ $product->sku }}">Seller</a>
                        </span>
                    </div>
                </article>
            @empty<p class="py-4 text-sm text-slate-600">Belum ada produk yang sesuai.</p>@endforelse
        </div>
        {{ $products->links() }}
    </x-admin.card>
</x-admin.layout>
