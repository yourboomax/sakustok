<x-app-layout title="Detail transaksi">
    <x-member-page heading="Detail transaksi" :description="$order->ref_id.' · '.$order->trx_id">
        <x-slot:actions>
            @can('reseller')<a href="{{ route('tickets.create', ['topic' => 'order', 'reference' => $order->id]) }}" class="sks-secondary"><x-sks-icon name="chat" size="17" />Laporkan kendala</a>@endcan
            @if ($order->status === 'success' && ! $order->needs_review)
                <button type="button" @click="window.print()" class="sks-secondary">Cetak struk</button>
            @endif
            <a href="{{ route('orders.history') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50">Kembali ke riwayat</a>
        </x-slot:actions>

        <section class="member-card receipt space-y-4" @if ($order->status === 'pending') x-data="orderStatus" data-url="{{ route('orders.status') }}" @endif>
            <div class="space-y-4" @if ($order->status === 'pending') data-order="{{ $order->id }}" @endif>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="order-service">
                        <x-brand-logo :brand="$order->product?->brand" size="56" />
                        <div class="min-w-0">
                            <h2 class="break-words text-lg font-bold">{{ $order->product ? \App\Support\ServiceBrand::product($order->product->name, $order->product->brand) : $order->sku }}</h2>
                            @if ($order->product?->region)<span class="region-badge mt-1"><x-region-flag :code="$order->product->region" size="16" />{{ \App\Support\GameRegion::label($order->product->region) }}</span>@endif
                        </div>
                    </div>
                    <span data-status aria-live="polite"><x-member-status :value="$order->status" /></span>
                </div>
                <x-product-info :product="$order->product" />
                <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ([
                        'Tanggal' => $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB',
                        'Trx ID' => $order->trx_id,
                        'Ref ID' => $order->ref_id,
                        'SKU' => $order->sku,
                        'Tujuan' => $order->destination.($order->zone ? ' ('.$order->zone.')' : ''),
                        'Harga' => 'Rp'.number_format($order->price, 0, ',', '.'),
                        ...($order->quantity === null ? [] : [
                            'Jumlah pesanan' => number_format($order->quantity, 0, ',', '.'),
                            'Terkirim' => $order->delivered_quantity === null ? 'Belum dilaporkan' : number_format($order->delivered_quantity, 0, ',', '.'),
                            'Dana kembali' => 'Rp'.number_format($order->returnedPrice(), 0, ',', '.'),
                            'Biaya bersih' => 'Rp'.number_format($order->price - $order->returnedPrice(), 0, ',', '.'),
                        ]),
                        'Kanal' => $order->channel,
                        'Harga saat dipesan' => $order->pricing_level === 'special' ? 'Spesial' : 'Basic',
                        'Status akhir' => $order->finalized_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s \W\I\B') ?? 'Belum final',
                        'Serial number' => $order->memberSn() ?? ($digital ? 'Dikirim sebagai data produk' : 'Belum tersedia'),
                    ] as $label => $value)
                        <div>
                            <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                            <dd class="mt-1 break-all" @if ($label === 'Status akhir') data-finalized @elseif ($label === 'Serial number') data-sn @elseif ($label === 'Terkirim') data-delivered @elseif ($label === 'Dana kembali') data-refund @elseif ($label === 'Biaya bersih') data-net @endif>{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                <p data-message @if (!filled($order->message)) hidden @endif class="break-words rounded-xl bg-slate-50 p-4 text-sm text-slate-700">{{ $order->message }}</p>
                <p data-review @if (!$order->needs_review) hidden @endif class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">{{ $preparing ? 'Produk ini disiapkan manual, jadi bisa lebih lama daripada pulsa atau game. Admin ikut memantau, dan saldo tidak berubah lagi sampai ada hasil.' : 'Pesanan ini sedang diperiksa admin. Saldo tidak ditambah atau dikurangi lagi sampai pemeriksaan selesai.' }}</p>
                @if ($order->status === 'pending')
                    <p data-polling hidden class="text-sm text-slate-600">Status diperiksa otomatis setiap 15 detik selama tab aktif.</p>
                    {{-- Struk dan tombol data produk hanya dibuat server setelah status final. --}}
                    <p data-reload hidden class="text-sm"><a class="sks-primary" href="{{ route('orders.show', $order) }}">Tampilkan hasil lengkap</a></p>
                @endif
            </div>
        </section>

        @if ($digital)
            <section class="member-card space-y-3">
                <h2 class="text-lg font-bold">Data produk digital</h2>
                <p class="text-sm leading-6 text-slate-600">Data dibaca langsung saat Anda membukanya dan tidak disimpan di SakuStok. Pastikan layar Anda tidak terlihat orang lain.</p>
                @can('active-account')
                    <form method="POST" action="{{ route('orders.delivery', $order) }}">
                        @csrf
                        <button class="sks-primary"><x-sks-icon name="key" size="17" />Buka data produk</button>
                    </form>
                @endcan
            </section>
        @endif
        @if ($order->status === 'success' && ! $order->needs_review)
            <p class="text-sm leading-6 text-slate-600">
                Struk pelanggan berisi nama toko, produk, tujuan, dan nomor seri jika tersedia. Harga beli dan level reseller tetap privat.
                @if (auth()->user()->role === 'member' && auth()->user()->can('active-account'))
                    <a class="font-semibold text-indigo-800 underline" href="{{ route('profile.edit') }}#identitas">Atur nama toko</a>
                @endif
            </p>
        @endif
        <x-customer-receipt :order="$order" :store="auth()->user()->store_name" />
        <section class="member-card">
            <h2 class="text-lg font-bold">Riwayat pemrosesan</h2>
            <p class="mt-1 text-sm text-slate-600">Waktu dan hasil setiap pengiriman pesanan ini ke pemasok.</p>
            <ol class="mt-3 space-y-2 text-sm">
                @forelse ($order->attempts as $attempt)
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 px-4 py-3">
                        <span>Pengiriman ke-{{ $loop->iteration }} · {{ $attempt->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }}</span>
                        <x-member-status :value="$attempt->result" />
                    </li>
                @empty
                    <li class="text-slate-600">Pesanan belum dikirim ke pemasok.</li>
                @endforelse
            </ol>
        </section>
    </x-member-page>
</x-app-layout>
