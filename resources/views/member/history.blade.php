<x-app-layout title="Riwayat transaksi">
    <x-member-page heading="Riwayat transaksi" description="Pesanan dari panel dan API H2H. Halaman ini memuat status terbaru setiap dibuka.">
        <x-slot:actions>
            <a href="{{ route('orders.export', request()->only('grup', 'status', 'from', 'until', 'q')) }}" class="sks-secondary">Unduh CSV</a>
            @can('active-account')
                <a href="{{ route('orders.create') }}" class="sks-primary"><x-sks-icon name="plus" size="17" />Beli produk</a>
            @endcan
        </x-slot:actions>
        <details id="printer" class="text-sm leading-6 text-slate-600">
            <summary class="cursor-pointer font-semibold text-indigo-800">Cara pakai printer</summary>
            <ol class="mt-2 list-decimal space-y-1 pl-5">
                <li>Hubungkan printer ke perangkat dan pilih ukuran kertas yang sesuai. Untuk printer termal 58 mm, gunakan lebar cetak 48 mm.</li>
                <li>Buka detail pesanan yang berhasil, pilih <strong>Cetak struk</strong>, lalu pilih printer atau Simpan sebagai PDF.</li>
                <li>Matikan header dan footer browser. Periksa nama toko, tujuan dan nomor seri di pratinjau. Struk tidak menampilkan harga beli atau level reseller.</li>
            </ol>
            <a class="reseller-link mt-2" href="{{ route('tools.printer') }}">Panduan lengkap printer</a>
        </details>
        <form method="GET" class="member-card grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-3" data-live-filter>
            <label class="block text-sm font-semibold">Kelompok produk
                <select name="grup" class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                    <option value="">Semua</option>
                    @foreach (\App\Services\MemberInsights::GROUPS as $key => $label)
                        <option value="{{ $key }}" @selected(request('grup') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm font-semibold">Status
                <select name="status" class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                    <option value="">Semua</option>
                    @foreach ($statuses as $key => $label)<option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label class="block text-sm font-semibold">Dari tanggal<x-text-input type="date" name="from" :value="request('from')" class="mt-2 min-h-11 w-full" /></label>
            <label class="block text-sm font-semibold">Sampai tanggal<x-text-input type="date" name="until" :value="request('until')" class="mt-2 min-h-11 w-full" /></label>
            <label class="block text-sm font-semibold">Cari<x-text-input name="q" :value="request('q')" maxlength="100" placeholder="Ref ID, Trx ID, tujuan, atau SKU" class="mt-2 min-h-11 w-full" /></label>
            <div class="flex items-center gap-3"><x-live-submit /><a href="{{ route('orders.history') }}" class="py-2 text-sm font-semibold text-indigo-700 hover:underline">Atur ulang</a></div>
        </form>
        <section class="member-card" @if ($orders->getCollection()->contains('status', 'pending')) x-data="orderStatus" data-url="{{ route('orders.status') }}" @endif>
            <p class="text-sm text-slate-600" data-live-summary>{{ number_format($orders->total(), 0, ',', '.') }} transaksi</p>
            <div class="mt-2 divide-y text-sm">
                <div class="hidden grid-cols-[0.9fr_2fr_1.2fr_0.8fr_6.5rem] gap-4 py-2 text-xs font-bold uppercase tracking-wide text-slate-500 md:grid">
                    <span>Tanggal</span><span>Produk</span><span>Tujuan</span><span class="text-right">Harga</span><span>Status</span>
                </div>
                @forelse ($orders as $order)
                    <article class="grid grid-cols-2 gap-x-3 gap-y-1 py-3 md:grid-cols-[0.9fr_2fr_1.2fr_0.8fr_6.5rem] md:items-center md:gap-x-4" @if ($order->status === 'pending') data-order="{{ $order->id }}" @endif>
                        <div class="text-slate-600">{{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}<p class="text-xs uppercase">{{ $order->channel }}</p></div>
                        <div class="order-service"><x-brand-logo :brand="$order->product?->brand" size="40" /><div class="min-w-0 break-words"><a class="font-semibold hover:underline" href="{{ route('orders.show', $order) }}">{{ $order->product ? \App\Support\ServiceBrand::product($order->product->name, $order->product->brand) : $order->sku }}</a><p class="break-all font-mono text-xs text-slate-600">{{ $order->ref_id }}</p></div></div>
                        <div class="min-w-0 break-all">
                            {{ $order->destination }}{{ $order->zone ? ' ('.$order->zone.')' : '' }}
                            @if ($order->quantity !== null)
                                <p class="text-xs text-slate-600">Jumlah {{ number_format($order->quantity, 0, ',', '.') }} · Terkirim <span data-delivered>{{ $order->delivered_quantity === null ? 'Belum dilaporkan' : number_format($order->delivered_quantity, 0, ',', '.') }}</span></p>
                            @endif
                            <p data-serial @if (!filled($order->memberSn()))hidden @endif class="text-xs text-slate-600">@if (filled($order->memberSn()))SN: {{ $order->memberSn() }}@endif</p>
                        </div>
                        <div class="tabular-nums md:text-right">
                            <strong data-net>Rp{{ number_format($order->price - ($order->quantity === null ? 0 : $order->returnedPrice()), 0, ',', '.') }}</strong>
                            @if ($order->quantity !== null)
                                <p class="text-xs text-slate-600">Dana kembali <span data-refund>Rp{{ number_format($order->returnedPrice(), 0, ',', '.') }}</span></p>
                            @endif
                        </div>
                        <div>
                            <span data-status><x-member-status :value="$order->status" /></span>
                            @if (auth()->user()->can('active-account') && $order->product && !$order->product->trashed() && in_array($order->status, ['pending', 'success'], true))
                                <div data-repeat @if ($order->status === 'pending')hidden @endif>
                                    <a class="flex min-h-11 items-center font-semibold text-indigo-700 underline" href="{{ route('orders.repeat', $order->id) }}#nominal">Beli lagi</a>
                                </div>
                            @endif
                        </div>
                    </article>
                @empty
                    <p class="py-4 text-slate-600">Belum ada transaksi yang cocok.</p>
                @endforelse
            </div>
            {{ $orders->links() }}
        </section>
    </x-member-page>
</x-app-layout>
