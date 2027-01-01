<x-admin.layout :title="$brand">
    <x-admin.monitor-nav />
    @php($rupiah = fn ($amount) => $amount === null ? '—' : ($amount < 0 ? '−' : '').'Rp'.number_format(abs($amount), 0, ',', '.'))
    <div class="order-service"><x-brand-logo :brand="$brand" :type="$category" size="48" />
    <a href="{{ route('admin.monitor.products', ['category' => $category]) }}" class="inline-block py-2 font-semibold text-indigo-800">← Kembali ke daftar merek</a></div>
    <p class="text-sm leading-6 text-slate-600">{{ number_format($products->total(), 0, ',', '.') }} SKU. {{ \App\Services\Suppliers\SupplierRegistry::order() }}</p>
    @unless ($accepting)
        <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950">Pembelian sedang ditutup. Kondisi di bawah berlaku setelah jalur utama dibuka.</p>
    @endunless
    @foreach ($products as $row)
        <x-admin.card>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <a class="break-words text-lg font-bold text-indigo-800 hover:underline" href="{{ route('admin.products.show', $row['product']) }}">{{ $row['product']->name }}</a>
                    <p class="break-all text-sm text-slate-600">{{ $row['product']->sku }} · {{ $row['product']->locked ? 'Harga dikunci' : 'Harga otomatis' }}</p>
                </div>
                <x-admin.status :value="$row['product']->status" />
            </div>
            @if ($row['product']->perThousand())<x-admin.service-rate :product="$row['product']" />@endif
            <p class="text-sm tabular-nums">Basic <strong>{{ $rupiah($row['price']?->price) }}</strong> · Spesial <strong>{{ $rupiah($row['price']?->special_price ?? $row['price']?->price) }}</strong>@if ($row['price']?->markup_bps) · Margin {{ \App\Services\H2hPricing::label($row['price']->markup_bps) }} / {{ \App\Services\H2hPricing::label($row['price']->special_bps) }}@endif</p>
            @if ($row['reason'])
                <p class="rounded-xl bg-amber-50 p-3 text-sm font-semibold text-amber-950">{{ $row['reason'] }}</p>
            @endif
            <ol class="divide-y rounded-xl border text-sm">
                @foreach ($row['sellers'] as $seller)
                    <li class="grid gap-1 p-3 sm:grid-cols-[1.3fr_1fr_1.2fr] sm:items-center">
                        <span class="min-w-0"><strong>{{ $seller['label'] }}</strong><code class="block break-all text-xs text-slate-600">{{ $seller['code'] }}</code></span>
                        <span class="tabular-nums">Modal {{ $rupiah($seller['cost']) }}<span class="block text-slate-600">Selisih {{ $rupiah($seller['margin']) }}</span></span>
                        <span @class(['font-semibold', 'text-teal-800' => $seller['ready'], 'text-rose-800' => ! $seller['ready']])>{{ $seller['state'] }}</span>
                    </li>
                @endforeach
            </ol>
        </x-admin.card>
    @endforeach
    {{ $products->links() }}
</x-admin.layout>
