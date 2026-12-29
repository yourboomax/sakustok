<x-admin.layout title="Aksi massal produk">
    <x-admin.card>
        <x-admin.filter label="SKU, merek, atau nama" :statuses="['active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan']" :categories="$categories">
            <p class="max-w-sm self-center text-xs text-slate-600">Centang produk, isi markup atau status, lalu pratinjau sebelum menyimpan.</p>
        </x-admin.filter>
    </x-admin.card>

    <form method="POST" action="{{ route('admin.products.bulk.preview') }}" class="space-y-5">
        @csrf
        @foreach (['q', 'status', 'category'] as $filter)
            @if (request($filter))<input type="hidden" name="{{ $filter }}" value="{{ request($filter) }}">@endif
        @endforeach
        <x-admin.card title="Pilih produk pada hasil filter ini">
            @if ($products->count() > \App\Services\AdminBulkCatalog::MAX_SELECTION)
                <p class="mb-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-950">Hasil filter lebih dari {{ \App\Services\AdminBulkCatalog::MAX_SELECTION }} produk. Persempit filter terlebih dahulu; hanya {{ \App\Services\AdminBulkCatalog::MAX_SELECTION }} produk pertama yang ditampilkan.</p>
            @endif
            <label class="mb-3 flex items-center gap-2 text-sm font-semibold">
                <input type="checkbox" data-select-all> Pilih semua {{ $products->count() }} produk hasil filter ini
            </label>
            <div class="divide-y">
                @forelse ($products as $product)
                    <label class="grid cursor-pointer items-center gap-2 rounded-xl p-3 text-sm hover:bg-indigo-50 sm:grid-cols-[auto_1.5fr_1fr_auto]">
                        <input type="checkbox" name="product_ids[]" value="{{ $product->id }}" data-product @checked(in_array($product->id, array_map('intval', old('product_ids', $input['product_ids'] ?? [])), true))>
                        <div class="min-w-0"><strong class="break-words text-indigo-800">{{ $product->sku }} · {{ $product->name }}</strong><p>{{ $product->brand }} · {{ $product->category?->name }}</p></div>
                        <div>Rp{{ number_format($product->price?->price ?? 0, 0, ',', '.') }}{{ $product->perThousand() ? ' / 1.000' : '' }}<p class="text-slate-600">{{ $product->sellers->count() }} seller</p></div>
                        <x-admin.status :value="$product->status" />
                    </label>
                @empty
                    <p>Belum ada produk yang sesuai filter.</p>
                @endforelse
            </div>
            <p class="mt-3 text-xs text-slate-600">Aksi massal hanya berlaku untuk produk yang dicentang dari hasil filter yang sedang tampil.</p>
        </x-admin.card>

        <x-admin.card title="Perubahan yang diterapkan">
            <div class="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <x-admin.field name="markup_type" label="Jenis markup" :options="['' => 'Tanpa markup', 'nominal' => 'Nominal (Rp)', 'percent' => 'Persen (%)']" :value="old('markup_type', $input['markup_type'] ?? '')" :required="false" />
                <x-admin.field name="markup_value" type="number" label="Nilai markup" :value="old('markup_value', $input['markup_value'] ?? '')" :required="false" />
                <x-admin.field name="status" label="Status baru" :options="['' => 'Biarkan status', 'active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan']" :value="old('status', $input['status'] ?? '')" :required="false" />
                <x-admin.field name="password" type="password" label="Kata sandi admin (untuk menyimpan)" :required="false" autocomplete="current-password" />
            </div>
            <p class="text-xs text-slate-600">Nilai negatif menurunkan harga. Produk yang akan aktif tidak boleh dijual di bawah modal seller termurah ditambah marginnya. SKU yang harganya otomatis kembali mengikuti menu Atur margin saat katalog diperbarui.</p>
            <div class="mt-3 flex flex-wrap gap-3">
                <x-admin.button>Pratinjau</x-admin.button>
            </div>
        </x-admin.card>
    </form>

    @if ($preview)
        <x-admin.card title="Pratinjau perubahan">
            <div class="grid gap-3 text-sm sm:grid-cols-4">
                <p><strong class="block text-2xl">{{ $preview['rows']->count() }}</strong> produk terpilih</p>
                <p><strong class="block text-2xl">{{ $preview['changes'] }}</strong> berubah</p>
                <p class="{{ $preview['violations'] ? 'text-rose-900' : '' }}"><strong class="block text-2xl">{{ $preview['violations'] }}</strong> di bawah modal + margin</p>
                <p class="{{ $preview['blocked'] ? 'text-amber-900' : '' }}"><strong class="block text-2xl">{{ $preview['blocked'] }}</strong> belum bisa diaktifkan</p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b"><th class="p-2">SKU</th><th class="p-2">Harga lama</th><th class="p-2">Harga baru</th><th class="p-2">Batas modal + margin</th><th class="p-2">Status</th><th class="p-2">Catatan</th></tr></thead>
                    <tbody>
                        @foreach ($preview['rows'] as $row)
                            <tr class="border-b align-top">
                                <td class="p-2"><strong class="text-indigo-800">{{ $row['sku'] }}</strong><p class="text-slate-600">{{ $row['name'] }}</p></td>
                                <td class="p-2 tabular-nums">Rp{{ number_format($row['old_price'], 0, ',', '.') }}</td>
                                <td class="p-2 tabular-nums {{ $row['new_price'] !== $row['old_price'] ? 'font-bold' : '' }}">Rp{{ number_format($row['new_price'], 0, ',', '.') }}</td>
                                <td class="p-2 tabular-nums">{{ $row['floor'] === null ? 'Tanpa seller' : 'Rp'.number_format($row['floor'], 0, ',', '.') }}</td>
                                <td class="p-2">{{ $row['old_status'] }} → <x-admin.status :value="$row['new_status']" /></td>
                                <td class="p-2">
                                    @if ($row['price_invalid'])<span class="font-bold text-rose-900">Ditolak: harga harus Rp1 sampai Rp10.000.000.000</span>
                                    @elseif ($row['violation'])<span class="font-bold text-rose-900">Ditolak: di bawah modal + margin</span>
                                    @elseif ($row['blocked'])<span class="font-bold text-amber-900">{{ $row['product']->category_id === null ? 'Pilih kategori di detail produk' : 'Tanpa seller aktif, tidak bisa diaktifkan' }}</span>
                                    @elseif ($row['cancel_resume'] && $row['new_status'] === 'inactive')<span class="text-amber-900">Tetap nonaktif saat stok kembali</span>
                                    @elseif ($row['new_price'] === $row['old_price'] && $row['new_status'] === $row['old_status'])<span class="text-slate-500">Tidak berubah</span>
                                    @else<span class="text-emerald-800">Siap disimpan</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form method="POST" action="{{ route('admin.products.bulk.apply') }}" class="mt-4">
                @csrf
                @foreach ($input['product_ids'] ?? [] as $id)<input type="hidden" name="product_ids[]" value="{{ $id }}">@endforeach
                @foreach (['markup_type', 'markup_value', 'status'] as $key)
                    @if ($input[$key] ?? null !== null)<input type="hidden" name="{{ $key }}" value="{{ $input[$key] }}">@endif
                @endforeach
                <x-admin.field name="password" type="password" label="Ulangi kata sandi admin untuk menyimpan" autocomplete="current-password" />
                <x-admin.button :disabled="$preview['violations'] > 0 || $preview['changes'] === 0">Simpan perubahan</x-admin.button>
                @if ($preview['violations'] > 0)<p class="mt-2 text-sm font-semibold text-rose-900">Perbaiki atau nonaktifkan produk yang melanggar sebelum menyimpan.</p>@endif
            </form>
        </x-admin.card>
    @endif
    <script>
        document.addEventListener('change', (event) => {
            if (event.target.matches('[data-select-all]')) {
                const checked = event.target.checked;
                document.querySelectorAll('[data-product]').forEach((box) => { box.checked = checked; });
            }
        });
    </script>
</x-admin.layout>
