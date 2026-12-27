<x-app-layout title="Monitoring">
    <x-member-page heading="Monitoring" description="Ringkasan pesanan toko Anda dalam 24 jam terakhir dan semua pesanan yang masih diproses.">
        <x-slot:actions>
            <a class="sks-secondary" href="{{ request()->fullUrl() }}">Perbarui</a>
            <a class="sks-secondary" href="{{ route('integration.monitor') }}">Monitor webhook</a>
        </x-slot:actions>
        <x-member-groups route="member.monitoring" :group="$group" />
        <dl class="grid grid-cols-3 gap-2 sm:gap-4">
            @foreach (\App\Actions\MemberPanel::STATUSES as $key => $name)
                <div class="member-card min-w-0 !p-3 sm:!p-5">
                    <dt class="text-xs font-semibold text-slate-600 sm:text-sm">{{ $name }}</dt>
                    <dd class="mt-2 break-all text-xl font-bold tabular-nums sm:text-2xl">{{ number_format($counts[$key] ?? 0, 0, ',', '.') }}</dd>
                </div>
            @endforeach
        </dl>
        <section class="member-card" x-data="orderStatus" data-url="{{ route('orders.status') }}">
            <h2 class="text-lg font-bold">Antrean pesanan</h2>
            <p class="mt-1 text-xs leading-5 text-slate-600">Paling lama di atas. Jangan mengulang pesanan yang masih diproses.</p>
            <p data-polling hidden class="mt-1 text-xs text-slate-600">Status antrean diperiksa setiap 15 detik. Tekan Perbarui untuk memuat ulang ringkasan.</p>
            <ul class="mt-3 divide-y divide-slate-100">
                @forelse ($items as $order)
                    <li data-order="{{ $order->id }}" class="flex flex-wrap items-center justify-between gap-3 py-4 text-sm">
                        <div class="order-service">
                            <x-brand-logo :brand="$order->product?->brand" size="44" />
                            <div class="min-w-0">
                            <a class="break-words font-bold text-indigo-800 hover:underline" href="{{ route('orders.show', $order) }}">{{ $order->product ? \App\Support\ServiceBrand::product($order->product->name, $order->product->brand) : $order->sku }}</a>
                            <p class="my-1 break-all font-mono text-xs">{{ $order->ref_id }}</p>
                            <p class="text-xs text-slate-600">{{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · {{ $order->channel === 'api' ? 'API' : 'Panel' }}</p>
                            </div>
                        </div>
                        <span data-status aria-live="polite"><x-member-status :value="$order->status" /></span>
                    </li>
                @empty
                    <li class="sks-empty">Tidak ada pesanan dalam antrean.</li>
                @endforelse
            </ul>
        </section>
        {{ $items->links() }}
    </x-member-page>
</x-app-layout>
