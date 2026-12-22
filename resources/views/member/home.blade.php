@php
    $serviceTiles = ['game' => 'Game', 'pulsa' => 'Pulsa', 'data' => 'Data', 'voucher' => 'Voucher', 'ppob' => 'PPOB', 'streaming' => 'Streaming'];
@endphp
<x-app-layout title="Beranda">
    <x-member-page heading="Halo, {{ auth()->user()->name }}" description="Ringkasan layanan, saldo, dan aktivitas akun reseller.">
        <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-[minmax(0,1.2fr)_minmax(300px,0.9fr)]">
            <div class="min-w-0 space-y-5">
                <section class="portal-hero overflow-hidden rounded-3xl p-5 shadow-lg shadow-indigo-950/10 sm:p-6" aria-label="Ringkasan akun">
                    <div class="grid grid-cols-1 gap-y-3 divide-white/25 rounded-2xl bg-white/10 py-4 text-center sm:grid-cols-2 sm:divide-x">
                        <div class="px-3"><p class="text-sm font-medium text-teal-100">Saldo</p><p class="mt-1 break-words text-2xl font-bold tabular-nums sm:text-3xl">Rp{{ number_format($balance, 0, ',', '.') }}</p></div>
                        <div class="px-3"><p class="text-sm font-medium text-teal-100">Status</p><p class="mt-2 inline-flex rounded-full bg-emerald-100/20 px-3 py-1 text-sm font-bold text-white">{{ auth()->user()->status === 'active' ? 'Aktif' : 'Dibatasi' }}</p></div>
                    </div>
                    <div class="mt-4 flex flex-wrap gap-2">
                        @if ($depositsEnabled && auth()->user()->can('active-account'))<x-portal-action :href="route('deposits.create')" icon="saldo">Isi saldo</x-portal-action>@endif
                        <x-portal-action :href="route('orders.history')" icon="panel" tone="putih">Riwayat pesanan</x-portal-action>
                    </div>
                </section>
                @if (session('verified'))<p role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">Email Anda sudah terverifikasi.</p>@endif
                @can('active-account')
                    <section aria-labelledby="member-services-heading" class="portal-shortcuts rounded-2xl p-3 sm:p-4">
                        <div class="mb-3 flex items-baseline justify-between gap-3"><h2 id="member-services-heading" class="text-sm font-bold uppercase tracking-widest text-indigo-950">Layanan</h2><a href="{{ route('prices.index') }}" class="text-xs font-bold text-indigo-800 hover:underline">Daftar harga</a></div>
                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                            @foreach ($serviceTiles as $type => $label)
                                @php($count = $categoryCounts[$type] ?? 0)
                                <a href="{{ route('orders.create', ['layanan' => $type]) }}" @class(['portal-service flex min-h-24 flex-col items-center justify-center gap-2 rounded-xl border px-1 py-3 text-center', 'border-indigo-100 bg-white hover:text-indigo-800' => $count > 0, 'cursor-not-allowed border-slate-200 bg-slate-50 opacity-60' => $count === 0]) @if ($count === 0) aria-disabled="true" title="Belum ada produk pada kategori ini" @endif>
                                    <x-category-icon :type="$type === 'ppob' ? 'listrik' : $type" :size="40" /><span class="text-xs font-semibold">{{ $label }}</span>
                                    @if ($count > 0)<span class="text-[11px] text-slate-600">{{ $count }} produk</span>@endif
                                </a>
                            @endforeach
                        </div>
                    </section>
                    <section aria-labelledby="member-hot-products-heading">
                        <div class="mb-3 flex items-baseline justify-between gap-3"><h2 id="member-hot-products-heading" class="text-lg font-bold">Produk populer</h2><a href="{{ route('prices.index') }}" class="text-xs font-bold text-indigo-800 hover:underline">Lihat daftar harga</a></div>
                        @if ($hotProducts->isEmpty())
                            <div class="member-card text-sm text-slate-600"><p>Katalog produk sedang disiapkan. Setelah sinkronisasi selesai, produk dan harga akan tampil di sini.</p><a href="{{ route('credentials.index') }}" class="mt-2 inline-block font-semibold text-indigo-700 hover:underline">Kelola integrasi toko</a></div>
                        @else
                            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
                                @foreach ($hotProducts as $product)
                                    <a href="{{ route('orders.create', ['sku' => $product['sku']]) }}" class="portal-service flex min-h-24 items-start justify-between gap-2 rounded-2xl border border-slate-200 bg-white p-3">
                                        <span class="min-w-0"><strong class="block break-words text-sm">{{ $product['name'] }}</strong><span class="text-xs text-slate-600">{{ $product['brand'] }}</span><span class="mt-1 block text-sm font-bold tabular-nums text-indigo-900">Rp{{ number_format($product['price'], 0, ',', '.') }}</span></span>
                                        <x-member-status :value="$product['status']" />
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endcan
                <section>
                    <div class="mb-3 flex items-baseline justify-between gap-3"><h2 class="text-lg font-bold">Transaksi terakhir</h2><a href="{{ route('orders.history') }}" class="text-xs font-bold text-indigo-800 hover:underline">Lihat semua</a></div>
                    <div class="member-card">
                        @forelse ($recent as $order)
                            <div class="flex flex-wrap items-center justify-between gap-2 border-t py-3 text-sm first:border-0 first:pt-0">
                                <div class="min-w-0"><strong class="block break-words">{{ $order->product?->name ?? $order->sku }}</strong><span class="text-xs text-slate-600">{{ $order->destination }} · {{ $order->created_at->timezone('Asia/Jakarta')->format('d/m H:i') }} WIB</span></div>
                                <div class="flex items-center gap-2"><span class="font-semibold tabular-nums">Rp{{ number_format($order->price, 0, ',', '.') }}</span><x-member-status :value="$order->status" /></div>
                            </div>
                        @empty
                            <p class="text-sm text-slate-600">Belum ada transaksi.</p>
                        @endforelse
                    </div>
                </section>
            </div>
            <div class="min-w-0 space-y-5">
                <section class="member-card" aria-labelledby="member-notices-heading">
                    <div class="flex items-center justify-between gap-3 border-b pb-3"><h2 id="member-notices-heading" class="text-lg font-bold">Informasi terbaru</h2><a href="{{ route('company.page', 'faq') }}" class="text-xs font-bold text-indigo-800 hover:underline">Lihat semua</a></div>
                    @foreach ($announcements as $announcement)
                        <article class="border-b py-4 last:border-0">
                            <span class="inline-flex rounded-full px-2 py-1 text-xs font-bold {{ ['penting' => 'bg-rose-100 text-rose-950', 'pemeliharaan' => 'bg-amber-100 text-amber-950'][$announcement->level] ?? 'bg-indigo-100 text-indigo-950' }}">{{ strtoupper($announcement->level) }}</span>
                            <p class="mt-2 text-xs text-slate-600">Pengumuman · {{ $announcement->published_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                            <h3 class="mt-1 font-bold">{{ $announcement->title }}</h3>
                            <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $announcement->body }}</p>
                        </article>
                    @endforeach
                    <article class="py-4"><span class="inline-flex rounded-full bg-amber-100 px-2 py-1 text-xs font-bold text-amber-950">INFO</span><p class="mt-2 text-xs text-slate-600">Pembaruan layanan</p><h3 class="mt-1 font-bold">Status ketersediaan produk</h3><p class="mt-2 text-sm leading-6 text-slate-700">{{ app(\App\Services\ServiceReadiness::class)->message('Pembelian') }} {{ app(\App\Services\ServiceReadiness::class)->message('Deposit') }}</p></article>
                    <article class="border-t py-4"><span class="inline-flex rounded-full bg-indigo-100 px-2 py-1 text-xs font-bold text-indigo-950">INFO</span><h3 class="mt-2 font-bold">Kontak dukungan</h3><p class="mt-1 text-sm text-slate-700">Buka <a href="{{ route('company.page', 'kontak') }}" class="font-semibold text-indigo-800 hover:underline">halaman kontak</a> jika membutuhkan bantuan.</p></article>
                </section>
                <section class="member-card" aria-labelledby="member-balance-heading">
                    <div class="flex items-center justify-between gap-3"><h2 id="member-balance-heading" class="text-lg font-bold">Ringkasan saldo</h2><a href="{{ route('mutations.index') }}" class="text-xs font-bold text-indigo-800 hover:underline">Mutasi</a></div>
                    <div class="mt-3 divide-y text-sm"><div class="flex justify-between gap-3 py-3"><span>Saldo saat ini</span><strong class="tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</strong></div><div class="flex justify-between gap-3 py-3"><span>Refund hari ini</span><strong class="tabular-nums">Rp{{ number_format($today['refund'], 0, ',', '.') }}</strong></div><div class="flex justify-between gap-3 py-3"><span>Koreksi hari ini</span><strong class="tabular-nums">Rp{{ number_format($today['adjustment'], 0, ',', '.') }}</strong></div></div>
                    @if ($depositsEnabled && auth()->user()->can('active-account'))<a href="{{ route('deposits.create') }}" class="mt-2 inline-block text-sm font-bold text-indigo-800 hover:underline">Top-up saldo</a>@else<p class="mt-2 text-xs text-slate-600">Deposit belum tersedia.</p>@endif
                </section>
                <section class="member-card">
                    <div class="flex items-center justify-between gap-3"><h2 class="text-lg font-bold">Akun reseller</h2><a href="{{ route('profile.edit') }}" class="text-xs font-bold text-indigo-800 hover:underline">{{ auth()->user()->isFrozen() ? 'Keamanan akun' : 'Edit profil' }}</a></div>
                    <dl class="mt-3 divide-y text-sm"><div class="flex justify-between gap-3 py-3"><dt>Email</dt><dd class="break-all text-right">{{ auth()->user()->email }}</dd></div><div class="flex justify-between gap-3 py-3"><dt>Status</dt><dd class="font-semibold">{{ auth()->user()->status === 'active' ? 'Aktif' : 'Dibatasi' }}</dd></div><div class="flex justify-between gap-3 py-3"><dt>Tanggal bergabung</dt><dd>{{ auth()->user()->created_at->timezone('Asia/Jakarta')->format('d/m/Y') }}</dd></div><div class="flex justify-between gap-3 py-3"><dt>Aktivitas saldo terakhir</dt><dd>{{ $lastActivity?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</dd></div></dl>
                </section>
                <section class="member-card"><div class="flex items-center justify-between gap-3"><h2 class="text-lg font-bold">Riwayat deposit</h2><a href="{{ route('deposits.history') }}" class="text-xs font-bold text-indigo-800 hover:underline">Lihat semua</a></div><x-deposit-rows :deposits="$recentDeposits" /></section>
            </div>
        </div>
    </x-member-page>
</x-app-layout>
