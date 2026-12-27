@props(['order', 'store'])
@if ($order->status === 'success' && ! $order->needs_review)
    <article class="customer-receipt" aria-label="Struk pelanggan">
        <h2>{{ $store ?: 'SakuStok' }}</h2>
        <p>Bukti transaksi berhasil</p>
        <time>{{ ($order->finalized_at ?? $order->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</time>
        <dl>
            @foreach ([
                'ID transaksi' => $order->trx_id,
                'Layanan' => $order->product?->brand,
                'Produk' => $order->product?->name ?? $order->sku,
                'Tujuan' => $order->destination.($order->zone ? ' ('.$order->zone.')' : ''),
                'Nomor seri' => $order->memberSn(),
            ] as $label => $value)
                @if (filled($value))
                    <div>
                        <dt>{{ $label }}</dt>
                        <dd>{{ $value }}</dd>
                    </div>
                @endif
            @endforeach
        </dl>
        <p>Terima kasih sudah berbelanja.</p>
    </article>
@endif
