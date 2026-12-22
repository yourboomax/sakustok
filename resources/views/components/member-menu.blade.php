@php
    $canOperate = auth()->user()->can('active-account');
    $groups = [
        ['Beranda', 'panel', route('dashboard'), 'dashboard'],
        ...($canOperate ? [['Beli produk', 'saldo', route('orders.create'), 'orders.create']] : []),
        ['Riwayat', 'panduan', [
            'Transaksi' => [route('orders.history'), 'orders.history'],
            'Deposit' => [route('deposits.history'), 'deposits.history'],
        ], null],
        ...($canOperate ? [['Deposit', 'saldo', [
            'Isi saldo' => [route('deposits.create'), 'deposits.create'],
            'Riwayat deposit' => [route('deposits.history'), 'deposits.history'],
        ], null]] : []),
        ['Mutasi saldo', 'simpan', route('mutations.index'), 'mutations.index'],
        ['Daftar harga', 'daftar', route('prices.index'), 'prices.index'],
        ['Laporan transaksi', 'panel', route('reports.index'), 'reports.index'],
        ['Dokumentasi API', 'kunci', [
            'Kunci & webhook' => [route('credentials.index'), 'credentials.*'],
            'Panduan API' => [route('docs'), 'docs'],
        ], null],
        ['Halaman', 'panduan', [
            'Pertanyaan umum' => [route('company.page', 'faq'), null],
            'Ketentuan layanan' => [route('company.page', 'ketentuan'), null],
            'Kebijakan privasi' => [route('company.page', 'privasi'), null],
            'Hubungi admin' => [route('company.page', 'kontak'), null],
        ], null],
    ];
    $active = fn (?string $pattern) => $pattern && request()->routeIs($pattern);
@endphp
<nav aria-label="Menu reseller" class="space-y-1 text-sm font-semibold">
    @foreach ($groups as [$label, $icon, $target, $pattern])
        @if (is_array($target))
            @php($open = collect($target)->contains(fn ($item) => $active($item[1])))
            <details @if ($open) open @endif class="group">
                <summary class="flex min-h-11 cursor-pointer list-none items-center gap-3 rounded-xl px-3 text-slate-700 hover:bg-indigo-50 hover:text-indigo-800 [&::-webkit-details-marker]:hidden">
                    <img src="{{ asset('images/sakustok/services/tombol/ikon-'.$icon.'.svg') }}" alt="" width="18" height="18">
                    <span class="flex-1">{{ $label }}</span>
                    <svg class="h-4 w-4 text-slate-500 transition-transform group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.2 7.2a.75.75 0 0 1 1.06.02L10 11.1l3.74-3.88a.75.75 0 1 1 1.08 1.04l-4.28 4.44a.75.75 0 0 1-1.08 0L5.18 8.26a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </summary>
                <div class="ml-6 mt-1 space-y-1 border-l border-indigo-100 pl-3">
                    @foreach ($target as $name => [$url, $route])
                        <a href="{{ $url }}" @class(['flex min-h-10 items-center rounded-lg px-3 hover:bg-indigo-50 hover:text-indigo-800', 'bg-indigo-100 text-indigo-900' => $active($route), 'text-slate-600' => ! $active($route)]) @if ($active($route)) aria-current="page" @endif>{{ $name }}</a>
                    @endforeach
                </div>
            </details>
        @else
            <a href="{{ $target }}" @class(['flex min-h-11 items-center gap-3 rounded-xl px-3 hover:bg-indigo-50 hover:text-indigo-800', 'bg-indigo-100 text-indigo-900' => $active($pattern), 'text-slate-700' => ! $active($pattern)]) @if ($active($pattern)) aria-current="page" @endif>
                <img src="{{ asset('images/sakustok/services/tombol/ikon-'.$icon.'.svg') }}" alt="" width="18" height="18">{{ $label }}
            </a>
        @endif
    @endforeach
    <div class="mt-3 space-y-1 border-t border-indigo-100 pt-3">
        <a href="{{ route('profile.edit') }}" @class(['flex min-h-11 items-center gap-3 rounded-xl px-3 hover:bg-indigo-50', 'bg-indigo-100 text-indigo-900' => $active('profile.*'), 'text-slate-700' => ! $active('profile.*')])>
            <img src="{{ asset('images/sakustok/services/tombol/ikon-sandi.svg') }}" alt="" width="18" height="18">Akun & keamanan
        </a>
        @can('admin')
            <a href="{{ route('admin.index') }}" class="flex min-h-11 items-center gap-3 rounded-xl bg-indigo-50 px-3 text-indigo-800 hover:bg-indigo-100">
                <img src="{{ asset('images/sakustok/services/tombol/ikon-kunci.svg') }}" alt="" width="18" height="18">Panel admin
            </a>
        @endcan
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="flex min-h-11 w-full items-center rounded-xl px-3 text-left text-rose-800 hover:bg-rose-50">Keluar</button>
        </form>
    </div>
</nav>
