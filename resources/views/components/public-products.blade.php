@props(['categories', 'totals', 'directory'])
<section id="layanan" class="site-width shop-browser" aria-labelledby="produk-title" x-data="catalogSearch(@js($directory))">
    <div class="shop-heading">
        <div>
            <p class="site-label">Katalog produk</p>
            <h2 id="produk-title">Pilih layanan untuk toko Anda</h2>
        </div>
        <a class="site-text-link" href="{{ route('catalog.index') }}">Lihat semua <x-sks-icon name="arrow" size="17" /></a>
    </div>
    <div class="shop-categories" role="group" aria-label="Kategori produk">
        @foreach ($categories as $type => $label)
            <button type="button" @click="select(category === '{{ $type }}' ? '' : '{{ $type }}')" :aria-pressed="category === '{{ $type }}'">
                <x-category-icon :type="$type === 'ppob' ? 'listrik' : $type" :size="46" />
                <span>{{ $label }}</span>
                <small>{{ $totals[$type] ? number_format($totals[$type], 0, ',', '.').' produk' : 'Belum tersedia' }}</small>
            </button>
        @endforeach
        <button type="button" @click="select('')" :aria-pressed="!category && !keyword">
            <x-category-icon type="catalog" :size="46" />
            <span>Semua produk</span>
            <small>{{ number_format(array_sum($totals), 0, ',', '.') }} produk</small>
        </button>
    </div>
    <div class="shop-results">
        <div class="shop-controls">
            <label class="shop-search">
                <x-sks-icon name="search" size="18" />
                <span class="sr-only">Cari merek atau layanan</span>
                <input type="search" x-model="keyword" autocomplete="off" placeholder="Cari merek atau layanan" @input="limit = 8" maxlength="80" />
            </label>
            <button class="site-text-link" type="button" x-cloak x-show="category || keyword" @click="select('')">Atur ulang</button>
            <a href="{{ route('prices.index') }}" class="site-text-link">@auth Daftar harga @else Masuk untuk lihat harga @endauth<x-sks-icon name="arrow" size="16" /></a>
        </div>
        <div class="brand-results" x-cloak x-show="matches.length">
            <template x-for="item in matches.slice(0, limit)" :key="item.slug + ':' + item.name">
                <a :href="item.url">
                    <div><strong x-text="item.name"></strong><small x-text="item.category + ' · ' + item.total.toLocaleString('id-ID') + ' produk'"></small></div>
                    <x-sks-icon name="arrow" size="16" />
                </a>
            </template>
        </div>
        <p class="catalog-empty" x-cloak x-show="!matches.length" role="status"
            x-text="keyword ? 'Merek tidak ditemukan. Coba kata lain atau atur ulang filter.' : (category ? 'Belum ada produk untuk kategori ini.' : 'Katalog sedang disiapkan. Silakan cek status layanan.')"></p>
        <button type="button" x-show="matches.length > limit" x-cloak class="sks-secondary mx-auto mt-5" @click="limit += 8">Tampilkan lebih banyak <x-sks-icon name="down" size="16" /></button>
        <noscript><a href="{{ route('company.page', 'produk') }}">Buka daftar produk dan layanan</a></noscript>
    </div>
</section>
