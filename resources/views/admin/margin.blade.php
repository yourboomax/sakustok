@use('App\Services\H2hPricing')
@php
    $rupiah = static fn (int $value) => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.');
    $count = static fn (int $value) => number_format($value, 0, ',', '.');
    $rate = static fn (?array $rates, string $key) => $rates ? H2hPricing::label($rates[$key]) : 'Belum diatur';
    $own = $rules[$selected] ?? null;
    $chosen = old('brand', $selected);
    $current = $rules[$chosen] ?? $default;
    $options = [H2hPricing::ALL => 'Semua produk'] + array_map(static fn ($row) => $row['label'], array_filter($brands, static fn ($key) => $key !== '', ARRAY_FILTER_USE_KEY));
    $filled = static fn (string $name, string $key) => old($name, $input[$name] ?? ($current ? H2hPricing::percent($current[$key]) : ''));
    $target = $options[$selected] ?? 'Semua produk';
@endphp
<x-admin.layout title="Atur margin" description="Harga jual = modal + persentase. Hasilnya dibulatkan ke atas ke rupiah penuh, tanpa tambahan minimum.">
    <x-slot:actions>
        <a class="sks-secondary" href="{{ route('admin.simulation') }}"><x-sks-icon name="calculator" size="17" />Kalkulator</a>
        <a class="sks-secondary" href="{{ route('admin.products.index') }}"><x-sks-icon name="layers" size="17" />Daftar produk</a>
    </x-slot:actions>

    <dl class="admin-tiles">
        <div class="admin-tile"><dt>Margin semua produk</dt><dd>{{ $default ? $rate($default, 'basic_bps').' / '.$rate($default, 'special_bps') : 'Belum diatur' }}</dd><p>Basic / Spesial</p></div>
        <div class="admin-tile" @if ($unset) data-state="warn" @endif><dt>SKU tanpa persentase</dt><dd>{{ $count($unset) }}</dd><p>{{ $unset ? 'Harganya masih harga lama' : 'Semua SKU sudah punya margin' }}</p></div>
        <div class="admin-tile" @if ($pending) data-state="warn" @endif><dt>Menunggu harga baru</dt><dd>{{ $count($pending) }}</dd><p>{{ $pending ? 'Diperbarui otomatis di belakang layar' : 'Semua harga sudah sesuai' }}</p></div>
    </dl>

    <x-admin.card :title="$preview ? 'Ubah angka' : 'Isi margin'" id="harga-h2h">
        <form method="POST" action="{{ route('admin.pricing.preview') }}" @input="$dispatch('margin-edited')" class="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-[1.4fr_1fr_1fr_auto]"
              x-data="{ rates: @js($rules), selected: @js($chosen), basic: @js($filled('basic', 'basic_bps')), special: @js($filled('special', 'special_bps')),
                        fill() { const rate = this.rates[this.selected] ?? this.rates['*']; const text = (points) => (points / 100).toFixed(2).replace('.', ','); this.basic = rate ? text(rate.basic_bps) : ''; this.special = rate ? text(rate.special_bps) : ''; } }">
            @csrf
            <label class="block min-w-0 text-sm font-semibold text-slate-800 sm:col-span-2 xl:col-span-1">Berlaku untuk
                <select name="brand" required x-model="selected" @change="fill()" class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal">
                    @foreach ($options as $key => $label)<option value="{{ $key }}" @selected((string) $key === $chosen)>{{ $label }}</option>@endforeach
                </select>
            </label>
            <x-admin.field name="basic" label="Basic (%)" x-model="basic" inputmode="decimal" maxlength="6" placeholder="3" :value="$filled('basic', 'basic_bps')" />
            <x-admin.field name="special" label="Spesial (%)" x-model="special" inputmode="decimal" maxlength="6" placeholder="2" :value="$filled('special', 'special_bps')" />
            <x-admin.button class="sm:col-span-2 xl:col-span-1">Lihat harga baru</x-admin.button>
        </form>
        <p class="text-sm leading-6 text-slate-600">Basic untuk pembelian lewat web dan member baru. Spesial untuk pesanan API member yang sudah Spesial. Harga belum berubah sebelum Anda menekan Simpan margin.</p>
    </x-admin.card>

    @if ($preview)
        <x-admin.card :title="'Harga baru untuk '.$target" class="admin-preview" x-data="{ stale: false }" @margin-edited.window="stale = true">
            <p class="text-sm leading-6">
                <strong>{{ $count($preview['auto']) }} SKU</strong> akan memakai Basic {{ H2hPricing::label($preview['rates']['basic_bps']) }} dan Spesial {{ H2hPricing::label($preview['rates']['special_bps']) }}.
                @if ($preview['auto'] > $preview['count']) {{ $count($preview['auto'] - $preview['count']) }} di antaranya sedang tidak punya pemasok aktif dan menyusul saat tersedia.@endif
                @if ($preview['locked']) {{ $count($preview['locked']) }} SKU lain yang harganya dikunci tidak berubah.@endif
            </p>
            @if ($preview['rates']['special_bps'] === 0)
                <p class="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">{{ $preview['rates']['basic_bps'] === 0 ? 'Margin 0% berarti dijual sama dengan modal, tanpa laba.' : 'Spesial 0% berarti pesanan API Spesial dijual sama dengan modal, tanpa laba.' }}</p>
            @endif
            @if ($preview['samples']->isNotEmpty())
                <div class="overflow-x-auto" role="region" aria-label="Contoh harga baru" tabindex="0">
                    <table class="admin-table">
                        <caption class="sr-only">Contoh SKU termurah dan termahal</caption>
                        <thead><tr><th scope="col">Produk</th><th scope="col">Modal</th><th scope="col">Basic</th><th scope="col">Laba Basic</th><th scope="col">Spesial</th><th scope="col">Laba Spesial</th></tr></thead>
                        <tbody>
                            @foreach ($preview['samples'] as $row)
                                <tr>
                                    <th scope="row">{{ \App\Support\ServiceBrand::product($row['product']->name, $row['product']->brand) }}<small>{{ $row['product']->sku }}{{ $row['product']->perThousand() ? ' · per 1.000' : '' }}</small></th>
                                    <td data-label="Modal">{{ $rupiah($row['cost']) }}</td>
                                    <td data-label="Basic"><strong>{{ $rupiah($row['basic']) }}</strong>@if ($row['oldBasic'] !== $row['basic'])<small>dari {{ $rupiah($row['oldBasic']) }}</small>@endif</td>
                                    <td data-label="Laba Basic">{{ $rupiah($row['basic'] - $row['cost']) }}</td>
                                    <td data-label="Spesial"><strong>{{ $rupiah($row['special']) }}</strong>@if ($row['oldSpecial'] !== $row['special'])<small>dari {{ $rupiah($row['oldSpecial']) }}</small>@endif</td>
                                    <td data-label="Laba Spesial">{{ $rupiah($row['special'] - $row['cost']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-sm text-slate-600">Contoh diambil dari SKU termurah dan termahal.</p>
            @else
                <p class="text-sm text-slate-600">Belum ada contoh harga karena pemasok untuk produk ini sedang tidak tersedia.</p>
            @endif
            <p x-cloak x-show="stale" role="status" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">Angka di atas sudah Anda ubah. Tekan Lihat harga baru lagi sebelum menyimpan.</p>
            <form method="POST" action="{{ route('admin.pricing.brand') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <input type="hidden" name="brand" value="{{ $selected }}">
                <input type="hidden" name="basic" value="{{ $input['basic'] }}">
                <input type="hidden" name="special" value="{{ $input['special'] }}">
                <x-admin.field name="password" label="Kata sandi admin" type="password" />
                <x-admin.button x-bind:disabled="stale" class="disabled:opacity-50">Simpan margin</x-admin.button>
                <a class="px-2 py-3 text-sm font-bold text-indigo-700" href="{{ route('admin.pricing.index') }}">Batal</a>
            </form>
        </x-admin.card>
    @elseif ($own && $selected !== H2hPricing::ALL)
        <x-admin.card :title="'Hapus margin khusus '.$target">
            @if ($default)
                <p class="text-sm leading-6 text-slate-600">Merek ini akan kembali memakai margin semua produk, Basic {{ $rate($default, 'basic_bps') }} dan Spesial {{ $rate($default, 'special_bps') }}.</p>
                <form method="POST" action="{{ route('admin.pricing.remove') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <input type="hidden" name="brand" value="{{ $selected }}">
                    <x-admin.field name="password" label="Kata sandi admin" type="password" />
                    <button class="min-h-11 rounded-xl bg-rose-700 px-5 text-sm font-bold text-white hover:bg-rose-800">Hapus margin khusus</button>
                </form>
            @else
                <p class="text-sm leading-6 text-slate-600">Isi margin <strong>Semua produk</strong> dahulu. Setelah itu margin khusus merek ini bisa dihapus.</p>
            @endif
        </x-admin.card>
    @endif

    <x-admin.card title="Margin per merek">
        <div x-data="{ find: '', hit(name) { return name.includes(this.find.trim().toLowerCase()) } }" class="space-y-4">
            <label class="block max-w-sm text-sm font-semibold text-slate-800">Cari merek
                <input type="search" x-model="find" maxlength="60" autocomplete="off" placeholder="Netflix, Telkomsel, Instagram" class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal">
            </label>
            <ul class="admin-rates">
                @forelse ($brands as $key => $row)
                    <li x-show="hit(@js(mb_strtolower($row['label'].' '.$key)))" @if ($row['own']) data-own @endif>
                        <div class="min-w-0"><strong>{{ $row['label'] }}</strong><p>{{ $count($row['total']) }} SKU · {{ $row['own'] ? 'Margin khusus' : ($row['rates'] ? 'Ikut semua produk' : 'Belum diatur') }}</p></div>
                        <dl>
                            <div><dt>Basic</dt><dd>{{ $row['rates'] ? $rate($row['rates'], 'basic_bps') : '–' }}</dd></div>
                            <div><dt>Spesial</dt><dd>{{ $row['rates'] ? $rate($row['rates'], 'special_bps') : '–' }}</dd></div>
                        </dl>
                        @if ($key !== '')<a class="admin-row-link" href="{{ route('admin.pricing.index', ['brand' => $key]) }}" aria-label="Atur margin {{ $row['label'] }}">Atur</a>@endif
                    </li>
                @empty
                    <li>Belum ada produk.</li>
                @endforelse
            </ul>
        </div>
    </x-admin.card>
</x-admin.layout>
