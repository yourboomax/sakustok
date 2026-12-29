<x-admin.layout :title="'Seller '.$product->sku">
    <x-slot:actions><a class="sks-secondary" href="{{ route('admin.products.sellers') }}">Semua SKU</a></x-slot:actions>
    <x-admin.card><x-admin.product-tabs :$product /></x-admin.card>
    @php($single = \App\Services\Suppliers\SupplierRegistry::primary() === \App\Services\Suppliers\SupplierRegistry::OMNISAKU)
    <p class="text-sm leading-6 text-slate-600">{{ \App\Services\Suppliers\SupplierRegistry::order() }}</p>
    @forelse ($product->sellers as $seller)
        <x-admin.card :title="collect([\App\Services\Suppliers\SupplierRegistry::LABELS[$seller->supplier] ?? $seller->supplier, $seller->seller_name])->filter()->unique()->implode(' · ')">
            <dl class="admin-facts">
                <div><dt>Modal</dt><dd>Rp{{ number_format($seller->cost, 0, ',', '.') }}</dd></div>
                <div><dt>Prioritas</dt><dd>{{ $seller->priority }}</dd></div>
                <div><dt>Status</dt><dd>{{ $seller->is_blocked ? 'Diblokir' : ($seller->is_active ? 'Aktif' : 'Tidak aktif') }}</dd></div>
                <div><dt>Kode pemasok</dt><dd>{{ $seller->buyer_sku_code }}</dd></div>
                @if ($seller->score)<div><dt>Performa</dt><dd>Skor {{ $seller->score->score }}/1000 ({{ $seller->score->successes }}/{{ $seller->score->attempts }} sukses)</dd></div>@endif
            </dl>
            <x-admin.seller :product="$product" :seller="$seller" />
        </x-admin.card>
    @empty
        <x-admin.card><p class="text-sm text-slate-600">SKU ini belum punya seller.</p></x-admin.card>
    @endforelse
    {{-- SKU dari Omnisaku dipetakan lewat katalog, jadi formulir kode manual hanya untuk jalur lain. --}}
    @unless ($single)
        <x-admin.card title="Tambah seller"><x-admin.seller :product="$product" /></x-admin.card>
    @endunless
    <x-admin.card><x-admin.seller-logs :product="$product" :logs="$sellerLogs" /></x-admin.card>
</x-admin.layout>
