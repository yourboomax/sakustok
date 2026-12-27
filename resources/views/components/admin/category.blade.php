@props(['category' => null])
<form method="POST" action="{{ route('admin.categories.save', $category ? [$category] : []) }}" class="mt-3 grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-4">
    @csrf
    <x-admin.field name="name" label="Nama" :value="$category?->name" maxlength="80" />
    <x-admin.field name="slug" label="Slug" :value="$category?->slug" maxlength="80" />
    <x-admin.field name="type" label="Jenis" :value="$category?->type" :options="['game' => 'Game', 'pulsa' => 'Pulsa', 'data' => 'Data', 'voucher' => 'Voucher', 'ppob' => 'PPOB', 'streaming' => 'Streaming', 'social' => 'Sosial Media', 'digital' => 'Produk digital']" />
    <x-admin.button>Simpan kategori</x-admin.button>
</form>
