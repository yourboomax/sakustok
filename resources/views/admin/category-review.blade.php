<x-admin.layout title="Kurasi kategori PPOB lama">
    <x-admin.card title="Pratinjau pemetaan">
        <p class="text-sm leading-6">Daftar ini membandingkan produk PPOB dengan penawaran tersimpan. Pola impor lama belum membuktikan kesalahan. Cocokkan kode, nominal, tujuan dan bukti pemasok sebelum menahan satu SKU.</p>
        <form method="GET" class="mt-4 flex flex-wrap items-end gap-3">
            <x-admin.field name="sku" label="SKU lengkap" :required="false" maxlength="64" :value="request('sku')" />
            <x-admin.button>Cari</x-admin.button>
        </form>
    </x-admin.card>
    @forelse ($rows as $row)
        <x-admin.card>
            <div class="space-y-2 break-words text-sm">
                <a class="font-bold text-indigo-800 underline" href="{{ route('admin.products.show', $row->id) }}">{{ $row->sku }} · {{ $row->name }}</a>
                <p>{{ $row->public_brand }} · PPOB / {{ $row->category_name }} · <x-admin.status :value="$row->status" /> · {{ $row->locked ? 'Terkunci' : 'Otomatis' }} · {{ $row->needs_zone ? 'Perlu zona' : 'Tanpa zona' }}</p>
                <p>Penawaran #{{ $row->offer_id }} · Sinkronisasi #{{ $row->catalog_sync_id }} · {{ $row->buyer_sku_code }} · {{ $row->category }} · {{ $row->brand }} · {{ $row->product_name }}</p>
                <p>Modal Rp{{ number_format($row->cost, 0, ',', '.') }} · Harga Rp{{ number_format($row->price, 0, ',', '.') }} · Margin minimum Rp{{ number_format($row->min_margin, 0, ',', '.') }}</p>
                @if ($row->detected_type !== 'ppob')
                    <p class="font-semibold text-amber-900">{{ $row->detected_type ? 'Tipe pemasok berbeda dari PPOB' : 'Kategori pemasok perlu kurasi' }}</p>
                @endif
                @if ($row->token)
                    <p class="font-semibold text-amber-900">Kandidat impor lama. Tindakan ini melepas kategori, menonaktifkan dan mengunci SKU. Harga, seller dan riwayat tetap.</p>
                    <form method="POST" action="{{ route('admin.catalog.hold', $row->id) }}" class="grid gap-3 sm:grid-cols-2">
                        @csrf
                        <input type="hidden" name="token" value="{{ $row->token }}">
                        <input type="hidden" name="offer_id" value="{{ $row->offer_id }}">
                        <x-admin.field name="sku" label="Ketik ulang SKU" maxlength="64" autocomplete="off" />
                        <x-admin.field name="reason" label="Alasan dan bukti pemeriksaan" minlength="10" maxlength="500" />
                        <x-admin.field name="password" label="Kata sandi admin" type="password" />
                        <label class="self-center"><input type="checkbox" name="verified" value="1" required> Saya telah memverifikasi kesalahan kategori SKU ini.</label>
                        <x-admin.button>Tahan satu SKU untuk kurasi</x-admin.button>
                    </form>
                @else
                    <p>Hanya baca. Kategori dikenali, pemetaan dilindungi atau bukti belum cukup.</p>
                @endif
            </div>
        </x-admin.card>
    @empty
        <p>Tidak ada pemetaan PPOB dengan harga dan penawaran yang cocok pada halaman ini.</p>
    @endforelse
    {{ $rows->links() }}
</x-admin.layout>
