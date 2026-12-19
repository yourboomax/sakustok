@php($categories = \App\Actions\MemberPanel::CATEGORIES)
<x-app-layout title="Beli produk">
    <x-member-page heading="Beli produk" description="Pilih layanan, isi tujuan, lalu pilih nominal. Saldo dipotong saat pesanan dibuat.">
        <x-slot:actions>
            <span class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold ring-1 ring-indigo-100">Saldo <strong class="ml-2 tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</strong></span>
        </x-slot:actions>
        @unless ($ordersEnabled)
            <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950">Pembelian belum tersedia. Anda tetap dapat melihat produk dan harga.</p>
        @endunless
        <div id="pesan" class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_320px]"
             x-data="{ products: @js($products), tab: @js($initialCategory), brand: @js($initialBrand), sku: @js($initialSku), sent: false,
                       get brands() { return [...new Set(this.products.filter(p => p.category === this.tab).map(p => p.brand))] },
                       get chosen() { return this.products.find(p => p.sku === this.sku) },
                       get zone() { return this.products.some(p => p.brand === this.brand && p.needs_zone) } }">
            <section class="member-card space-y-5">
                <div role="tablist" aria-label="Kategori layanan" class="flex flex-wrap gap-x-1 border-b border-slate-200">
                    @foreach ($categories as $type => $label)
                        <button type="button" role="tab" :aria-selected="tab === @js($type)" @click="tab = @js($type); brand = ''; sku = ''"
                                :class="tab === @js($type) ? 'border-indigo-700 text-indigo-800' : 'border-transparent text-slate-600 hover:text-indigo-800'"
                                class="min-h-11 shrink-0 border-b-2 px-4 text-sm font-semibold">{{ $label }}</button>
                    @endforeach
                </div>
                <div>
                    <h2 class="mb-3 text-sm font-semibold">1. Pilih layanan</h2>
                    <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-5">
                        <template x-for="item in brands" :key="item">
                            <button type="button" @click="brand = item; sku = ''" :aria-pressed="brand === item"
                                    :class="brand === item ? 'border-indigo-700 bg-indigo-50 text-indigo-900' : 'border-slate-200 bg-white'"
                                    class="flex min-h-20 flex-col items-center justify-center gap-2 rounded-xl border p-2 text-center text-xs font-semibold hover:border-indigo-500">
                                <span class="grid h-10 w-10 place-items-center rounded-full bg-indigo-100 text-sm font-bold text-indigo-800" x-text="item.slice(0, 2).toUpperCase()"></span>
                                <span x-text="item"></span>
                            </button>
                        </template>
                    </div>
                    <p x-show="brands.length === 0" class="rounded-xl border border-dashed border-slate-300 p-5 text-sm text-slate-600">Belum ada produk di kategori ini.</p>
                </div>
                <form method="POST" action="{{ route('orders.store') }}" x-show="brand" x-cloak class="space-y-5 border-t pt-5" @submit="sent = true">
                    @csrf
                    <input type="hidden" name="ref_id" value="{{ old('ref_id', 'WEB-'.Str::ulid()) }}">
                    <input type="hidden" name="max_price" :value="chosen?.price">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm font-semibold">2. ID tujuan atau nomor HP
                            <x-text-input name="destination" class="mt-2 min-h-11 w-full" inputmode="numeric" pattern="[0-9]{3,32}" required :value="old('destination')" placeholder="Contoh: 081234567890" />
                        </label>
                        <label x-show="zone" class="text-sm font-semibold">Zone ID
                            <x-text-input name="zone" class="mt-2 min-h-11 w-full" inputmode="numeric" pattern="[0-9]{1,12}" :value="old('zone')" x-bind:required="chosen?.needs_zone" x-bind:disabled="chosen ? !chosen.needs_zone : !zone" />
                        </label>
                    </div>
                    <fieldset>
                        <legend class="mb-3 text-sm font-semibold">3. Pilih nominal</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            @foreach ($products as $product)
                                <label x-show="brand === @js($product['brand'])" class="flex min-h-16 cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-4">
                                    <input type="radio" name="sku" x-model="sku" value="{{ $product['sku'] }}" x-bind:disabled="brand !== @js($product['brand']) || @js($product['status'] !== 'active')" required>
                                    <span class="text-sm"><strong class="block">{{ $product['name'] }}</strong>Rp{{ number_format($product['price'], 0, ',', '.') }}{{ $product['status'] === 'active' ? '' : ' · tidak tersedia' }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <label class="flex items-start gap-3 text-sm text-slate-700"><input required type="checkbox" class="mt-0.5 rounded text-indigo-700">Saya sudah memeriksa tujuan dan nominal pesanan.</label>
                    <x-portal-action icon="saldo" class="w-full" disabled x-bind:disabled="!chosen || sent || chosen.status !== 'active' || chosen.price > {{ $balance }}">
                        <span aria-live="polite" x-text="sent ? 'Mengirim pesanan…' : !chosen ? 'Pilih nominal' : chosen.status !== 'active' ? 'Belum dapat dipesan' : chosen.price > {{ $balance }} ? 'Saldo tidak cukup' : 'Bayar Rp' + chosen.price.toLocaleString('id-ID')">Pilih nominal</span>
                    </x-portal-action>
                </form>
            </section>
            <aside class="member-card space-y-4 text-sm leading-6">
                <h2 class="text-lg font-bold">Informasi</h2>
                <div>
                    <p class="font-semibold">Langkah pembelian</p>
                    <ol class="mt-1 list-decimal space-y-1 pl-5 text-slate-700">
                        <li>Pilih kategori dan layanan.</li>
                        <li>Isi ID tujuan, serta Zone ID bila diminta.</li>
                        <li>Pilih nominal dan periksa harga.</li>
                        <li>Konfirmasi; status tampil di Riwayat transaksi.</li>
                    </ol>
                </div>
                <div class="border-t pt-4">
                    <p class="font-semibold">Ketentuan</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5 text-slate-700">
                        <li>Pesanan gagal dikembalikan otomatis ke saldo.</li>
                        <li>Jangan ulangi pesanan yang masih diproses.</li>
                        <li>Pastikan tujuan benar; pesanan berhasil tidak dapat dibatalkan.</li>
                    </ul>
                </div>
                <a href="{{ route('deposits.create') }}" class="inline-block font-bold text-indigo-700 hover:underline">Isi saldo</a>
            </aside>
        </div>
    </x-member-page>
</x-app-layout>
