<x-admin.layout title="Kalkulator harga">
    @php
        $rp = fn ($value) => $value === null ? 'Tidak tersedia' : ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.');
        $field = fn ($name) => is_scalar(old($name, $input[$name] ?? null)) ? old($name, $input[$name] ?? null) : '';
    @endphp
    <section class="portal-hero space-y-3 rounded-3xl p-6">
        <p class="text-sm font-semibold text-teal-100">Hasil perhitungan tidak mengubah harga jual</p>
        @if ($product)
            <h2 class="break-words text-xl font-bold">{{ $product->sku }} · {{ $product->name }}</h2>
            @if ($product->perThousand())<x-admin.service-rate :$product />@endif
            <p>{{ $product->environment }} · {{ $product->status }} · {{ $product->locked ? 'Dikunci' : 'Otomatis' }}</p>
            <p>{{ $product->status === 'active' ? 'Harga publik aktif' : 'Harga publik tercatat' }} {{ $rp($current) }} · Minimum katalog {{ $rp($catalogMinimum) }} · Modal pemasok prioritas {{ $rp($reference) }}</p>
            @if (!$reference)<p class="font-bold text-amber-100">Modal tidak diketahui. Isi modal secara manual untuk menghitung.</p>@endif
            <a class="inline-block underline" href="{{ route('admin.simulation') }}">Hitung tanpa SKU</a>
        @else
            <h2 class="text-xl font-bold">Tanpa SKU</h2>
            <p>Ganti angka awal dengan modal dan biaya Anda. Untuk memakai data katalog, buka detail produk lalu pilih Hitung harga SKU ini.</p>
        @endif
        <a class="inline-block underline" href="{{ route('admin.products.index') }}">Pilih produk</a>
    </section>
    <form method="POST" action="{{ url()->current() }}" autocomplete="off">
        @csrf
        <x-admin.card title="Masukan per transaksi">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @foreach (['modal' => 'Modal (Rp)', 'biaya' => 'Biaya lain (Rp)', 'minimum' => 'Margin minimum (Rp)', 'kenaikan' => 'Kenaikan modal (Rp)'] as $name => $label)
                    <x-admin.field :name="$name" :label="$label" :value="$field($name)" inputmode="numeric" maxlength="11" />
                @endforeach
            </div>
            <p class="text-sm text-slate-600">Minimum efektif memakai nilai terbesar antara masukan dan minimum katalog. H2H adalah kanal, tanpa tarif khusus.</p>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <x-admin.field name="unit" label="Satuan markup" :options="['rupiah' => 'Rupiah', 'persen' => '% dari modal']" :value="$field('unit')" />
                @foreach ($levels as $key => $label)
                    <x-admin.field :name="$key" :label="$label.($key === 'mitra' ? ' (opsional)' : '')" :value="$field($key)" :required="$key !== 'mitra'" inputmode="decimal" maxlength="11" />
                @endforeach
            </div>
            <p class="text-sm text-slate-600">Usulan = modal + markup. Gunakan rupiah bulat tanpa pemisah atau 0–100% (maksimal dua desimal, hasil dibulatkan ke atas). Ganti angka saat berganti satuan.</p>
            <button class="rounded-xl bg-indigo-700 px-5 py-3 font-bold text-white">Hitung harga</button>
            <a class="ml-3 text-sm font-semibold text-indigo-700" href="{{ url()->current() }}">Atur ulang</a>
        </x-admin.card>
    </form>
    @if ($result)
        <x-admin.card title="Hasil perhitungan terakhir">
            <p>Harga minimum aman <strong>{{ $rp($result['floor']) }}</strong> = modal + biaya + minimum efektif {{ $rp($result['minimum']) }}. Jika modal naik {{ $rp($result['rise']) }}, batas menjadi <strong>{{ $rp($result['floor'] + $result['rise']) }}</strong> dengan harga usulan tetap.</p>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($result['rows'] as $label => $row)
                    <article class="space-y-3 rounded-2xl border border-slate-200 p-4">
                        <h3 class="font-bold">{{ $label }} · Usulan {{ $rp($row['price']) }}</h3>
                        <p class="text-sm">Selisih dari harga publik {{ $row['delta'] > 0 ? '+' : '' }}{{ $rp($row['delta']) }}</p>
                        @foreach (['profit' => 'Laba bersih', 'after' => 'Laba setelah kenaikan'] as $key => $caption)
                            @php($profit = $row[$key])
                            <div @class(['rounded-xl p-3 text-sm', 'bg-rose-50 text-rose-900' => $profit < $result['minimum'], 'bg-teal-50 text-teal-900' => $profit >= $result['minimum']])>
                                {{ $caption }} · {{ $rp($profit) }}
                                <strong class="block">{{ $profit < 0 ? 'Tidak layak · Rugi' : ($profit < $result['minimum'] ? 'Tidak layak · Di bawah minimum' : 'Memenuhi margin minimum') }}</strong>
                            </div>
                        @endforeach
                    </article>
                @endforeach
            </div>
            <p class="text-sm text-slate-600">Hasil dihitung dari masukan terakhir. Status penjualan dan kesegaran data pemasok perlu diperiksa terpisah.</p>
        </x-admin.card>
    @endif
</x-admin.layout>
