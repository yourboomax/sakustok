@php($rupiah = fn ($value) => $value === null ? '—' : 'Rp'.number_format($value, 0, ',', '.'))
<x-app-layout title="Update Layanan">
    <x-member-page heading="Update Layanan" description="Perubahan harga dan status produk saat sinkronisasi katalog. Buka daftar harga untuk melihat ketersediaan terkini.">
        <x-slot:actions><a class="sks-secondary" href="{{ route('prices.index', ['grup' => $group]) }}">Daftar Harga</a></x-slot:actions>
        <x-member-groups route="member.updates" :group="$group" />
        <section class="member-card divide-y divide-slate-100">
            @forelse ($items as $row)
                <article class="grid items-center gap-3 py-4 text-sm first:pt-0 last:pb-0 md:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
                    <div class="order-service">
                        <x-brand-logo :brand="$row->brand" size="44" />
                        <div class="min-w-0">
                        <p class="text-xs text-slate-600">{{ \Illuminate\Support\Carbon::parse($row->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                        <h2 class="my-1 break-words font-bold">{{ \App\Support\ServiceBrand::product($row->name, $row->brand) }}</h2>
                        <a class="break-all text-xs font-semibold text-indigo-800 hover:underline" href="{{ route('prices.index', ['q' => $row->sku]) }}">{{ $row->sku }} · Lihat harga</a>
                        </div>
                    </div>
                    <dl class="grid gap-2 tabular-nums">
                        @if ($row->previous_status !== $row->status)
                            <div class="flex flex-wrap justify-between gap-1"><dt>Status</dt>
                                <dd class="font-bold">{{ $row->status === 'active' ? 'Aktif kembali' : 'Nonaktif' }}</dd>
                            </div>
                        @endif
                        @foreach (['Basic' => [$row->previous_price, $row->price], 'Spesial' => [$row->previous_special_price ?? $row->previous_price, $row->special_price ?? $row->price]] as $label => [$old, $current])
                            <div class="flex flex-wrap justify-between gap-1"><dt>{{ $label }}{{ $row->min_qty === null ? '' : ' / 1.000' }}</dt><dd>
                                @if ($old !== $current)<span class="text-slate-600">{{ $rupiah($old) }} →</span> @endif
                                <strong>{{ $rupiah($current) }}</strong></dd>
                            </div>
                        @endforeach
                    </dl>
                </article>
            @empty
                <p class="sks-empty">Belum ada perubahan untuk kelompok ini. Harga terbaru tetap bisa dilihat di Daftar Harga.</p>
            @endforelse
        </section>
        {{ $items->links() }}
    </x-member-page>
</x-app-layout>
