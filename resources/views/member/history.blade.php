<x-app-layout title="Riwayat transaksi">
    <x-member-page heading="Riwayat transaksi" description="Pesanan dari panel dan API H2H. Halaman ini memuat status terbaru setiap dibuka.">
        <x-slot:actions>
            <a href="{{ route('orders.export', request()->only('status', 'from', 'until', 'q')) }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50">Unduh CSV</a>
            @can('active-account')
                <x-portal-action :href="route('orders.create')" icon="saldo">Beli produk</x-portal-action>
            @endcan
        </x-slot:actions>
        <form method="GET" class="member-card grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_1.4fr_auto]">
            <label class="block text-sm font-semibold">Status
                <select name="status" class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                    <option value="">Semua</option>
                    @foreach ($statuses as $key => $label)<option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <label class="block text-sm font-semibold">Dari tanggal<x-text-input type="date" name="from" :value="request('from')" class="mt-2 min-h-11 w-full" /></label>
            <label class="block text-sm font-semibold">Sampai tanggal<x-text-input type="date" name="until" :value="request('until')" class="mt-2 min-h-11 w-full" /></label>
            <label class="block text-sm font-semibold">Cari<x-text-input name="q" :value="request('q')" maxlength="100" placeholder="Ref ID, Trx ID, tujuan, atau SKU" class="mt-2 min-h-11 w-full" /></label>
            <div class="flex items-center gap-3"><x-primary-button class="min-h-11">Terapkan</x-primary-button><a href="{{ route('orders.history') }}" class="py-2 text-sm font-semibold text-indigo-700 hover:underline">Atur ulang</a></div>
        </form>
        <section class="member-card" @if ($orders->getCollection()->contains('status', 'pending')) x-data="orderStatus" data-url="{{ route('orders.status') }}" @endif>
            <p class="text-sm text-slate-600">{{ number_format($orders->total(), 0, ',', '.') }} transaksi</p>
            <div class="mt-2 divide-y text-sm">
                <div class="hidden grid-cols-[1fr_1.6fr_1.2fr_0.9fr_auto] gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500 md:grid">
                    <span>Tanggal</span><span>Produk</span><span>Tujuan</span><span class="text-right">Harga</span><span>Status</span>
                </div>
                @forelse ($orders as $order)
                    <article class="grid grid-cols-2 gap-x-3 gap-y-1 py-3 md:grid-cols-[1fr_1.6fr_1.2fr_0.9fr_auto] md:items-center" @if ($order->status === 'pending') data-order="{{ $order->id }}" @endif>
                        <div class="text-slate-600">{{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}<p class="text-xs uppercase">{{ $order->channel }}</p></div>
                        <div class="min-w-0 break-words"><a class="font-semibold hover:underline" href="{{ route('orders.show', $order) }}">{{ $order->product?->name ?? $order->sku }}</a><p class="break-all font-mono text-xs text-slate-600">{{ $order->ref_id }}</p></div>
                        <div class="min-w-0 break-all">
                            {{ $order->destination }}{{ $order->zone ? ' ('.$order->zone.')' : '' }}
                            <p data-serial @if (!filled($order->memberSn()))hidden @endif class="text-xs text-slate-600">@if (filled($order->memberSn()))SN: {{ $order->memberSn() }}@endif</p>
                        </div>
                        <strong class="tabular-nums md:text-right">Rp{{ number_format($order->price, 0, ',', '.') }}</strong>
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
