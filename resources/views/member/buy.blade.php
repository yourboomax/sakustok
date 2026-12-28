@use('App\Support\GameRegion')
@use('App\Support\ServiceBrand')
@php
    $categories = \App\Actions\MemberPanel::CATEGORIES;
    $serviceName = ServiceBrand::label($initialBrand);
    $regionName = $region === null ? null : GameRegion::label($region, $initialBrand);
    $isMlbb = $initialCategory === 'game' && \App\Services\H2hPricing::brand($initialBrand) === 'mobile legends';
    $targetRegion = $verifiedTarget['region'] ?? null;
@endphp
<x-app-layout title="Beli produk">
    <x-member-page heading="Beli produk">
        <x-slot:actions>
            <a class="balance-pill" href="{{ route('mutations.index') }}"><x-sks-icon name="wallet" size="18" />Saldo <strong class="tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</strong></a>
        </x-slot:actions>
        @if ($unavailable)
            <p role="alert" class="rounded-xl bg-amber-50 p-4 text-amber-950">Produk tidak tersedia. Silakan pilih produk lain.</p>
        @endif
        <x-service-status service="Pembelian" />
        <div id="pesan" class="buy-layout" data-live-top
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
            <section class="member-card buy-main">
                <nav aria-label="Kategori layanan" class="buy-categories" data-live-links>
                    @foreach ($categories as $type => $label)
                        @continue(empty($counts[$type]) && $initialCategory !== $type)
                        <a href="{{ route('orders.create', ['layanan' => $type]) }}" @if ($initialCategory === $type) aria-current="page" @endif class="buy-category" data-kind="{{ $type }}">
                            <x-category-icon :type="\App\Services\MemberServices::icon($type)" :size="30" />
                            <span>{{ $label }}</span>
                            <small>{{ number_format($counts[$type] ?? 0, 0, ',', '.') }}</small>
                        </a>
                    @endforeach
                </nav>
                @if ($initialBrand === '')
                    <div>
                        <div class="buy-heading">
                            <h2 tabindex="-1" data-live-focus>{{ $initialSection ? \App\Services\MemberServices::SECTIONS[$initialSection][0] : 'Pilih layanan' }}</h2>
                            @if (count($brands) > 8)
                                <label class="buy-search"><span class="sr-only">Cari layanan</span>
                                    <x-sks-icon name="search" size="18" />
                                    <input type="search" x-model="q" placeholder="Cari layanan" autocomplete="off" />
                                </label>
                            @endif
                        </div>
                        @if ($brands)
                            <div class="brand-grid" data-live-links>
                                @foreach ($brands as $item)
                                    <a class="brand-card" href="{{ route('orders.create', ['layanan' => $initialCategory, 'brand' => $item['brand'], 'jenis' => $initialSection, 'region' => $item['region']]) }}"
                                       data-label="{{ ServiceBrand::label($item['brand']) }}" data-region="{{ $item['region'] }}"
                                       data-market="{{ $item['region'] ? GameRegion::label($item['region'], $item['brand']) : '' }}"
                                       x-show="!q || $matchesService($el.dataset.label, $el.dataset.market, $el.dataset.region, q)">
                                        <x-brand-card-content :brand="$item['brand']" :type="$initialCategory" :region="$item['region']" :total="$item['total']" />
                                    </a>
                                @endforeach
                            </div>
                            <p class="sks-empty" x-cloak x-show="q && ![...$root.querySelectorAll('.brand-card')].some(card => $matchesService(card.dataset.label, card.dataset.market, card.dataset.region, q))">Layanan tidak ditemukan. Coba kata lain atau cari SKU di <a class="font-bold text-indigo-700 underline" href="{{ route('prices.index') }}">Daftar harga</a>.</p>
                        @else
                            <p class="sks-empty">Belum ada produk di kategori ini.</p>
                        @endif
                    </div>
                @else
                    <div class="picked-service" data-live-links>
                        <x-brand-logo :brand="$initialBrand" :type="$initialCategory" size="72" />
                        <div class="min-w-0">
                            <p>{{ $categories[$initialCategory] }}</p>
                            <h2 tabindex="-1" data-live-focus>{{ $serviceName }}</h2>
                            @if ($regionName)<span class="region-badge"><x-region-flag :code="$region" size="16" />{{ $regionName }}</span>@endif
                        </div>
                        <a class="sks-secondary" href="{{ route('orders.create', ['layanan' => $initialCategory, 'jenis' => $initialSection]) }}">Ganti<span> layanan</span></a>
                    </div>
                    @if (count($regions) > 1)
                        <div class="region-picker">
                            <div class="buy-heading">
                                <h3 id="pilih-wilayah">Wilayah akun</h3>
                                @if ($isMlbb)
                                    @can('reseller')<a class="reseller-link" href="{{ route('tools.region') }}"><x-sks-icon name="globe" size="16" />Cek wilayah akun</a>@endcan
                                @endif
                            </div>
                            <div class="region-options" role="group" aria-labelledby="pilih-wilayah" data-live-links>
                                @foreach (array_keys($regions) as $code)
                                    <a class="region-chip" @if ($region === $code) aria-current="true" @endif
                                       href="{{ route('orders.create', ['layanan' => $initialCategory, 'brand' => $initialBrand, 'jenis' => $initialSection, 'region' => $code]) }}">
                                        <x-region-flag :code="$code" /><span>{{ GameRegion::label($code, $initialBrand) }}</span>
                                    </a>
                                @endforeach
                            </div>
                            <p>{{ $region === GameRegion::UNKNOWN ? (GameRegion::applies($initialBrand) ? 'Wilayah paket ini belum pasti. Tanyakan admin sebelum membeli.' : 'Paket reguler '.$serviceName.'. Pilih wilayah lain bila akun terdaftar di negara tersebut.') : 'Paket hanya masuk ke akun '.$serviceName.' wilayah '.$regionName.'.' }}</p>
                        </div>
                    @endif
                    @if ($targetRegion && $region !== null && $targetRegion !== $region)
                        <p role="alert" class="rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-950">Akun yang Anda periksa terdaftar di {{ GameRegion::label($targetRegion) }}, sedangkan paket di bawah untuk {{ $regionName }}. Jangan lanjutkan bila wilayahnya tidak sama.</p>
                    @endif
                    <form id="cari-nominal" method="GET" action="{{ route('orders.create') }}" data-live-filter hidden>
                        @foreach (array_filter(['layanan' => $initialCategory, 'brand' => $initialBrand, 'jenis' => $initialSection, 'region' => $region]) as $name => $value)
                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                        @endforeach
                    </form>
                    <form id="nominal" method="POST" action="{{ route('orders.store') }}" class="order-form" x-ref="form"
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
                        @if ($isMlbb)
                            <p class="mlbb-guide"><strong>Format tujuan: User ID + Zone ID</strong>Jika ID di profil tertulis <b>12345678 (1001)</b>, isi User ID <b>12345678</b> dan Zone ID <b>1001</b> tanpa tanda kurung.</p>
                        @endif
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label class="block text-sm font-semibold"><span x-text="inputMeta.destination_label || 'ID tujuan atau nomor HP'">{{ $products[0]['destination_label'] ?? 'ID tujuan atau nomor HP' }}</span>
                                <x-text-input name="destination" x-ref="destination" :data-live-keep="$initialBrand" class="mt-2 min-h-11 w-full" inputmode="text" x-bind:inputmode="inputMeta.destination_inputmode || 'text'" x-bind:pattern="inputMeta.destination_pattern || '[A-Za-z0-9][A-Za-z0-9._-]{2,31}'" x-bind:placeholder="inputMeta.destination_placeholder || 'Contoh: 081234567890 atau player_123'" required :value="isset($previous) ? $previous->destination : ($verifiedTarget['destination'] ?? old('destination'))" placeholder="Contoh: 081234567890 atau player_123" />
                            </label>
                            <label x-show="zone" class="text-sm font-semibold"><span x-text="inputMeta.zone_label || 'Zone ID'">Zone ID</span>
                                <x-text-input name="zone" x-ref="zone" :data-live-keep="$initialBrand" class="mt-2 min-h-11 w-full" inputmode="text" x-bind:inputmode="inputMeta.zone_inputmode || 'text'" x-bind:pattern="inputMeta.zone_pattern || '[A-Za-z0-9][A-Za-z0-9_-]{0,19}'" x-bind:placeholder="inputMeta.zone_placeholder || 'Contoh: 1234 atau os_asia'" :value="isset($previous) ? $previous->zone : ($verifiedTarget['zone'] ?? old('zone'))" x-bind:required="chosen?.needs_zone" x-bind:disabled="chosen ? !chosen.needs_zone : !zone" />
                            </label>
                        </div>
                        <fieldset class="min-w-0">
                            <legend class="mb-3 text-sm font-semibold">Pilih nominal</legend>
                            @if ($pages && GameRegion::applies($initialBrand))
                                <div class="variant-tools"><x-variant-kind :$kind form="cari-nominal" /></div>
                            @endif
                            @if ($pages && ($pages->total() > 24 || $search !== '' || GameRegion::applies($initialBrand)))
                                <label class="buy-search nominal-search"><span class="sr-only">Cari nominal</span>
                                    <x-sks-icon name="search" size="18" />
                                    <input type="search" name="q" form="cari-nominal" value="{{ $search }}" maxlength="64" placeholder="{{ $initialCategory === 'game' ? 'Cari nominal, misalnya 86' : 'Cari nama atau nominal' }}" autocomplete="off">
                                </label>
                            @endif
                            <div @class(['nominal-grid', 'is-short' => collect($products)->max(fn ($product) => mb_strlen($product['package'])) <= 30])>
                                @forelse ($products as $product)
                                    <div class="nominal-option">
                                        <label>
                                            <input type="radio" name="sku" x-model="sku" value="{{ $product['sku'] }}" @disabled($product['status'] !== 'active') required>
                                            <span class="nominal-name" title="{{ $product['title'] }}">{{ $product['package'] }}
                                                @if ($product['variant']['summary'])<strong class="variant-summary">{{ $product['variant']['summary'] }}</strong>@endif
                                            </span>
                                            <span class="nominal-amount">Rp{{ number_format($product['price'], 0, ',', '.') }}</span>
                                        </label>
                                        <div class="nominal-meta">
                                            <span @class(['stock-state', 'is-ready' => $product['status'] === 'active'])>{{ $product['status'] === 'active' ? 'Tersedia' : 'Tidak tersedia' }}</span>
                                            <x-product-detail-button :product="$product" :variant="$product['variant']" />
                                        </div>
                                    </div>
                                @empty
                                    <p class="sks-empty">{{ $search !== '' ? 'Nominal tidak ditemukan. Coba angka atau nama lain.' : 'Belum ada nominal untuk layanan ini.' }}</p>
                                @endforelse
                            </div>
                        </fieldset>
                        @if ($pages)<div data-live-links>{{ $pages->links() }}</div>@endif
                        <label class="flex items-start gap-3 text-sm text-slate-700"><input required type="checkbox" class="mt-0.5 rounded text-indigo-700">Saya sudah memeriksa tujuan dan nominal pesanan.</label>
                        <dialog x-ref="confirmation" aria-labelledby="konfirmasi-judul"
                                x-on:close="confirming = false; $nextTick(() => $refs.review.focus())"
                                class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl bg-white p-5 text-sm shadow-xl backdrop:bg-slate-950/60">
                            <p id="konfirmasi-judul" class="font-bold text-indigo-950">Konfirmasi pesanan</p>
                            <dl class="mt-4 space-y-2 text-indigo-950">
                                <div class="flex justify-between gap-3"><dt>Produk</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen?.title ?? '-'"></dd></div>
                                <div class="flex justify-between gap-3" x-show="chosen?.variant.summary"><dt>Rincian</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen?.variant.summary"></dd></div>
                                @if ($regionName)<div class="flex justify-between gap-3"><dt>Wilayah akun</dt><dd class="min-w-0 break-words text-right font-semibold">{{ $regionName }}</dd></div>@endif
                                <div class="flex justify-between gap-3"><dt x-text="chosen?.destination_label || 'Tujuan'">Tujuan</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="confirming ? $refs.destination.value : ''"></dd></div>
                                <div class="flex justify-between gap-3" x-show="chosen?.needs_zone"><dt x-text="chosen?.zone_label || 'Zona'"></dt><dd class="min-w-0 break-words text-right font-semibold" x-text="confirming ? $refs.zone.value : ''"></dd></div>
                                <div class="flex justify-between gap-3"><dt>Saldo sebelum bayar</dt><dd class="min-w-0 break-words text-right font-semibold">Rp{{ number_format($balance, 0, ',', '.') }}</dd></div>
                                <div class="flex justify-between gap-3"><dt>Harga</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen ? 'Rp' + chosen.price.toLocaleString('id-ID') : '-'"></dd></div>
                                <div class="flex justify-between gap-3"><dt>Saldo setelah bayar</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="chosen ? 'Rp' + ({{ $balance }} - chosen.price).toLocaleString('id-ID') : '-'"></dd></div>
                            </dl>
                            <p class="variant-warning" x-show="chosen?.variant.condition" x-text="chosen?.variant.condition"></p>
                            @if (auth()->user()->isSpecial())<p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm font-bold text-amber-950">Level berubah ke Basic saat dibayar. Hanya admin dapat memulihkannya.</p>@endif
                            <p class="mt-2 text-xs text-indigo-900">Saldo dipotong saat pesanan diterima. Refund otomatis bila pesanan dipastikan gagal.</p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <button type="button" class="sks-primary" x-ref="pay" x-bind:disabled="sent" x-on:click="submitConfirmed">Ya, bayar sekarang</button>
                                <button type="button" class="sks-secondary" x-ref="cancel" autofocus x-on:click="$refs.confirmation.close()">Periksa lagi</button>
                            </div>
                        </dialog>
                        @if (auth()->user()->isSpecial())
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm leading-6 text-amber-950">
                                <input type="checkbox" required name="confirm_level_loss" value="1" class="mt-1 h-5 w-5 shrink-0 rounded">
                                <span><strong class="block">Pesanan manual mencabut level Spesial.</strong>Saya setuju membayar harga Basic. Setelah saldo dipotong, hanya admin yang bisa memulihkan Spesial, termasuk jika pesanan kemudian gagal.</span>
                            </label>
                        @endif
                        <div class="order-submit" :class="{ 'is-chosen': chosen }">
                        <button type="submit" x-ref="review" class="sks-primary w-full" disabled x-bind:disabled="!chosen || sent || confirming || chosen.status !== 'active' || chosen.price > {{ $balance }}">
                            <span aria-live="polite" x-text="sent ? 'Mengirim pesanan…' : !chosen ? 'Pilih nominal' : chosen.status !== 'active' ? 'Belum dapat dipesan' : chosen.price > {{ $balance }} ? 'Saldo tidak cukup' : 'Periksa pesanan Rp' + chosen.price.toLocaleString('id-ID')">Pilih nominal</span>
                        </button>
                        </div>
                    </form>
                @endif
            </section>
            <aside class="member-card buy-summary">
                <h2>Ringkasan</h2>
                @if ($initialBrand === '')
                    <ol class="buy-steps">
                        <li>Pilih layanan. Nominalnya langsung tampil.</li>
                        <li>Isi ID atau nomor tujuan dengan benar.</li>
                        <li>Periksa pesanan, lalu bayar dari saldo.</li>
                    </ol>
                @else
                    <div class="summary-service">
                        <x-brand-logo :brand="$initialBrand" :type="$initialCategory" size="44" />
                        <div class="min-w-0"><strong>{{ $serviceName }}</strong><span x-text="chosen?.package ?? 'Pilih nominal'">Pilih nominal</span></div>
                    </div>
                    <dl>
                        @if ($regionName)<div><dt>Wilayah</dt><dd>{{ $regionName }}</dd></div>@endif
                        <div x-show="chosen?.variant.summary" x-cloak><dt>Rincian</dt><dd x-text="chosen?.variant.summary"></dd></div>
                        <div><dt>Harga</dt><dd class="tabular-nums" x-text="chosen ? 'Rp' + chosen.price.toLocaleString('id-ID') : '-'">-</dd></div>
                        <div><dt>Saldo</dt><dd class="tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</dd></div>
                    </dl>
                @endif
                <ul>
                    <li>Pesanan gagal dikembalikan otomatis ke saldo.</li>
                    <li>Jangan ulangi pesanan yang masih diproses.</li>
                    <li>Pesanan yang berhasil tidak bisa dibatalkan.</li>
                </ul>
                <div class="summary-links">
                    <a href="{{ route('deposits.create') }}">Isi saldo</a>
                    <a href="{{ route('prices.index', ['favorit' => 1]) }}">Favorit saya</a>
                    @can('reseller')<a href="{{ route('tools.calculator') }}">Kalkulator harga jual</a>@endcan
                </div>
            </aside>
        </div>
    </x-member-page>
</x-app-layout>
