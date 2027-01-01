@props(['tabs', 'category', 'brands', 'brand', 'regions', 'region', 'kinds', 'kind', 'services', 'service', 'search', 'member' => false])
@use('App\Support\ServiceBrand')
@use('App\Support\GameRegion')
<form method="GET" data-live-filter>
    @if ($member && request('grup'))<input type="hidden" name="grup" value="{{ request('grup') }}">@endif
    @if ($member && request()->boolean('favorit'))<input type="hidden" name="favorit" value="1">@endif
    <div @class(['price-filter', 'has-region' => $regions])>
        <label>Kategori
            <select name="kategori" class="select-control">
                <option value="">Semua kategori</option>
                @foreach ($tabs as $tab)
                    @continue($tab['count'] === 0 && $category !== $tab['value'])
                    <option value="{{ $tab['value'] }}" @selected($category === $tab['value'])>{{ $tab['title'] }} ({{ number_format($tab['count'], 0, ',', '.') }})</option>
                @endforeach
                {{-- Tautan lama menyebut jenis utama tanpa bagiannya. --}}
                @if ($category && ! in_array($category, array_column($tabs, 'value'), true))<option value="{{ $category }}" selected>Semua {{ mb_strtolower(\App\Support\CategoryLabel::TYPES[$category] ?? $category) }}</option>@endif
            </select>
        </label>
        <label>Layanan
            <select name="brand" class="select-control">
                <option value="">Semua layanan</option>
                @foreach ($brands as $name)<option value="{{ $name }}" @selected($brand === $name)>{{ ServiceBrand::label($name) }}</option>@endforeach
            </select>
        </label>
        @if ($regions)
            <label>Wilayah akun
                <select name="region" class="select-control">
                    @if ($member)<option value="">Semua wilayah</option>@endif
                    @foreach ($regions as $code => $total)<option value="{{ $code }}" @selected($region === $code)>{{ GameRegion::label($code, $brand) }} ({{ $total }})</option>@endforeach
                </select>
            </label>
        @endif
        <label>Cari produk
            <x-text-input type="search" name="q" class="select-control" maxlength="64" :value="$search" placeholder="Layanan, nominal, atau SKU" />
        </label>
    </div>
    <div class="variant-tools">
        @if ($services)<x-service-kind :$services :$service />@endif
        @if ($kinds)<x-variant-kind :$kinds :$kind />@endif
        @if ($member)
            <label>Urutkan
                <select name="urut" class="select-control">
                    <option value="">Rekomendasi</option>
                    @foreach (['termurah' => 'Basic terendah', 'termahal' => 'Basic tertinggi', 'nama' => 'Nama A–Z'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('urut') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label><input type="checkbox" name="tersedia" value="1" @checked(request()->boolean('tersedia'))> Tersedia saja</label>
        @endif
        <a class="site-text-link" href="{{ route($member ? 'prices.index' : 'prices.public') }}">Atur ulang filter</a>
    </div>
    <x-live-submit />
</form>
