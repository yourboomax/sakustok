<x-admin.layout title="Kategori">
    <x-admin.card title="Buat kategori"><x-admin.category /></x-admin.card>
    <x-admin.card title="Kategori yang ada">
        <div class="divide-y">
            @forelse ($categories as $category)
                <section class="py-4" aria-label="{{ $category->name }}">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <h3 class="flex items-center gap-2 font-bold"><x-category-icon :type="$category->type === 'ppob' ? 'listrik' : $category->type" :size="24" />{{ $category->name }}</h3>
                        <a class="font-semibold text-indigo-700 hover:underline" href="{{ route('admin.products.index', ['category' => $category->id]) }}">{{ number_format($category->total, 0, ',', '.') }} produk</a>
                    </div>
                    <x-admin.category :category="$category" />
                </section>
            @empty<p class="py-4 text-sm text-slate-600">Belum ada kategori.</p>@endforelse
        </div>
    </x-admin.card>
</x-admin.layout>
