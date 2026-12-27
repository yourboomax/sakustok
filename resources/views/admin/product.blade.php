<x-admin.layout :title="$product?->sku ?? 'Tambah produk'">
    <x-admin.card title="Katalog dan harga jual">
        @if ($product)
            <a class="inline-block font-semibold text-indigo-700 underline" href="{{ route('admin.simulation', $product) }}">Simulasi harga SKU ini</a>
        @endif
        <p class="text-sm text-slate-600">Buat produk nonaktif, tambahkan kode seller dan margin, lalu aktifkan setelah pemetaan tersedia. Status Nonaktif yang Anda simpan tetap berlaku saat stok kembali. Kunci SKU untuk mempertahankan harga dan status selama sinkronisasi pemasok.</p>
        @if ($product?->resume_on_sync)
            <p class="mt-2 text-sm text-amber-900">Produk ini menunggu stok. Menyimpan status Nonaktif akan menghentikan pengaktifan otomatis.</p>
        @endif
        <form method="POST" action="{{ route('admin.products.save', $product ? [$product] : []) }}" class="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @csrf
            @unless ($product)<x-admin.field name="sku" label="SKU internal" :value="old('sku')" maxlength="64" />@endunless
            <x-admin.field name="name" label="Nama produk" :value="old('name', $product?->name)" />
            <x-admin.field name="brand" label="Merek" :value="old('brand', $product?->brand)" />
            <x-admin.field name="category_id" label="Kategori" :options="['' => 'Pilih kategori'] + $categories->pluck('name', 'id')->all()" :value="old('category_id', $product?->category_id)" />
            <x-admin.field name="needs_zone" label="Zona tujuan" :options="[0 => 'Tidak perlu', 1 => 'Wajib']" :value="(int) $product?->needs_zone" />
            <x-admin.field name="input_profile" label="Format ID tujuan" :options="['' => 'Otomatis sesuai brand'] + \App\Support\ProductInputProfile::destinationOptions()" :value="old('input_profile', $product?->input_profile)" :required="false" />
            <x-admin.field name="zone_profile" label="Format zona / server" :options="['' => 'Otomatis sesuai brand'] + \App\Support\ProductInputProfile::zoneOptions()" :value="old('zone_profile', $product?->zone_profile)" :required="false" />
            <x-admin.field name="zone_label" label="Label zona / server" :value="old('zone_label', $product?->zone_label)" maxlength="40" :required="false" />
            @foreach (['description' => ['Deskripsi produk', 1000], 'notes' => ['Catatan untuk pembeli', 500]] as $field => [$label, $limit])
                <label class="block min-w-0 text-sm font-semibold text-slate-800">
                    {{ $label }} (teks polos, maks. {{ $limit }} karakter)
                    <textarea name="{{ $field }}" rows="3" maxlength="{{ $limit }}" class="mt-2 block w-full rounded-xl border-slate-300 text-sm font-normal">{{ old($field, $product?->{$field}) }}</textarea>
                </label>
            @endforeach
            <x-admin.field name="process_estimate" type="number" label="Estimasi proses (menit)" :value="old('process_estimate', $product?->process_estimate)" min="1" max="65535" :required="false" />
            <x-admin.field name="price" type="number" label="Harga jual (Rp)" :value="old('price', $product?->price?->price)" min="1" />
            <x-admin.field name="min_margin" type="number" label="Margin minimum (Rp)" :value="old('min_margin', $product?->price?->min_margin ?? $margin)" min="0" />
            <x-admin.field name="status" label="Status" :options="$product ? ['inactive' => 'Nonaktif', 'active' => 'Aktif', 'disturbed' => 'Gangguan'] : ['inactive' => 'Nonaktif']" :value="$product?->status" />
            <x-admin.field name="locked" label="Kunci SKU" :options="[1 => 'Kunci manual', 0 => 'Ikuti sinkronisasi']" :value="(int) ($product?->locked ?? true)" />
            <x-admin.button>Simpan produk</x-admin.button>
        </form>
    </x-admin.card>
    @if ($product)
        <x-admin.card title="Seller dan prioritas pemrosesan">
            <p class="text-sm text-slate-600">Urutan terpilih: Digiflazz lebih dulu, kemudian prioritas terkecil dan modal terendah. VIP Payment hanya dipakai saat tidak ada seller Digiflazz yang layak. Seller yang melampaui batas margin, sedang diblokir, atau tidak aktif tak akan dipilih.</p>
            @foreach ($product->sellers as $seller)
                <details class="border-t py-3">
                    <summary class="cursor-pointer list-none break-all text-sm font-semibold text-indigo-800">{{ collect([$seller->priority, \App\Services\Suppliers\SupplierRegistry::LABELS[$seller->supplier] ?? $seller->supplier, $seller->seller_name ?? 'Tanpa nama seller', $seller->buyer_sku_code])->unique()->implode(' · ') }} · Modal Rp{{ number_format($seller->cost, 0, ',', '.') }} · {{ $seller->is_blocked ? 'Diblokir' : ($seller->is_active ? 'Aktif' : 'Tidak aktif') }}@if ($seller->score) · Skor {{ $seller->score->score }}/1000 ({{ $seller->score->successes }}/{{ $seller->score->attempts }} sukses)@endif</summary>
                    <x-admin.seller :product="$product" :seller="$seller" />
                </details>
            @endforeach
            <details class="border-t py-4"><summary class="cursor-pointer font-bold text-indigo-800">Tambah seller</summary><x-admin.seller :product="$product" /></details>
        </x-admin.card>
        <x-admin.card><x-admin.seller-logs :product="$product" :logs="$sellerLogs" /></x-admin.card>
        <x-admin.card title="Arsip produk">
            <p class="text-sm text-slate-600">Produk hilang dari katalog dan tidak bisa dibeli. Riwayat, harga, dan seller tetap tersimpan.</p>
            <form method="POST" action="{{ route('admin.products.archive', $product) }}" class="space-y-3">
                @csrf
                <x-admin.field name="reason" label="Alasan pengarsipan" maxlength="500" :value="old('reason')" />
                <button class="min-h-11 rounded-xl bg-rose-700 px-4 text-sm font-bold text-white">Arsipkan produk</button>
            </form>
        </x-admin.card>
    @endif
</x-admin.layout>
