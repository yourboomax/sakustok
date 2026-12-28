@props(['product'])
<div class="flex min-w-0 flex-wrap items-center gap-3">
    <x-brand-logo :brand="$product->brand" :type="$product->category?->type" size="48" />
    <div class="min-w-0 flex-1">
        <p class="break-words font-bold">{{ \App\Support\ServiceBrand::product($product->name, $product->brand) }}</p>
        <p class="break-words text-sm text-slate-600">{{ $product->sku }} · {{ \App\Support\ServiceBrand::label($product->brand) }}</p>
    </div>
    <x-admin.status :value="$product->status" />
</div>
<nav aria-label="Bagian produk" class="admin-tabs">
    @foreach (['products.show' => ['Edit produk', 'layers'], 'products.mapping' => ['Seller', 'transfer'], 'simulation' => ['Hitung harga', 'calculator'], 'products.archive.form' => ['Arsipkan', 'history']] as $name => [$label, $icon])
        <a href="{{ route('admin.'.$name, $product) }}" @if (request()->routeIs('admin.'.$name)) aria-current="page" @endif><x-sks-icon :name="$icon" size="17" />{{ $label }}</a>
    @endforeach
</nav>
