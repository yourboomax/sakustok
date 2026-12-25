<x-app-layout title="Detail transaksi">
    <x-member-page heading="Detail transaksi" :description="$order->ref_id.' · '.$order->trx_id">
        <x-slot:actions>
            <a href="{{ route('orders.history') }}" class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold text-indigo-800 ring-1 ring-indigo-100 hover:bg-indigo-50">Kembali ke riwayat</a>
        </x-slot:actions>

        <section class="member-card space-y-4" @if ($order->status === 'pending') x-data="orderStatus" data-url="{{ route('orders.status') }}" @endif>
            <div class="space-y-4" @if ($order->status === 'pending') data-order="{{ $order->id }}" @endif>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-lg font-bold">{{ $order->product?->name ?? $order->sku }}</h2>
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
                        'Kanal' => $order->channel,
                        'Status akhir' => $order->finalized_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s \W\I\B') ?? 'Belum final',
                        'Serial number' => $order->memberSn() ?? 'Belum tersedia',
                    ] as $label => $value)
                        <div>
                            <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                            <dd class="mt-1 break-all" @if ($label === 'Status akhir') data-finalized @elseif ($label === 'Serial number') data-sn @endif>{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                <p data-message @if (!filled($order->message)) hidden @endif class="break-words rounded-xl bg-slate-50 p-4 text-sm text-slate-700">{{ $order->message }}</p>
                <p data-review @if (!$order->needs_review) hidden @endif class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">Pesanan ini sedang diperiksa admin. Saldo tidak ditambah atau dikurangi lagi sampai pemeriksaan selesai.</p>
                @if ($order->status === 'pending')
                    <p data-polling hidden class="text-sm text-slate-600">Status diperiksa otomatis setiap 15 detik selama tab aktif.</p>
                @endif
            </div>
        </section>

        <section class="member-card">
            <h2 class="text-lg font-bold">Percobaan pemasok</h2>
            <p class="mt-1 text-sm text-slate-600">Hanya ringkasan. Respons mentah pemasok tersedia untuk admin.</p>
            <ol class="mt-3 space-y-2 text-sm">
                @forelse ($order->attempts as $attempt)
                    <li class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 px-4 py-3">
                        <span>Percobaan {{ $loop->iteration }} · {{ $attempt->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }}</span>
                        <x-member-status :value="$attempt->result" />
                    </li>
                @empty
                    <li class="text-slate-600">Belum ada percobaan ke pemasok.</li>
                @endforelse
            </ol>
        </section>
    </x-member-page>
</x-app-layout>
