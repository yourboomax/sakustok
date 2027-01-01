@php
    $reseller = auth()->user()->can('reseller');
    $canOperate = auth()->user()->can('active-account');
    $series = static function (string $page) {
        $result = [];
        foreach (\App\Services\MemberInsights::GROUPS as $key => $name) {
            $parameter = str_starts_with($page, 'member.') ? 'group' : 'grup';
            $result[$name] = [route($page, [$parameter => $key]), request()->routeIs($page) && (request()->route('group') ?? request()->query('grup')) === $key];
        }
        return $result;
    };
    $groups = [
        ['Home', 'home', route('dashboard'), request()->routeIs('dashboard')],
        ...($canOperate ? [['Beli produk', 'order', route('orders.create'), request()->routeIs('orders.create', 'orders.repeat')]] : []),
        ...($reseller ? [['Premium', 'premium', [
            'Transfer Saldo' => [route('transfers.index'), request()->routeIs('transfers.*')],
            'Buat Voucher' => [route('vouchers.create'), request()->routeIs('vouchers.create')],
            'Downline' => [route('network.index'), request()->routeIs('network.*')],
        ]]] : []),
        ['Papan Peringkat', 'award', $series('member.ranking')],
        ['Riwayat', 'history', [
            'Semua transaksi' => [route('orders.history'), request()->routeIs('orders.show') || (request()->routeIs('orders.history') && !request('grup'))],
            ...$series('orders.history'),
        ]],
        ['Deposit', 'wallet', [
            ...($canOperate ? ['Baru' => [route('deposits.create'), request()->routeIs('deposits.create')]] : []),
            ...($reseller ? ['Voucher' => [route('vouchers.index'), request()->routeIs('vouchers.index')]] : []),
            'Riwayat' => [route('deposits.history'), request()->routeIs('deposits.history', 'deposits.show')],
            'Mutasi saldo' => [route('mutations.index'), request()->routeIs('mutations.index')],
        ]],
        ['Update Layanan', 'bell', $series('member.updates')],
        ['Daftar Harga', 'prices', [
            'Semua produk' => [route('prices.index'), request()->routeIs('prices.index') && ! request('grup') && ! request()->boolean('favorit')],
            ...$series('prices.index'),
            'Favorit saya' => [route('prices.index', ['favorit' => 1]), request()->routeIs('prices.index') && request()->boolean('favorit')],
        ]],
        ['Laporan transaksi', 'chart', route('reports.index'), request()->routeIs('reports.index')],
        ...($reseller ? [['2FA Live', 'shield', route('tools.authenticator'), request()->routeIs('tools.authenticator')]] : []),
        ...($reseller ? [['Alat Reseller', 'calculator', [
            'Kalkulator harga jual' => [route('tools.calculator'), request()->routeIs('tools.calculator')],
            'Pengingat saldo' => [route('tools.balance'), request()->routeIs('tools.balance')],
        ]]] : []),
        ['Halaman', 'pages', [
            'Pusat Informasi' => [route('member.information'), request()->routeIs('member.information')],
            'Cara Jadi Reseller' => [$reseller ? route('tools.guide') : route('member.guide', 'cara-kerja'), request()->routeIs('tools.guide') || request()->route('page') === 'cara-kerja'],
            'Cara Pakai Printer' => [route('tools.printer'), request()->routeIs('tools.printer')],
            'Persyaratan Layanan' => [route('member.guide', 'ketentuan'), request()->route('page') === 'ketentuan'],
            'Pertanyaan Umum' => [route('member.guide', 'faq'), request()->route('page') === 'faq'],
            'Hubungi Admin' => [$reseller ? route('tickets.create') : route('member.guide', 'kontak'), request()->routeIs('tickets.create') || request()->route('page') === 'kontak'],
        ]],
        ['Monitoring', 'pulse', [
            ...$series('member.monitoring'),
            'Callback' => [route('integration.monitor'), request()->routeIs('integration.monitor')],
        ]],
        ['Dokumentasi API', 'api', [
            'Semua topik' => [route('member.docs'), request()->routeIs('member.docs') && !request()->route('topic')],
            ...collect(\App\Support\Seo::DOC_TOPICS)->mapWithKeys(fn ($label, $topic) => [
                (['profile' => 'Profile', 'prepaid' => 'Prepaid', 'social' => 'Sosial Media', 'game' => 'Game & Streaming', 'callback' => 'Callback'][$topic] ?? $label)
                    => [route('member.docs', $topic), request()->routeIs('member.docs') && request()->route('topic') === $topic],
            ])->all(),
            ...($canOperate ? [
                'Contoh callback' => [route('integration.callback'), request()->routeIs('integration.callback')],
                'Playground' => [route('integration.playground'), request()->routeIs('integration.playground')],
            ] : []),
        ]],
        ...($reseller ? [
            ['Cek Region MLBB', 'globe', route('tools.region'), request()->routeIs('tools.region*')],
            ['Pembuatan Website', 'devices', route('website.index'), request()->routeIs('website.*')],
            ['Tiket bantuan', 'chat', route('tickets.index'), request()->routeIs('tickets.index', 'tickets.show')],
        ] : []),
    ];
