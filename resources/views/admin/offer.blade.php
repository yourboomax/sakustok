<x-admin.layout title="Pemetaan katalog">
    @php($format = \App\Support\ProductInputProfile::forSupplier($offer->source, $offer->brand))
    <x-admin.card title="Penawaran pemasok">
        <div class="flex flex-wrap justify-between gap-4 break-words">
            <div class="min-w-0">
                <h2 class="text-lg font-bold">{{ $offer->product_name }}</h2>
                <p class="mt-1 text-sm text-slate-600">{{ $offer->brand }} · {{ $offer->category }}</p>
                <p class="text-sm text-slate-600">{{ collect([\App\Services\Suppliers\SupplierRegistry::LABELS[$offer->source] ?? $offer->source, $offer->seller_name, $offer->buyer_sku_code])->unique()->implode(' · ') }}</p>
            </div>
            <p class="text-lg font-bold">Modal Rp{{ number_format($offer->cost, 0, ',', '.') }}</p>
        </div>
        <a href="{{ route('admin.catalog.index', ['source' => $offer->source]) }}" class="inline-block py-2 text-sm font-semibold text-indigo-700 hover:underline">Kembali ke katalog</a>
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
                    @if ($format)
                        <div class="text-sm">
                            <p class="font-semibold text-slate-800">Format tujuan</p>
                            <p class="mt-2 leading-6 text-slate-600">Dipilih otomatis: {{ \App\Support\ProductInputProfile::DESTINATION_PROFILES[$format['input_profile']]['field'] }}{{ $format['zone_label'] ? ', lalu '.mb_strtolower($format['zone_label']) : '' }}.</p>
                            <input type="hidden" name="needs_zone" value="{{ (int) $format['needs_zone'] }}">
                        </div>
                    @else
                        <x-admin.field name="needs_zone" label="Zone ID" :options="[0 => 'Tidak perlu', 1 => 'Wajib']" :value="old('needs_zone')" />
                    @endif
                    <x-admin.field name="margin" label="Margin minimum (Rp)" type="number" x-model.number="margin" min="0" max="1000000000" :value="$margin" />
                </div>
                <p class="rounded-xl bg-indigo-50 p-4 font-semibold text-indigo-900" aria-live="polite">Harga jual awal <span x-text="'Rp' + ({{ (int) $offer->cost }} + Number(margin || 0)).toLocaleString('id-ID')"></span></p>
            </fieldset>
            <fieldset x-cloak x-show="target === 'existing'" :disabled="target !== 'existing'" class="space-y-4">
                <p class="text-sm leading-6 text-slate-600">Pastikan merek, nominal dan format tujuan identik. Seller ditambahkan pada prioritas terakhir tanpa mengubah harga atau status produk yang ada.</p>
                <x-admin.field name="existing_sku" label="SKU internal yang sudah ada" :value="old('existing_sku')" maxlength="64" />
                @if ($offer->source !== \App\Services\Suppliers\SupplierRegistry::OMNISAKU)
                    <label class="flex items-start gap-3 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-950">
                        <input type="checkbox" name="equivalent" value="1" @checked(old('equivalent')) class="mt-1 rounded border-slate-300">
                        <span>Saya sudah mencocokkan merek, nominal, wilayah dan format tujuan dengan SKU ini. Wajib dicentang bila SKU sudah memakai pemasok lain. Digiflazz tetap didahulukan, VIP hanya dipakai saat Digiflazz tidak tersedia atau gagal pasti.</span>
                    </label>
                @endif
            </fieldset>
            <x-admin.field name="password" type="password" label="Kata sandi admin" />
            <x-admin.button x-bind:disabled="sent">Simpan pemetaan</x-admin.button>
        </form>
    </x-admin.card>
</x-admin.layout>
