<nav aria-label="Monitoring" class="flex flex-wrap items-center gap-2 rounded-2xl border border-slate-200 bg-white p-2 text-sm font-semibold">
    @foreach (['index' => 'Ikhtisar', 'products' => 'Produk dan pemasok', 'alerts' => 'Kasus anti-fraud', 'logs' => 'Log aktivitas'] as $page => $label)
        @php($active = request()->routeIs('admin.monitor.'.$page, 'admin.monitor.'.$page.'.*'))
        <a href="{{ route('admin.monitor.'.$page) }}" @class(['rounded-xl px-4 py-3', 'bg-indigo-700 text-white' => $active, 'text-indigo-800 hover:bg-indigo-50' => !$active])>{{ $label }}</a>
    @endforeach
    <a href="{{ route('admin.audit') }}" class="rounded-xl px-4 py-3 text-indigo-800 hover:bg-indigo-50">Log audit</a>
</nav>
