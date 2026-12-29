<x-admin.layout title="Katalog pemasok">
    @php($number = fn ($value) => number_format((int) $value, 0, ',', '.'))
    <section class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-6 sm:p-8">
        <div class="max-w-lg">
            <p class="text-sm font-semibold text-teal-100">{{ ['vip' => 'Pelengkap · VIP Payment', 'omnisaku' => count($sources) === 1 ? 'Semua produk · Omnisaku' : 'Produk digital · Omnisaku'][$source] ?? 'Prabayar · Digiflazz Buyer' }}</p>
            <h2 class="mt-2 text-2xl font-bold">Sinkronisasi produk dan harga</h2>
            @if ($source === 'vip')
                <p class="mt-2 text-sm leading-6 text-indigo-50">Dipakai hanya untuk layanan yang tidak tersedia di Digiflazz, atau sebagai cadangan paket yang sudah dicocokkan. Layanan yang meminta kata sandi pelanggan tidak ditampilkan.</p>
            @elseif ($source === 'omnisaku')
                <p class="mt-2 text-sm leading-6 text-indigo-50">Modal sama persis dengan modal Omnisaku, tanpa margin antaraplikasi. Harga jual ke member ditentukan di panel ini. Untuk sosial media, modal, harga, dan margin berlaku per 1.000 unit.</p>
            @endif
            <p class="mt-2 text-sm leading-6 text-indigo-50">Harga jual otomatis mengikuti modal seller prioritas dan persentase di menu Atur margin. SKU terkunci mempertahankan harga manual. {{ $source === 'omnisaku' && count($sources) === 1 ? 'Paket baru langsung mendapat SKU.' : 'Produk baru harus dipetakan dahulu.' }}</p>
        </div>
        <form method="POST" action="{{ route('admin.catalog.sync') }}" x-data="{ busy: false }" @submit="busy = true">
            @csrf
            <input type="hidden" name="source" value="{{ $source }}">
            <button type="submit" @disabled(!$ready) :disabled="busy || @js(!$ready)" class="min-h-12 rounded-xl bg-teal-200 px-5 py-3 font-bold text-slate-950 hover:bg-teal-100 disabled:cursor-not-allowed disabled:bg-slate-300">
                <span x-show="!busy">Tarik harga {{ $sources[$source] ?? 'pemasok' }}</span>
                <span x-cloak x-show="busy" role="status">Menyinkronkan…</span>
            </button>
        </form>
    </section>
    @if (count($sources) > 1)
        <nav aria-label="Sumber katalog" class="flex flex-wrap gap-2">
            @foreach ($sources as $key => $label)
                <a href="{{ route('admin.catalog.index', ['source' => $key]) }}" @if ($source === $key) aria-current="page" @endif
                    @class(['rounded-xl px-4 py-3 text-sm font-bold', 'bg-indigo-700 text-white' => $source === $key, 'bg-white text-indigo-900 ring-1 ring-indigo-100' => $source !== $key])>{{ $label }}</a>
            @endforeach
        </nav>
    @endif
    <a href="{{ route('admin.catalog.review') }}" class="inline-block py-3 font-semibold text-indigo-800 underline">Periksa kategori PPOB lama</a>
    @if (!$ready)
        <p class="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">Username dan API key belum lengkap di konfigurasi server. Jangan masukkan kunci melalui halaman ini.</p>
    @elseif ($source === 'omnisaku')
        <p class="text-sm leading-6 text-slate-600">Katalog diperiksa otomatis setiap 10 menit. {{ count($sources) === 1 ? 'Paket baru langsung aktif dengan margin bawaan. Paket yang wilayah atau format tujuannya belum pasti tidak dijual.' : 'Produk baru disimpan nonaktif sampai Anda memeriksa harganya.' }} Bila katalog tidak diperbarui selama {{ \App\Services\Suppliers\SupplierRegistry::FRESH_MINUTES }} menit, pesanan baru ditutup otomatis.</p>
    @elseif ($source === 'vip')
        <p class="text-sm leading-6 text-slate-600">Sinkronisasi otomatis setiap 30 menit, dibatasi satu kali per lima menit karena akunnya dipakai bersama Omnisaku. Bila katalog tidak diperbarui selama {{ \App\Services\Suppliers\SupplierRegistry::FRESH_MINUTES }} menit, pesanan baru untuk pemasok ini ditutup otomatis.</p>
    @else
        <p class="text-sm leading-6 text-slate-600">Penarikan resmi dibatasi satu kali per lima menit. Sinkronisasi otomatis dijadwalkan setiap 30 menit. Pembelian tetap nonaktif sampai konfigurasi transaksi dan callback resmi diverifikasi.</p>
    @endif
    @if ($unmapped > 0 && $source !== 'vip')
        <x-admin.card title="Impor semua produk">
            <p class="text-sm leading-6 text-slate-600">{{ number_format($unmapped, 0, ',', '.') }} penawaran tersedia belum menjadi produk. Harga awal mengikuti menu Atur margin. Merek yang belum punya persentase memakai tambahan rupiah di bawah. Hanya produk dengan kategori dan aturan input yang dikenali dapat langsung aktif. Kategori asing dan eSIM disimpan nonaktif dan terkunci. Pilih kategori dan periksa tujuan serta harga di detail produk sebelum mengaktifkannya.</p>
            <form method="POST" action="{{ route('admin.catalog.import_all') }}" class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto]" x-data="{ busy: false }" @submit="busy = true">
                @csrf
                <input type="hidden" name="source" value="{{ $source }}">
                <x-admin.field name="margin" label="Tambahan tanpa persentase (Rp)" type="number" min="0" max="1000000000" :value="old('margin', $margin)" />
                <x-admin.field name="password" label="Kata sandi admin" type="password" />
                <button type="submit" :disabled="busy" class="min-h-12 rounded-xl bg-indigo-700 px-5 font-bold text-white hover:bg-indigo-800 disabled:opacity-60" x-text="busy ? 'Mengimpor…' : 'Impor semua'">Impor semua</button>
            </form>
        </x-admin.card>
    @endif
    <x-admin.card title="Penawaran prabayar">
        <x-admin.filter label="Cari produk, kode atau seller" :statuses="['new' => 'Belum dipetakan', 'mapped' => 'Sudah dipetakan', 'unavailable' => 'Tidak tersedia']">
            <input type="hidden" name="source" value="{{ $source }}">
            <x-admin.field name="category" label="Kategori" :options="['' => 'Semua'] + $categories" :value="request('category')" :required="false" />
        </x-admin.filter>
        <p class="text-sm text-slate-600">{{ $number($offers->total()) }} penawaran · Modal dan identitas seller hanya terlihat oleh admin.</p>
        <div class="divide-y divide-slate-200">
            @forelse ($offers as $offer)
                <article class="grid min-w-0 items-center gap-3 break-words py-5 text-sm md:grid-cols-[1.5fr_1fr_1fr]">
                    <div class="order-service">
                        <x-brand-logo :brand="$offer->brand" :type="\App\Services\OfferCategory::type($offer)" size="44" />
                        <div class="min-w-0">
                        <h3 class="font-bold text-slate-900">{{ $offer->product_name }}</h3>
                        <p class="mt-1 text-slate-600">{{ $offer->brand }} · {{ $offer->category }}</p>
                        <p class="mt-1 text-slate-600"><code class="text-xs text-indigo-800">{{ $offer->buyer_sku_code }}</code> · {{ $offer->seller_name }}</p>
                        </div>
                    </div>
                    <div class="tabular-nums">
                        @if ((json_decode($offer->terms ?? '{}', true)['type'] ?? null) === 'sosmed')<p class="font-semibold">Tarif per 1.000</p>@endif
                        <p>Modal <strong>Rp{{ number_format($offer->cost, 0, ',', '.') }}</strong></p>
                        @if ($offer->selling_price !== null)
                            <p>Jual Rp{{ number_format($offer->selling_price, 0, ',', '.') }} {{ $offer->locked ? '· Terkunci' : '' }}</p>
                            @if ($offer->cost + $offer->min_margin > $offer->selling_price)<p class="text-rose-800">Di bawah margin</p>@endif
                        @endif
                        <p @class(['font-semibold', 'text-teal-800' => $offer->available && !$offer->is_blocked, 'text-rose-800' => !$offer->available || $offer->is_blocked])>{{ $offer->is_blocked ? 'Diblokir admin' : ($offer->available ? 'Tersedia' : 'Tidak tersedia') }}</p>
                    </div>
                    <div class="min-w-0 md:text-right">
                        @if ($offer->archived_at)
                            <a class="inline-block break-all py-3 font-bold text-indigo-700 hover:underline" href="{{ route('admin.products.index', ['status' => 'archived', 'q' => $offer->sku]) }}">Arsip {{ $offer->sku }}</a>
                        @elseif ($offer->product_id)
                            <a href="{{ route('admin.products.show', $offer->product_id) }}" class="inline-block break-all py-3 font-bold text-indigo-700 hover:underline">Kelola {{ $offer->sku }}</a>
                        @elseif ($offer->available)
                            <a class="inline-block rounded-xl border border-indigo-200 px-4 py-3 font-semibold text-indigo-800 hover:bg-indigo-50" href="{{ route('admin.catalog.show', $offer->id) }}">Petakan produk</a>
                        @else
                            <span class="text-slate-500">Belum dipetakan</span>
                        @endif
                    </div>
                </article>
            @empty
                <p class="py-5 text-sm text-slate-600">{{ $history->isEmpty() ? 'Jalankan sinkronisasi pertama untuk memuat katalog.' : 'Tidak ada penawaran yang cocok.' }}</p>
            @endforelse
        </div>
        {{ $offers->links() }}
    </x-admin.card>
    <x-admin.card title="Riwayat sinkronisasi">
        @forelse ($history as $run)
            <div class="border-t pt-3 text-sm leading-6">
                <p class="font-semibold">{{ \Illuminate\Support\Carbon::parse($run->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }} WIB · {{ $run->actor_id ? 'Admin' : 'CLI / Jadwal' }} · {{ ['success' => 'Berhasil', 'failed' => 'Gagal', 'running' => 'Berjalan'][$run->status] }}</p>
                @if ($run->status === 'success')
                    <p>{{ $number($run->received) }} diterima · {{ $number($run->mapped) }} terpetakan · {{ $number($run->repriced) }} harga berubah · {{ $number($run->unavailable) }} SKU tidak tersedia</p>
                @endif
                @if ($run->message)<p @class(['font-semibold', 'text-amber-900' => $run->status === 'success', 'text-rose-800' => $run->status !== 'success'])>{{ $run->message }}</p>@endif
            </div>
        @empty<p class="text-sm text-slate-600">Belum ada sinkronisasi.</p>@endforelse
    </x-admin.card>
</x-admin.layout>
