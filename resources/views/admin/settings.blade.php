<x-admin.layout title="Pengaturan">
    <x-admin.card title="Saldo dan harga">
        <form method="POST" action="{{ route('admin.configure') }}" class="grid items-end gap-4 sm:grid-cols-2">
            @csrf
            <x-admin.field name="min_deposit" label="Minimal deposit (Rp)" type="number" :value="$min_deposit" min="10000" max="10000000" />
            <x-admin.field name="default_margin" label="Margin awal produk baru (Rp)" type="number" :value="$default_margin" min="0" max="10000000" />
            <x-admin.field name="site_name" label="Nama situs di header publik (kosongkan untuk bawaan)" :value="$site_name" :required="false" maxlength="60" />
            <x-admin.field name="maintenance_message" label="Pesan pemeliharaan (kosongkan untuk menonaktifkan banner)" :value="$maintenance_message" :required="false" maxlength="300" />
            <x-admin.field name="password" label="Kata sandi admin" type="password" />
            <x-admin.button>Simpan pengaturan</x-admin.button>
        </form>
        <p class="text-sm text-slate-600">Perubahan minimum berlaku untuk deposit berikutnya. Margin produk yang sudah ada tidak ikut berubah.</p>
    </x-admin.card>
    <x-admin.card title="Harga H2H per merek" id="harga-h2h">
        <p class="text-sm leading-6 text-slate-600">Basic berlaku untuk pembelian manual dan pesanan API pertama. Setelah satu transaksi API produksi berhasil, member memperoleh harga Spesial untuk pesanan API berikutnya. Pesanan manual mencabut level Spesial.</p>
        @foreach ($pricingRules as $brand => $rates)
            <div class="flex flex-wrap justify-between gap-2 rounded-xl bg-indigo-50 p-4 text-sm">
                <strong>{{ $pricingBrands[$brand] ?? Str::title($brand) }}</strong>
                <span>Basic {{ \App\Services\H2hPricing::percent($rates['basic_bps']) }}% · Spesial {{ \App\Services\H2hPricing::percent($rates['special_bps']) }}%</span>
            </div>
        @endforeach
        <form method="POST" action="{{ route('admin.pricing.brand') }}" class="grid items-end gap-4 sm:grid-cols-2" x-data="{ rates: @js($pricingRules), selected: '', basic: '', special: '' }">
            @csrf
            <label class="block text-sm font-semibold sm:col-span-2">Merek
                <select name="brand" required x-model="selected" @change="basic = ((rates[$event.target.value]?.basic_bps ?? 300) / 100).toFixed(2).replace('.', ','); special = ((rates[$event.target.value]?.special_bps ?? 200) / 100).toFixed(2).replace('.', ',')" class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm">
                    <option value="">Pilih merek</option>
                    @foreach ($pricingBrands + array_combine(array_keys($pricingRules), array_keys($pricingRules)) as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <x-admin.field name="basic" label="Basic (% dari modal)" x-model="basic" inputmode="decimal" placeholder="3,00" />
            <x-admin.field name="special" label="Spesial (% dari modal)" x-model="special" inputmode="decimal" placeholder="2,00" />
            <x-admin.field name="password" label="Kata sandi admin" type="password" />
            <x-admin.button>Simpan tarif H2H</x-admin.button>
        </form>
        <p class="text-sm leading-6 text-slate-600">Persentase dihitung dari modal, dibulatkan ke atas dalam rupiah. Margin minimum tiap SKU tetap berlaku. Contoh modal Rp100.000 dengan tarif 3% dan 2% menghasilkan Rp103.000 dan Rp102.000 jika batas minimum terpenuhi. Isi kedua tarif dengan 0 untuk memakai margin rupiah saja. Perubahan berlaku saat sinkronisasi berikutnya untuk produk yang tidak dikunci.</p>
    </x-admin.card>
    <x-admin.card title="Tarif layanan deposit" id="tarif-deposit">
        <a class="reseller-link" href="{{ route('admin.binance.index') }}">Atur kurs dan periksa bukti Binance Pay</a>
        <p class="text-sm leading-6 text-slate-600">Tarif berlaku untuk semua metode TriPay. Binance Pay memakai kurs tersendiri. Biaya admin menambah total bayar, potongan layanan mengurangi saldo masuk. MDR QRIS tetap ditanggung SakuStok. Tagihan yang sudah terbit tidak berubah.</p>
        <form method="POST" action="{{ route('admin.deposit-tariff.update') }}" class="space-y-4"
              x-data="depositTariff(@js((string) $depositTariff->admin), @js($depositTariff->percent()), @js($depositTariff->unique))">
            @csrf
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="admin_fee" label="Biaya admin per deposit (Rp)" type="number" :value="$depositTariff->admin" x-model="admin" min="0" max="10000" step="1" />
                <x-admin.field name="deduction_percent" label="Potongan dari nominal (%)" :value="$depositTariff->percent()" x-model="percent" inputmode="decimal" maxlength="5" />
            </div>
            <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm font-semibold text-slate-800">
                <input type="hidden" name="unique_enabled" value="0">
                <input type="checkbox" name="unique_enabled" value="1" x-model="unique" @checked($depositTariff->unique) class="h-5 w-5 rounded text-indigo-700">
                Tambahkan kode unik Rp1–Rp999 ke total bayar
            </label>
            <p class="text-xs leading-5 text-slate-600">Kode unik membedakan tagihan aktif dan tidak menambah saldo member. Nilainya terlihat sebelum member menyetujui pembayaran.</p>
            <div class="flex flex-wrap gap-2" x-cloak aria-label="Contoh tarif">
                <button type="button" class="min-h-11 rounded-xl bg-indigo-50 px-3 text-sm font-bold text-indigo-800 hover:bg-indigo-100"
                        @click="admin = '0'; percent = '0,7'; unique = true">Contoh 0,7% + kode unik</button>
                <button type="button" class="min-h-11 rounded-xl bg-slate-100 px-3 text-sm font-bold text-slate-800 hover:bg-slate-200"
                        @click="admin = '0'; percent = '0'; unique = false">Nolkan tarif</button>
            </div>
            <div x-cloak class="rounded-2xl bg-slate-50 p-4 text-sm leading-6 text-slate-700" role="status">
                <p class="font-semibold">Contoh untuk nominal Rp100.000<span x-show="unique"> dengan contoh kode unik Rp458</span></p>
                <p x-show="!example">Isi biaya Rp0–Rp10.000 dan potongan 0–10% dengan maksimal dua angka desimal.</p>
                <div x-show="example" class="mt-2 grid gap-3 sm:grid-cols-3">
                    <p>Total bayar <strong class="block text-lg tabular-nums text-indigo-800" x-text="example?.total"></strong></p>
                    <p>Potongan <strong class="block text-lg tabular-nums" x-text="example?.deduction"></strong></p>
                    <p>Saldo masuk <strong class="block text-lg tabular-nums text-teal-800" x-text="example?.credit"></strong></p>
                </div>
                <p class="mt-2 text-xs text-slate-600">Contoh tanpa biaya kanal pelanggan. Jika ada, biaya kanal ditampilkan sebelum member menyetujui tagihan.</p>
            </div>
            <div class="grid items-end gap-4 sm:grid-cols-2">
                <x-admin.field name="reason" label="Alasan perubahan tarif" minlength="5" maxlength="250" />
                <x-admin.field name="password" label="Kata sandi admin" type="password" />
            </div>
            <x-admin.button>Simpan tarif deposit</x-admin.button>
        </form>
    </x-admin.card>
    <x-admin.card title="Metode deposit" id="metode-deposit">
        <p class="text-sm text-slate-600">Pilih metode TriPay untuk tagihan baru. Tagihan yang sudah terbit tetap dapat dibayar sampai batas waktunya.</p>
        @if (\App\Services\Deposits\TripayChannels::enabled())
            <p class="text-sm text-slate-600">Member hanya melihat metode yang juga aktif di merchant TriPay. Kedua QRIS memerlukan biaya pelanggan nol. Biaya di gerai mencakup biaya kasir tambahan.</p>
        @endif
        @if ($depositMethods)
            <form method="POST" action="{{ route('admin.deposit-methods.update') }}" class="space-y-4">
                @csrf
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($depositMethods as $code => $label)
                        <x-admin.field :name="'methods['.$code.']'" :label="$label"
                            :options="['on' => 'Aktif', 'off' => 'Nonaktif']"
                            :value="isset($activeMethods[$code]) ? 'on' : 'off'" />
                    @endforeach
                </div>
                <p class="text-sm text-slate-600">Pilihan ini hanya berlaku untuk TriPay. Kelola <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.binance.index') }}">Binance Pay</a> secara terpisah. Matikan <a class="font-semibold text-indigo-700 underline" href="{{ route('admin.deposits.activation') }}">saklar aktivasi deposit</a> untuk menghentikan semua tagihan baru.</p>
                <div class="grid items-end gap-4 sm:grid-cols-2">
                    <x-admin.field name="password" label="Kata sandi admin" type="password" />
                    <x-admin.button>Simpan metode deposit</x-admin.button>
                </div>
            </form>
        @else
            <p class="text-sm text-amber-800">Belum ada metode deposit TriPay yang dikonfigurasi di server.</p>
        @endif
    </x-admin.card>
    <x-admin.card title="Retensi log">
        <p class="text-sm text-slate-600">Atur berapa lama log operasional disimpan sebelum dihapus otomatis.</p>
        <a href="{{ route('admin.retention') }}" class="inline-flex min-h-11 items-center font-bold text-indigo-700 hover:underline">Atur retensi log</a>
    </x-admin.card>
    <x-admin.card title="Integrasi">
        @if (\App\Services\Suppliers\SharedCatalog::enabled())
            <div class="rounded-xl bg-indigo-50 p-4 text-sm leading-6 text-indigo-950">
                <strong>Akun pemasok bersama Omnisaku</strong>
                <p>Saldo pemasok dipakai bersama. Saldo deposit member dan harga jual tetap terpisah.</p>
                <p>Katalog bertanda tangan · {{ \App\Services\Suppliers\SharedCatalog::fresh() ? 'Masih berlaku' : 'Belum tersedia atau kedaluwarsa' }}</p>
                <p>Pesanan baru · {{ \App\Services\TradingMode::ordersEnabled() ? 'Jalur pemasok siap' : 'Diblokir' }}</p>
            </div>
        @endif
        <p>Driver: {{ config('h2h.driver') }} · Antrean: {{ config('queue.default') }}</p>
        <p class="text-sm text-slate-600">Mode dan kredensial pembayaran hanya bisa dikonfigurasi di server. Panel tidak menampilkan rahasia.</p>
    </x-admin.card>
</x-admin.layout>
