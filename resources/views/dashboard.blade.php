<x-app-layout panel>
    <div id="beranda" class="mx-auto max-w-6xl space-y-5 px-4 pb-28 pt-5 sm:px-6 lg:pb-12">
        <header class="portal-hero flex flex-wrap items-center justify-between gap-5 overflow-hidden rounded-3xl p-5 shadow-lg shadow-indigo-950/10 sm:p-8">
            <div class="min-w-0 break-words">
                <h1 class="text-xl font-bold">Halo, {{ auth()->user()->name }}</h1>
                <p class="mt-5 text-sm font-medium text-teal-100">Saldo tersedia</p>
                <p class="mt-1 text-3xl font-bold tabular-nums tracking-tight">Rp{{ number_format($balance, 0, ',', '.') }}</p>
            </div>
            <div class="flex flex-wrap gap-2 sm:gap-3">
                <x-portal-action href="#deposit" icon="saldo">Isi saldo</x-portal-action>
                <x-portal-action href="#riwayat" icon="panel" tone="putih">Riwayat</x-portal-action>
            </div>
        </header>
        <nav aria-label="Pintasan member" class="portal-shortcuts grid grid-cols-4 gap-2 rounded-2xl p-2 sm:grid-cols-8 sm:p-4">
            @foreach ([['game', 'Top up game', route('dashboard', ['layanan' => 'game']).'#pesan'], ['pulsa', 'Pulsa', route('dashboard', ['layanan' => 'pulsa']).'#pesan'], ['dompet', 'Deposit', '#deposit'], ['data', 'Harga', '#harga'], ['voucher', 'Mutasi', '#mutasi'], ['streaming', 'Riwayat', '#riwayat'], ['api', 'API H2H', route('credentials.index')], ['listrik', 'Panduan', route('docs')]] as [$icon, $label, $url])
                <a href="{{ $url }}" class="portal-service flex flex-col items-center gap-2 rounded-xl border border-indigo-100 bg-white py-3 text-center text-xs font-semibold hover:text-indigo-800 lg:text-sm"><x-category-icon :type="$icon" :size="36" />{{ $label }}</a>
            @endforeach
        </nav>
        @if (session('notice'))
            <p role="status" class="rounded-xl bg-teal-50 p-4 font-semibold text-teal-900">{{ session('notice') }}</p>
        @endif
        <x-input-error :messages="$errors->all()" />
        <div id="pesan" class="grid scroll-mt-5 items-start gap-6 lg:grid-cols-3">
            <section class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7 lg:col-span-2">
                <h2 class="text-xl font-bold">Buat pesanan</h2>
                @if (! $ordersEnabled)
                    <p class="mt-4 text-sm text-slate-600">Pembelian belum tersedia. Silakan periksa kembali setelah layanan diaktifkan.</p>
                @elseif (! collect($products)->contains('status', 'active'))
                    <p class="mt-5 text-slate-600">Belum ada produk yang tersedia.</p>
                @else
                    <form method="POST" action="{{ route('orders.store') }}" class="mt-6 space-y-6" x-data="{ products: @js($products), brand: @js($initialBrand), sku: @js($initialSku), sent: false, get chosen() { return this.products.find(p => p.sku === this.sku) } }" @submit="sent = true">
                        @csrf
                        <input type="hidden" name="ref_id" value="{{ old('ref_id', 'WEB-'.Str::ulid()) }}">
                        <input type="hidden" name="max_price" :value="chosen?.price">
                        <fieldset>
                            <legend class="mb-3 text-sm font-semibold">1. Pilih layanan</legend>
                            <div class="flex flex-wrap gap-2">
                                @foreach (collect($products)->pluck('brand')->unique() as $brand)
                                    <button type="button" @click="brand = @js($brand); sku = ''" :aria-pressed="brand === @js($brand)" :class="brand === @js($brand) ? 'border-indigo-700 bg-indigo-50 text-indigo-800' : 'border-slate-300'" class="min-h-11 rounded-xl border px-4 text-sm font-semibold transition-colors hover:border-indigo-600">{{ $brand }}</button>
                                @endforeach
                            </div>
                        </fieldset>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="block text-sm font-semibold">2. ID tujuan atau nomor HP
                                <x-text-input name="destination" class="mt-2 min-h-11 w-full" inputmode="numeric" pattern="[0-9]{3,32}" required :value="old('destination')" placeholder="Contoh: 081234567890" />
                            </label>
                            <label x-show="products.some(p => p.brand === brand && p.needs_zone)" class="text-sm font-semibold">Zone ID
                                <x-text-input name="zone" class="mt-2 min-h-11 w-full" inputmode="numeric" pattern="[0-9]{1,12}" :value="old('zone')" x-bind:required="chosen?.needs_zone" x-bind:disabled="chosen ? !chosen.needs_zone : !products.some(p => p.brand === brand && p.needs_zone)" />
                            </label>
                        </div>
                        <fieldset>
                            <legend class="mb-3 text-sm font-semibold">3. Pilih nominal</legend>
                            <p x-show="!brand" class="rounded-xl border border-dashed border-slate-300 p-5 text-sm text-slate-600">Pilih layanan untuk melihat nominal dan harga jual.</p>
                            <div class="grid gap-3 sm:grid-cols-2">
                                @foreach ($products as $product)
                                    <label x-show="brand === @js($product['brand'])" class="flex min-h-16 cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-4 has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50">
                                        <input type="radio" name="sku" x-model="sku" value="{{ $product['sku'] }}" x-bind:disabled="brand !== @js($product['brand']) || @js($product['status'] !== 'active')" required class="text-indigo-700">
                                        <span class="text-sm"><strong class="block">{{ $product['name'] }}</strong>{{ $product['status'] === 'active' ? 'Rp'.number_format($product['price'], 0, ',', '.') : 'Tidak tersedia' }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <label class="flex items-start gap-3 text-sm text-slate-700"><input required type="checkbox" class="mt-0.5 rounded text-indigo-700">Saya sudah memeriksa tujuan dan nominal pesanan.</label>
                        <x-portal-action icon="saldo" class="w-full" disabled x-bind:disabled="!chosen || sent || chosen.price > {{ $balance }}">
                            <span aria-live="polite" x-text="sent ? 'Mengirim pesanan…' : !chosen ? 'Pilih nominal' : chosen.price > {{ $balance }} ? 'Saldo tidak cukup' : 'Bayar Rp' + chosen.price.toLocaleString('id-ID')">Pilih nominal</span>
                        </x-portal-action>
                    </form>
                @endif
            </section>
            <aside id="deposit" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="portal-api break-words p-6 text-white">
                    <p class="text-sm text-slate-200">Saldo tersedia</p>
                    <p class="mt-2 text-3xl font-bold tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</p>
                    <a href="#mutasi" class="mt-3 inline-block text-sm font-semibold text-teal-200 hover:underline">Lihat mutasi saldo</a>
                </div>
                @if ($depositsEnabled)
                <form method="POST" action="{{ route('deposits.store') }}" class="space-y-4 p-6" x-data="{ sent: false }" @submit="sent = true">
                    <h2 class="text-lg font-bold">Isi saldo</h2>
                    @csrf
                    <label class="block text-sm font-semibold">Metode pembayaran
                        <select name="method" required class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                            @foreach (config('h2h.tripay.methods') as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-semibold">Nominal (rupiah)
                        <x-text-input name="amount" type="number" class="mt-2 min-h-11 w-full" :min="$minimum" max="10000000" required :value="old('amount', 50000)" />
                    </label>
                    <p class="text-sm text-slate-600">Minimal Rp{{ number_format($minimum, 0, ',', '.') }}. Periksa biaya sebelum membayar di halaman pembayaran.</p>
                    <x-portal-action icon="saldo" class="w-full text-sm" x-bind:disabled="sent">Lanjut ke pembayaran</x-portal-action>
                </form>
                @else
                    <div class="space-y-2 p-6">
                        <h2 class="text-lg font-bold">Isi saldo</h2>
                        <p class="text-sm leading-6 text-slate-600">Deposit belum tersedia. Silakan periksa kembali setelah pembayaran diaktifkan.</p>
                    </div>
                @endif
            </aside>
        </div>
        <section id="harga" class="scroll-mt-5">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div><p class="text-xs font-bold uppercase tracking-widest text-indigo-700">Daftar harga</p><h2 class="mt-1 text-xl font-bold">Layanan tersedia</h2></div>
                <a href="#pesan" class="py-3 text-sm font-semibold text-indigo-700 hover:underline">Pesan produk</a>
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                @forelse ($products as $product)
                    <a href="{{ route('dashboard', ['sku' => $product['sku']]) }}#pesan" class="portal-service flex min-h-[78px] items-center gap-2 rounded-2xl border border-slate-200 bg-white p-3 sm:gap-3">
                        <x-category-icon :type="in_array($product['category'], ['game', 'pulsa', 'data', 'voucher', 'streaming'], true) ? $product['category'] : 'listrik'" :size="36" class="w-7 shrink-0 sm:w-9" />
                        <span class="min-w-0 break-words">
                            <strong class="block text-sm">{{ $product['brand'] }} · {{ $product['name'] }}</strong>
                            <span class="text-xs text-slate-600">Rp{{ number_format($product['price'], 0, ',', '.') }}{{ $product['status'] === 'active' ? '' : ' · belum dapat dipesan' }}</span>
                        </span>
                    </a>
                @empty
                    <p class="col-span-2 rounded-2xl border border-dashed p-5 text-sm text-slate-600 sm:col-span-3 lg:col-span-4">Produk akan muncul di sini saat katalog aktif.</p>
                @endforelse
            </div>
        </section>
        <section id="riwayat" class="scroll-mt-5 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-xl font-bold">Riwayat transaksi</h2>
                <a href="{{ request()->fullUrl() }}#riwayat" class="py-3 text-sm font-semibold text-indigo-700 hover:underline">Perbarui status</a>
            </div>
            @forelse ($orders as $order)
                <div class="flex flex-wrap justify-between gap-2 border-t py-4 text-sm">
                    <div class="min-w-0 break-all"><strong>{{ $order->sku }} · {{ $order->destination }} {{ $order->zone }}</strong>
                        <p class="mt-1 font-mono text-xs text-slate-600">{{ $order->ref_id }}</p>
                        <p class="mt-1 text-slate-600">{{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · {{ strtoupper($order->channel) }}</p>
                    </div>
                    <div class="min-w-0 break-all sm:text-right"><strong>Rp{{ number_format($order->price, 0, ',', '.') }}</strong>
                        <p @class([
                            'mt-1 inline-block rounded-lg px-2 py-1 text-xs font-semibold',
                            'bg-teal-50 text-teal-900' => $order->status === 'success',
                            'bg-amber-50 text-amber-900' => $order->status === 'pending',
                            'bg-rose-50 text-rose-900' => $order->status === 'failed',
                        ])>{{ ['pending' => 'Sedang diproses', 'success' => 'Berhasil', 'failed' => 'Gagal'][$order->status] }}</p>
                        @if ($order->sn)<p>SN: {{ $order->sn }}</p>@endif
                    </div>
                </div>
            @empty
                <p class="mt-3 text-sm text-slate-600">Pesanan dari panel dan API akan muncul di sini.</p>
            @endforelse
            {{ $orders->fragment('riwayat')->links() }}
        </section>
        <nav aria-label="Navigasi panel seluler" class="fixed inset-x-0 bottom-0 z-20 grid grid-cols-5 border-t border-slate-200 bg-white pb-[env(safe-area-inset-bottom)] text-xs font-semibold text-slate-700 shadow-lg lg:hidden">
            @foreach (['#beranda' => 'Beranda', '#riwayat' => 'Riwayat', '#deposit' => 'Deposit', '#mutasi' => 'Mutasi', route('profile.edit') => 'Profil'] as $href => $name)
                <a href="{{ $href }}" @class(['py-5 text-center hover:text-indigo-800', 'rounded-t-xl bg-gradient-to-b from-[#83e4d5] to-[#31c1ae] text-[#0a1938] shadow-[inset_0_-3px_0_#097c76]' => $href === '#deposit'])>{{ $name }}</a>
            @endforeach
        </nav>
        <div id="mutasi" class="grid gap-6 md:grid-cols-2">
            <x-ledger title="Mutasi saldo" :entries="$mutations" />
            <x-ledger title="Riwayat deposit" :entries="$deposits" />
        </div>
    </div>
</x-app-layout>
