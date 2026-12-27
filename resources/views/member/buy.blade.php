@php($categories = \App\Actions\MemberPanel::CATEGORIES)
<x-app-layout title="Beli produk">
    <x-member-page heading="Beli produk" description="Pilih layanan, isi tujuan, lalu pilih nominal. Saldo dipotong saat pesanan dibuat.">
        <x-slot:actions>
            <span class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold ring-1 ring-indigo-100">Saldo <strong class="ml-2 tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</strong></span>
        </x-slot:actions>
        <form action="{{ route('prices.index') }}" method="GET" class="member-card flex flex-wrap items-center gap-3 text-sm">
            <input type="search" aria-label="Cari nama atau SKU" name="q" maxlength="64" placeholder="Cari nama atau SKU" class="min-h-11 min-w-0 flex-auto rounded-lg border-slate-300">
            <button class="sks-primary"><x-sks-icon name="search" size="17" />Cari produk</button>
            @can('reseller')<a class="reseller-link" href="{{ route('tools.calculator') }}">Kalkulator harga jual</a>@endcan
        </form>
        @if ($unavailable)
            <p role="alert" class="rounded-xl bg-amber-50 p-4 text-amber-950">Produk tidak tersedia. Silakan pilih produk lain.</p>
        @endif
        <x-service-status service="Pembelian" />
        <div id="pesan" class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_320px]"
             x-data="{ products: @js($products), sku: @js($initialSku), q: '', sent: false, confirming: false,
                       reviewOrder() {
                           if (this.sent || this.confirming || this.chosen?.status !== 'active' || this.chosen.price > {{ $balance }}) return;
                           this.confirming = true;
                           this.$refs.confirmation.showModal();
                       },
                       submitConfirmed() {
                           if (this.sent || !this.confirming || !this.$refs.confirmation.open || !this.$refs.form.reportValidity()) return;
                           this.sent = true;
                           this.$refs.form.submit();
                       },
                       get chosen() { return this.products.find(p => p.sku === this.sku) },
                       get inputMeta() { return this.chosen ?? this.products[0] ?? {} },
                       get zone() { return this.products.some(p => p.needs_zone) } }">
            <section class="member-card min-w-0 space-y-5">
                <nav aria-label="Kategori layanan" class="buy-categories">
                    @foreach ($categories as $type => $label)
                        <a href="{{ route('orders.create', ['layanan' => $type]) }}" @if ($initialCategory === $type) aria-current="page" @endif
                           class="buy-category">
                            <span>{{ $label }}</span><small>{{ number_format($counts[$type] ?? 0, 0, ',', '.') }}</small>
                        </a>
                    @endforeach
                    <a class="buy-category" href="{{ route('prices.index', ['favorit' => 1]) }}"><span>Favorit saya</span><x-sks-icon name="prices" size="15" /></a>
                </nav>
                <div>
                    <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                        <h2 class="text-sm font-semibold">1. Pilih layanan @if ($initialSection)· {{ \App\Services\MemberServices::SECTIONS[$initialSection][0] }}@endif</h2>
                        @if (count($brands) > 8)
                            <label class="w-full text-sm sm:w-64"><span class="sr-only">Cari layanan</span>
                                <x-text-input type="search" x-model="q" class="min-h-11 w-full" placeholder="Cari layanan…" />
                            </label>
                        @endif
                    </div>
                    @if ($brands)
                        <div class="brand-grid">
                            @foreach ($brands as $item)
                                <a href="{{ route('orders.create', ['layanan' => $initialCategory, 'brand' => $item['brand'], 'jenis' => $initialSection]) }}#nominal"
                                   x-show="!q || @js(mb_strtolower($item['brand'])).includes(q.toLowerCase())"
                                   @if ($initialBrand === $item['brand']) aria-current="true" @endif
                                   @class(['flex min-h-20 flex-col items-center justify-center gap-1 rounded-xl border p-2 text-center text-xs font-semibold hover:border-indigo-500', 'border-indigo-700 bg-indigo-50 text-indigo-900' => $initialBrand === $item['brand'], 'border-slate-200 bg-white' => $initialBrand !== $item['brand']])>
                                    <span class="grid h-10 w-10 place-items-center rounded-full bg-indigo-100 text-sm font-bold text-indigo-800">{{ mb_strtoupper(mb_substr($item['brand'], 0, 2)) }}</span>
                                    <span class="brand-name">{{ $item['brand'] }}</span>
                                    <span class="text-[11px] font-normal text-slate-500">{{ $item['total'] }} produk</span>
                                </a>
                            @endforeach
                        </div>
                    @else
                        <p class="rounded-xl border border-dashed border-slate-300 p-5 text-sm text-slate-600">Belum ada produk di kategori ini.</p>
                    @endif
                </div>
                @if ($initialBrand !== '')
                    <form id="nominal" method="POST" action="{{ route('orders.store') }}" class="scroll-mt-6 space-y-5 border-t pt-5" x-ref="form"
                          x-on:input="if (confirming) $refs.confirmation.close()" x-on:submit.prevent="reviewOrder">
                        @csrf
                        <input type="hidden" name="ref_id" value="{{ 'WEB-'.Str::ulid() }}">
                        @isset($previous)
                            <p class="rounded-xl bg-indigo-50 p-4 text-sm text-indigo-950">
                                Beli lagi merupakan pesanan baru. Periksa kembali tujuan dan harga sebelum membayar.
                                @if ($previous->price != $products[0]['price'])
                                    <strong class="block">Harga berubah dari Rp{{ number_format($previous->price, 0, ',', '.') }} menjadi Rp{{ number_format($products[0]['price'], 0, ',', '.') }}.</strong>
                                @endif
                            </p>
                        @endisset
                        <input type="hidden" name="max_price" :value="chosen?.price">
                        @php($isMlbb = $initialCategory === 'game' && \App\Services\H2hPricing::brand($initialBrand) === 'mobile legends')
                        <div class="reseller-bar">
                            <p class="text-sm text-slate-600">Layanan: <strong class="text-slate-900">{{ $initialBrand }}</strong></p>
                            @if ($isMlbb)
                                @can('reseller')<a class="reseller-link" href="{{ route('tools.region') }}"><x-sks-icon name="globe" size="16" />Cek Region MLBB</a>@endcan
                            @endif
                        </div>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label class="block text-sm font-semibold">2. <span x-text="inputMeta.destination_label || 'ID tujuan atau nomor HP'">{{ $products[0]['destination_label'] ?? 'ID tujuan atau nomor HP' }}</span>
                                <x-text-input name="destination" x-ref="destination" class="mt-2 min-h-11 w-full" inputmode="text" x-bind:inputmode="inputMeta.destination_inputmode || 'text'" x-bind:pattern="inputMeta.destination_pattern || '[A-Za-z0-9][A-Za-z0-9._-]{2,31}'" x-bind:placeholder="inputMeta.destination_placeholder || 'Contoh: 081234567890 atau player_123'" required :value="isset($previous) ? $previous->destination : ($verifiedTarget['destination'] ?? old('destination'))" placeholder="Contoh: 081234567890 atau player_123" />
                            </label>
                            <label x-show="zone" class="text-sm font-semibold"><span x-text="inputMeta.zone_label || 'Zone ID'">Zone ID</span>
                                <x-text-input name="zone" x-ref="zone" class="mt-2 min-h-11 w-full" inputmode="text" x-bind:inputmode="inputMeta.zone_inputmode || 'text'" x-bind:pattern="inputMeta.zone_pattern || '[A-Za-z0-9][A-Za-z0-9_-]{0,19}'" x-bind:placeholder="inputMeta.zone_placeholder || 'Contoh: 1234 atau os_asia'" :value="isset($previous) ? $previous->zone : ($verifiedTarget['zone'] ?? old('zone'))" x-bind:required="chosen?.needs_zone" x-bind:disabled="chosen ? !chosen.needs_zone : !zone" />
                            </label>
                        </div>
                        <fieldset class="min-w-0">
                            <legend class="mb-3 text-sm font-semibold">3. Pilih nominal</legend>
                            <div class="nominal-grid">
                                @forelse ($products as $product)
                                    <div class="nominal-option">
                                        <label>
                                            <input type="radio" name="sku" x-model="sku" value="{{ $product['sku'] }}" @disabled($product['status'] !== 'active') required>
                                            <span class="nominal-name">{{ $product['name'] }}</span>
                                            <span class="nominal-amount">Rp{{ number_format($product['price'], 0, ',', '.') }}</span>
                                        </label>
                                        <div class="nominal-meta">
                                            <span>{{ $product['status'] === 'active' ? 'Tersedia' : 'Tidak tersedia' }}</span>
                                            <x-product-detail-button :product="$product" />
                                        </div>
                                    </div>
                                @empty
                                    <p class="text-sm text-slate-600">Belum ada nominal untuk layanan ini.</p>
                                @endforelse
                            </div>
                        </fieldset>
                        @if ($pages){{ $pages->fragment('nominal')->links() }}@endif
                        <label class="flex items-start gap-3 text-sm text-slate-700"><input required type="checkbox" class="mt-0.5 rounded text-indigo-700">Saya sudah memeriksa tujuan dan nominal pesanan.</label>
                        <dialog x-ref="confirmation" aria-labelledby="konfirmasi-judul"
                                x-on:close="confirming = false; $nextTick(() => $refs.review.focus())"
                                class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl bg-white p-5 text-sm shadow-xl backdrop:bg-slate-950/60">
                            <p id="konfirmasi-judul" class="font-bold text-indigo-950">Konfirmasi pesanan</p>
                            <dl class="mt-4 space-y-2 text-indigo-950">
                                <div class="flex justify-between gap-3"><dt>Produk</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen?.name ?? '-'"></dd></div>
                                <div class="flex justify-between gap-3"><dt>Tujuan</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="confirming ? $refs.destination.value : ''"></dd></div>
                                <div class="flex justify-between gap-3" x-show="chosen?.needs_zone"><dt x-text="chosen?.zone_label || 'Zona'"></dt><dd class="min-w-0 break-words text-right font-semibold" x-text="confirming ? $refs.zone.value : ''"></dd></div>
                                <div class="flex justify-between gap-3"><dt>Saldo sebelum bayar</dt><dd class="min-w-0 break-words text-right font-semibold">Rp{{ number_format($balance, 0, ',', '.') }}</dd></div>
                                <div class="flex justify-between gap-3"><dt>Harga</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen ? 'Rp' + chosen.price.toLocaleString('id-ID') : '-'"></dd></div>
                                <div class="flex justify-between gap-3"><dt>Saldo setelah bayar</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen ? 'Rp' + ({{ $balance }} - chosen.price).toLocaleString('id-ID') : '-'"></dd></div>
                            </dl>
                            @if (auth()->user()->isSpecial())<p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm font-bold text-amber-950">Level berubah ke Basic saat dibayar. Hanya admin dapat memulihkannya.</p>@endif
                            <p class="mt-2 text-xs text-indigo-900">Saldo dipotong saat pesanan diterima. Refund otomatis bila pesanan dipastikan gagal.</p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <button type="button" class="min-h-11 rounded-xl bg-indigo-700 px-4 font-semibold text-white hover:bg-indigo-800" x-ref="pay" x-bind:disabled="sent" x-on:click="submitConfirmed">Ya, bayar sekarang</button>
                                <button type="button" class="min-h-11 rounded-xl bg-white px-4 font-semibold text-indigo-800 ring-1 ring-indigo-200 hover:bg-indigo-100" x-ref="cancel" autofocus x-on:click="$refs.confirmation.close()">Periksa lagi</button>
                            </div>
                        </dialog>
                        @if (auth()->user()->isSpecial())
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm leading-6 text-amber-950">
                                <input type="checkbox" required name="confirm_level_loss" value="1" class="mt-1 h-5 w-5 shrink-0 rounded">
                                <span><strong class="block">Pesanan manual mencabut level Spesial.</strong>Saya setuju membayar harga Basic. Setelah saldo dipotong, hanya admin yang bisa memulihkan Spesial, termasuk jika pesanan kemudian gagal.</span>
                            </label>
                        @endif
                        <button type="submit" x-ref="review" class="sks-primary w-full" disabled x-bind:disabled="!chosen || sent || confirming || chosen.status !== 'active' || chosen.price > {{ $balance }}">
                            <span aria-live="polite" x-text="sent ? 'Mengirim pesanan…' : !chosen ? 'Pilih nominal' : chosen.status !== 'active' ? 'Belum dapat dipesan' : chosen.price > {{ $balance }} ? 'Saldo tidak cukup' : 'Periksa pesanan Rp' + chosen.price.toLocaleString('id-ID')">Pilih nominal</span>
                        </button>
                    </form>
                @endif
            </section>
            <aside class="member-card space-y-4 text-sm leading-6">
                <h2 class="text-lg font-bold">Informasi</h2>
                <div>
                    <p class="font-semibold">Langkah pembelian</p>
                    <ol class="mt-1 list-decimal space-y-1 pl-5 text-slate-700">
                        <li>Pilih kategori dan layanan.</li>
                        <li>Isi ID tujuan, serta Zone ID bila diminta.</li>
                        <li>Pilih nominal dan periksa harga.</li>
                        <li>Konfirmasi pesanan lalu cek statusnya di Riwayat.</li>
                    </ol>
                </div>
                <div class="border-t pt-4">
                    <p class="font-semibold">Ketentuan</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5 text-slate-700">
                        <li>Pesanan gagal dikembalikan otomatis ke saldo.</li>
                        <li>Jangan ulangi pesanan yang masih diproses.</li>
                        <li>Pastikan tujuan benar. Pesanan yang berhasil tidak bisa dibatalkan.</li>
                    </ul>
                </div>
                <a href="{{ route('deposits.create') }}" class="inline-flex min-h-11 items-center font-bold text-indigo-700 hover:underline">Isi saldo</a>
            </aside>
        </div>
    </x-member-page>
</x-app-layout>
