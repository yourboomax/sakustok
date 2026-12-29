<x-admin.layout title="Seller" description="Pilih SKU untuk melihat pemasok, modal, dan urutan prosesnya.">
    <x-slot:actions>
        <a class="sks-secondary" href="{{ route('admin.sellers') }}"><x-sks-icon name="chart" size="17" />Bandingkan pemasok</a>
        <a class="sks-secondary" href="{{ route('admin.catalog.index') }}"><x-sks-icon name="pages" size="17" />Katalog pemasok</a>
    </x-slot:actions>
    <x-admin.card>
        <x-admin.filter label="SKU, merek, atau nama" :categories="$categories" />
        <div class="divide-y">
            @forelse ($products as $product)
                @php($seller = $product->sellers->sortBy('priority')->first())
                <a class="admin-product-row" href="{{ route('admin.products.mapping', $product) }}">
                    <x-brand-logo :brand="$product->brand" :type="$product->category?->type" size="48" />
                    <div class="min-w-0">
                        <code>{{ $product->sku }}</code>
                        <strong>{{ \App\Support\ServiceBrand::product($product->name, $product->brand) }}</strong>
                        <p>{{ $product->sellers->count() }} seller</p>
                    </div>
                    <div class="min-w-0">
                        <strong class="tabular-nums">{{ $seller ? 'Modal Rp'.number_format($seller->cost, 0, ',', '.') : 'Belum ada seller' }}</strong>
                        @if ($seller)<p>{{ \App\Services\Suppliers\SupplierRegistry::LABELS[$seller->supplier] ?? $seller->supplier }} · {{ $seller->is_blocked ? 'Diblokir' : ($seller->is_active ? 'Aktif' : 'Tidak aktif') }}</p>@endif
                    </div>
                    <div><span class="admin-row-link">Kelola</span></div>
                </a>
            @empty<p class="py-4 text-sm text-slate-600">Belum ada produk yang sesuai.</p>@endforelse
        </div>
        {{ $products->links() }}
    </x-admin.card>
</x-admin.layout>
