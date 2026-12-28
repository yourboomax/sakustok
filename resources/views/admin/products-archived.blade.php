<x-admin.layout title="Arsip produk" description="Produk di sini tidak tampil di katalog dan tidak bisa dibeli.">
    <x-slot:actions><a class="sks-secondary" href="{{ route('admin.products.index') }}"><x-sks-icon name="layers" size="17" />Daftar produk</a></x-slot:actions>
    <x-admin.card>
        <x-admin.filter label="SKU, merek, atau nama" :categories="$categories" />
        <div class="divide-y">
            @forelse ($products as $product)
                <form action="{{ route('admin.products.restore', $product->id) }}" method="POST" class="flex flex-wrap items-center justify-between gap-3 py-4 text-sm">
                    @csrf
                    <div class="flex min-w-0 flex-1 items-center gap-3">
                        <x-brand-logo :brand="$product->brand" :type="$product->category?->type" size="44" />
                        <div class="min-w-0 break-words">
                            <strong>{{ $product->sku }} &middot; {{ $product->name }}</strong>
                            <p class="text-slate-600">Diarsipkan {{ $product->deleted_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                        </div>
                    </div>
                    <button class="sks-secondary">Pulihkan produk</button>
                </form>
            @empty<p class="py-4 text-sm text-slate-600">Belum ada produk yang diarsipkan.</p>@endforelse
        </div>
        {{ $products->links() }}
    </x-admin.card>
</x-admin.layout>
