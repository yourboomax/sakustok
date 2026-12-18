<aside class="sticky top-0 hidden h-screen overflow-y-auto border-r border-indigo-100 bg-white p-4 lg:block">
    <nav aria-label="Navigasi reseller" class="space-y-1 text-sm font-semibold">
        <p class="px-3 py-4 text-xs font-bold uppercase tracking-widest text-slate-500">Panel reseller</p>
        @foreach (['Beranda' => route('dashboard'), 'Buat pesanan' => route('dashboard').'#pesan', 'Riwayat transaksi' => route('dashboard').'#riwayat', 'Deposit' => route('dashboard').'#deposit', 'Mutasi saldo' => route('dashboard').'#mutasi', 'Daftar harga' => route('dashboard').'#harga', 'Integrasi API' => route('credentials.index'), 'Dokumentasi' => route('docs'), 'Kontak admin' => route('company.page', 'kontak'), 'Profil' => route('profile.edit')] as $name => $url)
            <a class="block rounded-xl p-3 text-slate-700 hover:bg-indigo-50 hover:text-indigo-800" href="{{ $url }}">{{ $name }}</a>
        @endforeach
        @can('admin')<a class="block rounded-xl bg-indigo-100 p-3 text-indigo-800" href="{{ route('admin.index') }}">Panel admin</a>@endcan
    </nav>
</aside>
