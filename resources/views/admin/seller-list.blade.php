<x-admin.layout title="Bandingkan pemasok">
    <x-admin.card>
        <x-admin.filter label="SKU atau nama produk" :statuses="['active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan']" />
        <p class="text-sm text-slate-600">{{ $products->total() }} produk · {{ \App\Services\TradingMode::current() }} · Pilih produk untuk membandingkan pemasok.</p>
        <div class="divide-y">
            @forelse ($products as $product)
                <a class="grid gap-2 rounded-xl p-3 text-sm hover:bg-indigo-50 sm:grid-cols-[1fr_auto_auto] sm:items-center"
                   href="{{ route('admin.sellers', ['id' => $product->id] + request()->only('q', 'status', 'page')) }}">
                    <strong class="min-w-0 break-words text-indigo-800">{{ $product->sku }} · {{ $product->name }}</strong>
                    <span>{{ $product->sellers_count }} seller · {{ $product->price?->price > 0 ? 'Rp'.number_format($product->price->price, 0, ',', '.') : 'Tanpa harga' }}{{ $product->perThousand() ? ' / 1.000' : '' }}</span>
                    <x-admin.status :value="$product->status" />
                </a>
            @empty
                <p>Produk tidak ditemukan.</p>
            @endforelse
        </div>
        {{ $products->onEachSide(1)->links() }}
    </x-admin.card>
</x-admin.layout>
