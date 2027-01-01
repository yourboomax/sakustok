@props(['picker', 'categories', 'status' => false, 'bulk' => false])
@php($filters = $picker['filters'])
<form method="GET" action="{{ $bulk ? route('admin.products.bulk') : url()->current() }}" data-live-filter class="product-selector" x-data>
    <x-admin.field name="category" label="Kategori" :value="$filters['category'] ?? null" :options="['' => 'Semua kategori'] + $categories->pluck('name', 'id')->all()" :required="false"
        x-on:change="$el.form.elements.brand.value = ''; $el.form.elements.batch && ($el.form.elements.batch.value = '1'); $el.form.elements.product.value = ''" />
    <x-admin.field name="brand" label="Merek" :value="$filters['brand'] ?? null" :options="['' => 'Semua merek'] + $picker['brands']" :required="false"
        x-on:change="$el.form.elements.batch && ($el.form.elements.batch.value = '1'); $el.form.elements.product.value = ''" />
    @if (count($picker['batches']) > 1)
        <x-admin.field name="batch" label="Pilihan nomor" :options="$picker['batches']" :value="$picker['batch']" x-on:change="$el.form.elements.product.value = ''" />
    @endif
    <x-admin.field name="product" label="Produk" :value="$filters['product'] ?? null" :options="['' => $picker['choices'] ? 'Semua produk' : 'Pilih merek dahulu'] + $picker['choices']" :required="false" :disabled="!$picker['choices']" />
    @if ($status)
        <x-admin.field name="status" label="Status" :value="$filters['status'] ?? null" :options="['' => 'Semua', 'active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan']" :required="false" />
    @endif
    <x-admin.field name="q" label="Cari (opsional)" placeholder="SKU atau nama" :value="$filters['q'] ?? null" :required="false" maxlength="100" />
    <x-live-submit />
    <a href="{{ $bulk ? route('admin.products.bulk') : url()->current() }}" class="sks-secondary">Atur ulang</a>
</form>
