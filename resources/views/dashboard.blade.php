<x-app-layout>
    <div id="beranda" class="mx-auto max-w-6xl space-y-5 px-4 pb-28 pt-5 text-slate-900 sm:px-6 lg:pb-12">
        <header class="portal-hero flex flex-wrap items-center justify-between gap-5 overflow-hidden rounded-3xl p-6 sm:p-8">
            <div class="min-w-0 break-words">
                <h1 class="text-xl font-bold">Halo, {{ auth()->user()->name }}</h1>
                <p class="mt-5 text-sm text-indigo-100">Saldo tersedia</p>
                <p class="mt-1 text-3xl font-bold tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <x-portal-action href="#deposit" icon="saldo">Isi saldo</x-portal-action>
                <x-portal-action href="#riwayat" icon="panel" tone="putih">Riwayat</x-portal-action>
            </div>
        </header>
        <nav aria-label="Pintasan member" class="grid grid-cols-4 gap-2 rounded-2xl border border-slate-200 bg-white p-3 sm:grid-cols-8 sm:p-5">
            @foreach ([['game', 'Top up game', route('dashboard', ['layanan' => 'game']).'#pesan'], ['pulsa', 'Pulsa', route('dashboard', ['layanan' => 'pulsa']).'#pesan'], ['dompet', 'Deposit', '#deposit'], ['data', 'Harga', '#harga'], ['voucher', 'Mutasi', '#mutasi'], ['streaming', 'Riwayat', '#riwayat'], ['api', 'API H2H', route('credentials.index')], ['listrik', 'Panduan', route('docs')]] as [$icon, $label, $url])
                <a href="{{ $url }}" class="flex flex-col items-center gap-2 rounded-xl py-3 text-center text-xs font-semibold hover:bg-indigo-50 sm:text-sm"><x-category-icon :type="$icon" :size="36" />{{ $label }}</a>
            @endforeach
        </nav>
        @if ($mode !== 'live')
            <p class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950"><strong>Mode {{ $mode === 'mock' ? 'demo lokal' : 'pengujian' }}.</strong> Saldo dan pesanan di sini tidak menggunakan uang sungguhan.</p>
        @endif
        @if (session('notice'))
            <p role="status" class="rounded-xl bg-teal-50 p-4 font-semibold text-teal-900">{{ session('notice') }}</p>
        @endif
        <x-input-error :messages="$errors->all()" />
        <div id="pesan" class="grid scroll-mt-5 items-start gap-6 lg:grid-cols-3">
            <section class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7 lg:col-span-2">
                <h2 class="text-xl font-bold">Buat pesanan</h2>
                @if (! collect($products)->contains('status', 'active'))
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
                        <button type="submit" disabled :disabled="!chosen || sent || chosen.price > {{ $balance }}" class="min-h-12 w-full rounded-xl bg-indigo-700 px-5 py-3 font-bold text-white hover:bg-indigo-800 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-600" x-text="sent ? 'Mengirim pesanan…' : !chosen ? 'Pilih nominal' : chosen.price > {{ $balance }} ? 'Saldo tidak cukup' : 'Bayar Rp' + chosen.price.toLocaleString('id-ID')">Pilih nominal</button>
                    </form>
                @endif
            </section>
            <aside id="deposit" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="bg-[#0A1938] p-6 text-white">
                    <p class="text-sm text-slate-200">Saldo tersedia</p>
                    <p class="mt-2 text-3xl font-bold tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</p>
                    <a href="#mutasi" class="mt-3 inline-block text-sm font-semibold text-teal-200 hover:underline">Lihat mutasi saldo →</a>
                </div>
                <form method="POST" action="{{ route('deposits.store') }}" class="space-y-4 p-6" x-data="{ sent: false }" @submit="sent = true">
                    @csrf
                    <h2 class="text-lg font-bold">Isi saldo</h2>
                    <label class="block text-sm font-semibold">Metode pembayaran
                        <select name="method" required class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal">
                            @foreach (config('h2h.tripay.methods') as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-semibold">Nominal (rupiah)
                        <x-text-input name="amount" type="number" class="mt-2 min-h-11 w-full" :min="config('h2h.tripay.minimum')" max="10000000" required :value="old('amount', 50000)" />
                    </label>
                    <p class="text-sm text-slate-600">Minimal Rp{{ number_format(config('h2h.tripay.minimum'), 0, ',', '.') }}. {{ $mode === 'mock' ? 'Simulasi tanpa biaya.' : 'Periksa biaya sebelum membayar di halaman pembayaran.' }}</p>
                    <button :disabled="sent" class="min-h-11 w-full rounded-xl border border-indigo-600 px-4 py-3 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-60">{{ $mode === 'mock' ? 'Tambah saldo simulasi' : 'Lanjut ke pembayaran' }}</button>
                </form>
            </aside>
        </div>
        <section id="harga" class="scroll-mt-5">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div><p class="text-xs font-bold uppercase tracking-widest text-indigo-700">Daftar harga</p><h2 class="mt-1 text-xl font-bold">Layanan tersedia</h2></div>
                <a href="#pesan" class="py-3 text-sm font-semibold text-indigo-700 hover:underline">Pesan produk →</a>
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                @forelse ($products as $product)
                    @if ($product['status'] === 'active')
                        <a href="{{ route('dashboard', ['sku' => $product['sku']]) }}#pesan" class="flex min-h-[78px] items-center gap-3 rounded-2xl border border-slate-200 bg-white p-3 transition hover:border-indigo-300 hover:shadow-sm"><x-category-icon :type="$product['category'] === 'pulsa' ? 'pulsa' : 'game'" :size="36" /><span class="min-w-0"><strong class="block truncate text-sm">{{ $product['name'] }}</strong><span class="text-xs text-slate-600">Rp{{ number_format($product['price'], 0, ',', '.') }}</span></span></a>
                    @endif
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
                        <p class="mt-1 text-slate-600">{{ $order->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB · {{ $order->mode === 'sandbox' ? 'Sandbox' : strtoupper($order->channel) }}</p>
                    </div>
                    <div class="min-w-0 break-all sm:text-right"><strong>Rp{{ number_format($order->price, 0, ',', '.') }}</strong>
                        <p>{{ ['pending' => 'Sedang diproses', 'success' => 'Berhasil', 'failed' => 'Gagal'][$order->status] }}</p>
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
                <a href="{{ $href }}" @class(['py-5 text-center hover:text-indigo-800', 'rounded-t-xl bg-indigo-700 text-white hover:bg-indigo-800 hover:!text-white' => $href === '#deposit'])>{{ $name }}</a>
            @endforeach
        </nav>
        <div id="mutasi" class="grid gap-6 md:grid-cols-2">
            <x-ledger title="Mutasi saldo" :entries="$mutations" />
            <x-ledger title="Riwayat deposit" :entries="$deposits" />
        </div>
    </div>
</x-app-layout>
