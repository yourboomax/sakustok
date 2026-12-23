<x-admin.layout title="Pemetaan katalog">
    <x-admin.card title="Penawaran pemasok">
        <div class="flex flex-wrap justify-between gap-4 break-words">
            <div class="min-w-0">
                <h2 class="text-lg font-bold">{{ $offer->product_name }}</h2>
                <p class="mt-1 text-sm text-slate-600">{{ $offer->brand }} · {{ $offer->category }}</p>
                <p class="text-sm text-slate-600">{{ $offer->seller_name }} · {{ $offer->buyer_sku_code }}</p>
            </div>
            <p class="text-lg font-bold">Modal Rp{{ number_format($offer->cost, 0, ',', '.') }}</p>
        </div>
        <a href="{{ route('admin.catalog.index') }}" class="inline-block py-2 text-sm font-semibold text-indigo-700 hover:underline">Kembali ke katalog</a>
    </x-admin.card>
    <x-admin.card title="Hubungkan dengan SKU SakuStok">
        @if (\App\Services\OfferCategory::type($offer) === null)
            <p class="mb-3 text-sm text-amber-900">Kategori perlu kurasi. Buat SKU baru atau pilih SKU nonaktif yang terkunci tanpa pengaktifan otomatis.</p>
        @endif
        <form method="POST" action="{{ route('admin.catalog.store', $offer->id) }}" class="space-y-5" x-data="{ target: @js(old('target', 'new')), margin: @js(old('margin', $margin)), sent: false }" @submit="sent = true">
            @csrf
            <input type="hidden" name="version" value="{{ $offer->catalog_sync_id }}">
            <x-admin.field name="target" label="Tujuan" x-model="target" :options="['new' => 'Buat SKU baru', 'existing' => 'Tambahkan seller ke SKU yang ada']" />
            <fieldset x-show="target === 'new'" :disabled="target !== 'new'" class="space-y-4">
                <p class="text-sm leading-6 text-slate-600">Produk baru disimpan nonaktif dan terkunci sampai Anda memeriksanya. Gunakan nama dan kode internal tanpa identitas seller atau kontak pemasok.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.field name="sku" label="SKU internal" maxlength="64" :value="old('sku')" />
                    <x-admin.field name="name" label="Nama untuk member" maxlength="120" :value="old('name')" />
                    <x-admin.field name="brand" label="Merek publik" maxlength="100" :value="old('brand')" />
                    <x-admin.field name="category_id" label="Kategori internal" :value="old('category_id')" :options="['' => 'Pilih kategori'] + $categories" />
                    <x-admin.field name="needs_zone" label="Zone ID" :options="[0 => 'Tidak perlu', 1 => 'Wajib']" :value="old('needs_zone')" />
                    <x-admin.field name="margin" label="Margin minimum (Rp)" type="number" x-model.number="margin" min="0" max="1000000000" :value="$margin" />
                </div>
                <p class="rounded-xl bg-indigo-50 p-4 font-semibold text-indigo-900" aria-live="polite">Harga jual awal <span x-text="'Rp' + ({{ (int) $offer->cost }} + Number(margin || 0)).toLocaleString('id-ID')"></span></p>
            </fieldset>
            <fieldset x-cloak x-show="target === 'existing'" :disabled="target !== 'existing'" class="space-y-4">
                <p class="text-sm leading-6 text-slate-600">Pastikan merek, nominal dan format tujuan identik. Seller ditambahkan pada prioritas terakhir tanpa mengubah harga atau status produk yang ada.</p>
                <x-admin.field name="existing_sku" label="SKU internal yang sudah ada" :value="old('existing_sku')" maxlength="64" />
            </fieldset>
            <x-admin.field name="password" type="password" label="Kata sandi admin" />
            <x-admin.button x-bind:disabled="sent">Simpan pemetaan</x-admin.button>
        </form>
    </x-admin.card>
</x-admin.layout>
