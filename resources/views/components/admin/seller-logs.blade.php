@props(['product', 'logs'])
@php
    $sellers = $product->sellers->keyBy('id');
    $priorities = $sellers->map(fn ($seller) => (int) $seller->priority)->all();
@endphp
<section class="space-y-3">
    <h3 class="text-lg font-bold">Riwayat prioritas seller</h3>
    <p class="text-sm text-slate-600">Pemulihan hanya mengubah prioritas, bukan harga, status aktif, atau pemblokiran. Urutan saat ini harus sesuai dengan hasil perubahan yang dipilih.</p>
    @forelse ($logs as $log)
        @php
            $before = json_decode($log->before, true);
            $after = json_decode($log->after, true);
            $id = $log->supplier_product_id;
            $samePriorities = $after == $priorities;
        @endphp
        <details class="rounded-xl border border-slate-200 bg-white p-4">
            <summary class="cursor-pointer list-none break-words text-sm font-semibold text-indigo-900">
                {{ $sellers->get($id)?->buyer_sku_code ?? 'Pemetaan lama' }} · {{ isset($before[$id]) ? 'Dari '.$before[$id].' menjadi '.$after[$id] : 'Prioritas awal '.$after[$id] }}
                <span class="mt-1 block font-normal text-slate-600">{{ \Illuminate\Support\Carbon::parse($log->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · {{ $log->actor }}</span>
            </summary>
            @if (isset($before[$id]) && $samePriorities)
                <form method="POST" action="{{ route('admin.sellers.restore', $product) }}" class="mt-3 flex flex-wrap items-end gap-3">
                    @csrf
                    <input type="hidden" name="log" value="{{ $log->id }}">
                    <input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <x-admin.field name="reason" label="Alasan pemulihan" minlength="5" maxlength="200" />
                    <x-admin.field name="password" label="Kata sandi admin" type="password" />
                    <x-admin.button>Pulihkan prioritas {{ $before[$id] }}</x-admin.button>
                </form>
            @else
                <p class="mt-2 text-sm text-slate-600">{{ isset($before[$id]) ? 'Urutan sudah berubah. Periksa perubahan terakhir.' : 'Pemetaan baru belum memiliki prioritas sebelumnya.' }}</p>
            @endif
        </details>
    @empty<p class="text-sm text-slate-600">Belum ada perubahan prioritas seller.</p>@endforelse
</section>
