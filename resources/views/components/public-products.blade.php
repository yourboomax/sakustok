@props(['categories', 'totals', 'directory'])
<section id="layanan" class="site-width shop-browser" aria-labelledby="produk-title"
    x-data="catalogSearch(@js($directory), @js(collect($categories)->map(fn ($label, $type) => \App\Services\MemberServices::icon($type))))">
    <div class="shop-heading">
        <h2 id="produk-title">{{ array_sum($totals) ? number_format(array_sum($totals), 0, ',', '.').' produk aktif' : 'Katalog produk' }}</h2>
        <a class="site-text-link" href="{{ route('catalog.index') }}">Buka katalog <x-sks-icon name="arrow" size="17" /></a>
    </div>
    <div class="shop-categories" role="group" aria-label="Kategori produk">
        @foreach (array_filter($totals) as $type => $total)
            <button type="button" data-kind="{{ $type }}" @click="select(category === '{{ $type }}' ? '' : '{{ $type }}')" :aria-pressed="category === '{{ $type }}'">
                <x-category-icon :type="\App\Services\MemberServices::icon($type)" :size="46" />
                <span>{{ $categories[$type] }}</span>
                <small>{{ number_format($total, 0, ',', '.') }}</small>
            </button>
        @endforeach
    </div>
    <div class="shop-results">
        <div class="shop-controls">
            <label class="shop-search">
                <x-sks-icon name="search" size="18" />
                <span class="sr-only">Cari game, wilayah, atau layanan</span>
                <input type="search" x-model="keyword" autocomplete="off" placeholder="Cari game, wilayah, atau layanan" @input="limit = 12" maxlength="80" />
            </label>
            <button class="site-text-link" type="button" x-cloak x-show="category || keyword" @click="select('')">Atur ulang</button>
            <a href="{{ route('prices.index') }}" class="site-text-link">@auth Daftar harga @else Masuk untuk melihat harga @endauth<x-sks-icon name="arrow" size="16" /></a>
        </div>
        <svg class="absolute" width="0" height="0" aria-hidden="true">
            <defs>
                @foreach (array_unique(array_column($directory, 'region')) as $code)
                    <x-region-flag :$code size="24" id="market-{{ $code }}" />
                @endforeach
            </defs>
        </svg>
        <div class="brand-results" x-cloak x-show="matches.length">
            <template x-for="item in matches.slice(0, limit)" :key="item.slug + ':' + item.name + ':' + (item.region || '')">
                <a class="brand-card" :href="item.url" :aria-label="[item.label, item.market || item.category, item.total + ' produk'].join(' ')">
                    <span class="brand-logo" :class="{ 'is-icon': !item.logo }" style="--logo: 64px" aria-hidden="true"><img :src="item.logo || @js(asset('images/sakustok/services')) + '/' + (icons[item.type] || 'catalog') + '.svg'" alt="" width="64" height="64" loading="lazy" decoding="async"></span>
                    <strong><span x-text="item.label"></span>
                        <template x-if="item.region">
                            <span class="card-market">
                                <svg class="region-flag" width="17" height="17" viewBox="0 0 24 24" aria-hidden="true"><use :href="flag(item.region)" /></svg>
                                <span x-text="item.market"></span>
                            </span>
                        </template>
                    </strong>
                    <small x-text="item.region ? item.total.toLocaleString('id-ID') + ' produk' : item.category"></small>
                </a>
            </template>
        </div>
        <p class="catalog-empty" x-cloak x-show="!matches.length" role="status"
            x-text="keyword ? 'Layanan tidak ditemukan. Coba kata lain atau atur ulang pencarian.' : 'Katalog sedang diperbarui. Lihat status layanan untuk informasi terbaru.'"></p>
        <button type="button" x-show="matches.length > limit" x-cloak class="sks-secondary mx-auto mt-5" @click="limit += 12">Tampilkan lebih banyak <x-sks-icon name="down" size="16" /></button>
        <noscript><a href="{{ route('company.page', 'produk') }}">Lihat semua produk</a></noscript>
    </div>
</section>
