<x-admin.layout :title="$product ? 'Edit '.$product->sku : 'Tambah produk'">
    <x-slot:actions><a class="sks-secondary" href="{{ route('admin.products.index') }}">Daftar produk</a></x-slot:actions>
    @if ($product)<x-admin.card><x-admin.product-tabs :$product /></x-admin.card>@endif
    @if ($product?->resume_on_sync)
        <p class="rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-950">Produk ini menunggu stok. Menyimpan status Nonaktif akan menghentikan pengaktifan otomatis.</p>
    @endif
    <form method="POST" action="{{ route('admin.products.save', $product ? [$product] : []) }}" class="space-y-5"
          x-data="{ locked: @js((string) old('locked', (int) ($product?->locked ?? true))), priced: @js($product?->price !== null) }">
        @csrf
        <x-admin.card title="Harga dan status">
            @if ($product?->perThousand())<x-admin.service-rate :$product />@endif
            @if ($product)
                <x-admin.price-pair :price="$product->price" :per="$product->perThousand()" />
                <p class="text-sm leading-6 text-slate-600">
                    @if ($rates)
                        Margin merek ini Basic {{ \App\Services\H2hPricing::label($rates['basic_bps']) }}, Spesial {{ \App\Services\H2hPricing::label($rates['special_bps']) }}.
                    @else
                        Persentase margin merek ini belum diatur.
                    @endif
                    <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.pricing.index', ['brand' => $product->brand]) }}">Atur margin</a>
                </p>
            @endif
            <div class="grid items-end gap-4 sm:grid-cols-3">
                <x-admin.field name="locked" label="Cara menentukan harga" :options="[0 => 'Otomatis dari margin', 1 => 'Harga manual (dikunci)']" :value="(int) ($product?->locked ?? true)" x-model="locked" />
                <x-admin.field name="price" type="number" label="Harga jual Basic (Rp)" :value="old('price', $product?->price?->price)" min="1" x-bind:readonly="priced && locked !== '1'" x-bind:class="{ 'bg-slate-100 text-slate-600': priced && locked !== '1' }" />
                <x-admin.field name="status" label="Status" :options="$product ? ['inactive' => 'Nonaktif', 'active' => 'Aktif', 'disturbed' => 'Gangguan'] : ['inactive' => 'Nonaktif']" :value="old('status', $product?->status)" />
            </div>
            <p class="text-sm leading-6 text-slate-600" x-text="locked === '1' ? 'Harga dan status tetap seperti yang Anda isi. Harga tidak boleh di bawah modal.' : 'Harga dihitung dari modal dan margin, lalu mengikuti perubahan modal pemasok. Pilih Harga manual untuk mengisi sendiri.'"></p>
        </x-admin.card>
        <x-admin.card title="Informasi produk">
            <div class="grid items-end gap-4 sm:grid-cols-2">
                @unless ($product)<x-admin.field name="sku" label="SKU internal" :value="old('sku')" maxlength="64" />@endunless
                <x-admin.field name="name" label="Nama produk" :value="old('name', $product?->name)" />
                <x-admin.field name="brand" label="Merek" :value="old('brand', $product?->brand)" />
                <x-admin.field name="category_id" label="Kategori" :options="['' => 'Pilih kategori'] + $categories->pluck('name', 'id')->all()" :value="old('category_id', $product?->category_id)" />
                <x-admin.field name="process_estimate" type="number" label="Estimasi proses (menit)" :value="old('process_estimate', $product?->process_estimate)" min="1" max="65535" :required="false" />
                @foreach (['description' => ['Deskripsi produk', 1000], 'notes' => ['Catatan untuk pembeli', 500]] as $field => [$label, $limit])
                    <label class="block min-w-0 text-sm font-semibold text-slate-800">
                        {{ $label }} (teks polos, maks. {{ $limit }} karakter)
                        <textarea name="{{ $field }}" rows="3" maxlength="{{ $limit }}" class="mt-2 block w-full rounded-xl border-slate-300 text-sm font-normal">{{ old($field, $product?->{$field}) }}</textarea>
                    </label>
                @endforeach
            </div>
        </x-admin.card>
        <x-admin.card title="Data tujuan pembeli">
            <div class="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-admin.field name="input_profile" label="Format ID tujuan" :options="['' => 'Otomatis sesuai brand'] + \App\Support\ProductInputProfile::destinationOptions()" :value="old('input_profile', $product?->input_profile)" :required="false" />
                <x-admin.field name="needs_zone" label="Zona tujuan" :options="[0 => 'Tidak perlu', 1 => 'Wajib']" :value="(int) old('needs_zone', $product?->needs_zone)" />
                <x-admin.field name="zone_profile" label="Format zona / server" :options="['' => 'Otomatis sesuai brand'] + \App\Support\ProductInputProfile::zoneOptions()" :value="old('zone_profile', $product?->zone_profile)" :required="false" />
                <x-admin.field name="zone_label" label="Label zona / server" :value="old('zone_label', $product?->zone_label)" maxlength="40" :required="false" />
            </div>
        </x-admin.card>
        <x-admin.button>Simpan produk</x-admin.button>
    </form>
</x-admin.layout>
