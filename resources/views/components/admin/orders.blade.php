@props(['orders'])
<div class="divide-y divide-slate-100">
    @forelse ($orders as $order)
        <a href="{{ route('admin.transactions.show', $order) }}" class="grid items-center gap-2 rounded-xl px-2 py-4 text-sm hover:bg-indigo-50 sm:grid-cols-[1.4fr_1fr_7rem]">
            <div class="order-service"><x-brand-logo :brand="$order->service_brand" size="44" /><div class="min-w-0 break-all"><strong class="text-indigo-800">{{ $order->ref_id }}</strong><p>{{ $order->user->email }}</p><p class="text-xs text-slate-600">{{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} · {{ $order->mode === 'sandbox' ? 'Development' : strtoupper($order->channel) }}</p></div></div>
            <div class="break-words">{{ $order->sku }} · {{ $order->destination }}<p class="font-bold tabular-nums">Rp{{ number_format($order->price, 0, ',', '.') }}</p></div>
            <div class="sm:text-right"><x-admin.status :value="$order->status" />@if ($order->needs_review)<p class="mt-1 text-xs font-bold text-rose-800">Perlu tinjauan</p>@endif</div>
        </a>
    @empty
        <p class="py-4 text-sm text-slate-600">Tidak ada transaksi dalam daftar ini.</p>
    @endforelse
</div>
