@php($categories = \App\Actions\MemberPanel::CATEGORIES)
@php($isFrozen = auth()->user()->isFrozen())
<x-app-layout title="Daftar harga">
    <x-member-page heading="Daftar harga" description="Harga jual untuk akun Anda. Diperbarui otomatis mengikuti harga pemasok.">
        <x-slot:actions>
            @unless ($isFrozen)
                <a href="{{ route('client.csv') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50">Unduh CSV</a>
            @endunless
        </x-slot:actions>
        <section class="member-card space-y-4">
            <div class="flex flex-wrap gap-4 text-sm font-semibold text-indigo-700">
                <a class="inline-flex min-h-11 items-center rounded-xl bg-indigo-50 px-4" href="{{ route('prices.index', ['favorit' => 1]) }}">Favorit saya</a>
                <a class="inline-flex min-h-11 items-center underline" href="{{ route('prices.index') }}">Atur ulang filter</a>
            </div>
            @if (request()->boolean('favorit'))<h2 class="font-bold">Favorit saya</h2>@endif
            <nav aria-label="Kategori" class="flex flex-wrap gap-x-1 border-b border-slate-200">
                <a href="{{ route('prices.index', request()->only('q', 'favorit')) }}" @class(['min-h-11 shrink-0 border-b-2 px-4 py-3 text-sm font-semibold', 'border-indigo-700 text-indigo-800' => ! request('kategori'), 'border-transparent text-slate-600 hover:text-indigo-800' => request('kategori')])>Semua</a>
                @foreach ($categories as $type => $label)
                    <a href="{{ route('prices.index', ['kategori' => $type] + request()->only('q', 'favorit')) }}" @class(['min-h-11 shrink-0 border-b-2 px-4 py-3 text-sm font-semibold', 'border-indigo-700 text-indigo-800' => request('kategori') === $type, 'border-transparent text-slate-600 hover:text-indigo-800' => request('kategori') !== $type])>{{ $label }} <span class="text-xs text-slate-500">({{ $counts[$type] ?? 0 }})</span></a>
                @endforeach
            </nav>
            <form method="GET" class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
                @if (request()->boolean('favorit'))<input type="hidden" name="favorit" value="1">@endif
                @if (request('kategori'))<input type="hidden" name="kategori" value="{{ request('kategori') }}">@endif
                <label class="block text-sm font-semibold">Layanan
                    <select name="brand" class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                        <option value="">- Semua layanan -</option>
                        @foreach ($brands as $brand)<option value="{{ $brand }}" @selected(request('brand') === $brand)>{{ $brand }}</option>@endforeach
                    </select>
                </label>
                <label class="block text-sm font-semibold">Cari kode atau nama produk
                    <x-text-input type="search" name="q" class="mt-2 min-h-11 w-full" maxlength="64" :value="request('q')" placeholder="Kode atau nama produk" />
                </label>
                <x-primary-button class="min-h-11">Tampilkan</x-primary-button>
            </form>
            <p class="text-sm text-slate-600">{{ number_format($products->total(), 0, ',', '.') }} produk ditemukan.</p>
            @unless ($ordersEnabled)
                <p class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">Pembelian belum tersedia. Harga tetap ditampilkan sebagai acuan.</p>
            @endunless
            <div class="divide-y text-sm">
                <div class="hidden grid-cols-[1fr_1.8fr_1fr_auto] gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500 sm:grid">
                    <span>Kode</span><span>Produk</span><span class="text-right">Harga</span><span>Status</span>
                </div>
                @forelse ($products as $product)
                    <div class="grid grid-cols-2 gap-x-3 gap-y-1 py-3 sm:grid-cols-[1fr_1.8fr_1fr_auto] sm:items-center">
                        <span class="break-all font-mono text-xs sm:text-sm">{{ $product['sku'] }}</span>
                        <span class="min-w-0 break-words"><strong>{{ $product['name'] }}</strong><span class="block text-xs text-slate-600">{{ $product['brand'] }}</span><x-product-info :product="$product" /></span>
                        <strong class="tabular-nums sm:text-right">Rp{{ number_format($product['price'], 0, ',', '.') }}</strong>
                        <span @class(['inline-flex rounded-lg px-2 py-1 text-xs font-semibold', 'bg-teal-50 text-teal-900' => $product['status'] === 'active', 'bg-slate-100 text-slate-700' => $product['status'] !== 'active'])>{{ $product['status'] === 'active' ? 'Tersedia' : 'Belum dapat dipesan' }}</span>
                        @unless ($isFrozen)
                            <form method="POST" action="{{ route('prices.favorite') }}" class="col-span-full flex flex-wrap items-center justify-end gap-3">
                                @csrf
                                <input type="hidden" name="sku" value="{{ $product['sku'] }}">
                                <button name="save" value="{{ $product['favorite'] ? 0 : 1 }}" class="min-h-11 rounded-lg px-3 font-semibold text-indigo-800 ring-1 ring-indigo-200">
                                    {{ $product['favorite'] ? 'Hapus dari favorit' : 'Simpan favorit' }}<span class="sr-only"> {{ $product['name'] }}</span>
                                </button>
                                @if ($product['status'] === 'active')
                                    <a class="inline-flex min-h-11 items-center rounded-lg bg-indigo-700 px-5 font-bold text-white" href="{{ route('orders.create', ['sku' => $product['sku']]) }}#nominal">Beli<span class="sr-only"> {{ $product['name'] }}</span></a>
                                @endif
                            </form>
                        @endunless
                    </div>
                @empty
                    <p class="py-4 text-slate-600">{{ request()->boolean('favorit') ? 'Tidak ada favorit yang cocok. Ubah filter untuk melihat produk lain.' : 'Belum ada produk pada pilihan ini. Coba nama atau SKU lain.' }}</p>
                @endforelse
            </div>
            {{ $products->links() }}
        </section>
    </x-member-page>
</x-app-layout>