@endphp
<div x-data="menuFinder" x-id="['menu-results']" class="menu-finder" @keydown.escape="if (query) { $event.stopPropagation(); clear() }">
    <div class="menu-search" x-cloak>
        <x-sks-icon name="search" size="17" />
        <input x-ref="filter" type="search" aria-label="Cari menu" placeholder="Cari menu" x-model="query" :aria-controls="$id('menu-results')"
               maxlength="60" autocomplete="off" spellcheck="false" @keydown.enter.prevent="follow" @keydown.down.prevent="first">
        <button type="button" aria-label="Hapus pencarian menu" x-show="query" @click="clear">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
    </div>
    <nav x-cloak :hidden="!query.trim()" :id="$id('menu-results')" aria-label="Hasil pencarian menu" class="menu-results" x-ref="results"
         @keydown.down.prevent="step(1)" @keydown.up.prevent="step(-1)">
        <p x-text="matches.length ? matches.length + ' menu ditemukan' : 'Menu tidak ditemukan. Coba kata lain.'" role="status"></p>
        <template x-for="entry in matches" :key="entry.href">
            <a :href="entry.href"><small x-text="entry.parent"></small><span x-text="entry.label"></span></a>
        </template>
    </nav>
    <nav aria-label="Menu reseller" class="sks-nav" x-ref="navigation" :hidden="Boolean(query.trim())">
    @foreach ($groups as $group)
        @php([$label, $icon, $target] = $group)
        @if (is_array($target))
            @php($current = collect($target)->contains(fn ($item) => $item[1]))
            <details @if ($current) open @endif>
                <summary>
                    <x-sks-icon :name="$icon" />
                    <span>{{ $label }}</span>
                    <x-sks-icon name="down" size="15" class="sks-caret" />
                </summary>
                <div class="sks-subnav">
                    @foreach ($target as $name => [$url, $selected])
                        <a href="{{ $url }}" @if ($selected) aria-current="page" @endif>{{ $name }}</a>
                    @endforeach
                </div>
            </details>
        @else
            <a href="{{ $target }}" @if ($group[3]) aria-current="page" @endif><x-sks-icon :name="$icon" />{{ $label }}</a>
        @endif
    @endforeach
    <hr>
    @if (auth()->user()->role !== 'admin' && auth()->user()->hasVerifiedEmail())
        <a href="{{ route('credentials.index') }}" data-match="api key kunci sign whitelist callback url akses token" @if (request()->routeIs('credentials.*')) aria-current="page" @endif><x-sks-icon name="key" />Pengaturan API</a>
    @endif
    <a href="{{ route('profile.edit') }}" data-match="profil edit" @if (request()->routeIs('profile.*','pin.*','two-factor.*','member.sessions','member.activity')) aria-current="page" @endif><x-sks-icon name="user" />Akun &amp; keamanan</a>
    @can('admin')
        <a href="{{ route('admin.index') }}"><x-sks-icon name="shield" />Panel admin</a>
    @endcan
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit"><x-sks-icon name="logout" />Keluar</button>
    </form>
    </nav>
    <template x-ref="more">
        @can('manage-two-factor')<a href="{{ route('two-factor.show') }}">Keamanan 2FA</a>@endcan
        <a href="{{ route('profile.edit') }}#sandi" data-match="password">Ganti kata sandi</a>
        <a href="{{ route('member.sessions') }}">Akses Login</a>
        @if (auth()->user()->hasVerifiedEmail())<a href="{{ route('member.activity') }}">Aktivitas Login</a>@endif
        @if ($reseller)
            <a href="{{ route('pin.edit') }}">PIN keamanan</a>
            <a href="{{ route('profile.edit') }}#identitas">Ganti nama dan toko</a>
        @endif
    </template>
</div>
