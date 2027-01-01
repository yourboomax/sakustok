@use('App\Support\GameRegion')
@use('App\Support\ServiceBrand')
@php
    $current = $initialSection ?? $initialCategory;
    $sectionTitle = $tabs[$current]['title'] ?? \App\Actions\MemberPanel::CATEGORIES[$initialCategory];
    $place = array_filter(['layanan' => $initialCategory, 'jenis' => $initialSection]);
    $names = array_values(array_unique(array_column($brands, 'brand')));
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
             x-data="orderForm(@js($products), @js($initialSku), {{ $balance }}, @js($previous->quantity ?? null), {{ \App\Services\H2hPricing::MAX_PRICE }}, @js($perThousand))">
            <section class="member-card buy-main">
                <label class="buy-switch" x-cloak>Jenis layanan
                    <select data-service-switch>
                        @foreach ($tabs as $key => $tab)
                            <option value="{{ $key }}" @selected($key === $current)>{{ $tab['title'] }}</option>
                        @endforeach
                    </select>
                </label>
                <nav aria-label="Jenis layanan" class="buy-tabs" data-live-links>
                    @foreach ($tabs as $key => $tab)
                        <a href="{{ route('orders.create', array_filter(['layanan' => $tab['type'], 'jenis' => $tab['slugs'] ? $key : null])) }}" @if ($key === $current) aria-current="page" @endif>
                            <x-category-icon :type="$tab['icon']" :size="20" /><span>{{ $tab['title'] }}</span>
                        </a>
                    @endforeach
                </nav>
                <div @class(['buy-title', 'has-operator' => $phone && !isset($previous)])>
                    @if ($initialBrand !== '')<x-brand-logo :brand="$initialBrand" :type="$initialCategory" size="40" />@endif
                    <div class="min-w-0">
                        <h2 tabindex="-1" data-live-focus>{{ $initialBrand === '' || $phone ? $sectionTitle : $serviceName }}</h2>
                        @if ($initialBrand !== '')<p>{{ $phone ? $serviceName : $sectionTitle }}@if ($regionName) · {{ $regionName }}@endif</p>@endif
                    </div>
                    @unless ($phone || $names === [] || isset($previous))
                        <form method="GET" action="{{ route('orders.create') }}" data-live-filter class="buy-picker">
                            @foreach ($place as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                            <label><span class="sr-only">Layanan</span>
                                <select name="brand">
                                    <option value="">Pilih {{ $initialCategory === 'game' ? 'game' : 'layanan' }}</option>
                                    @foreach ($names as $name)<option value="{{ $name }}" @selected($name === $initialBrand)>{{ ServiceBrand::label($name) }}</option>@endforeach
                                </select>
                            </label>
                            <x-live-submit />
                        </form>
                    @endunless
                </div>
                @if ($phone && ! isset($previous))
                    @if ($initialBrand === '')
                        <label class="buy-field"><span><i>1</i>Nomor HP</span>
                            <x-text-input name="destination" data-operator data-live-keep="hp" inputmode="tel" autocomplete="off" maxlength="16" placeholder="08xx xxxx xxxx" />
                            <small>Operator mengikuti awalan nomor. Untuk 0851, pilih by.U atau Telkomsel.</small>
                        </label>
                    @endif
                    <div class="operator-list" role="group" aria-label="Operator" data-live-links>
                        @foreach ($names as $name)
                            <a href="{{ route('orders.create', [...$place, 'brand' => $name]) }}" data-operator-link="{{ mb_strtolower($name) }}" @if ($name === $initialBrand) aria-current="true" @endif>
                                <x-brand-logo :brand="$name" type="pulsa" size="24" />{{ ServiceBrand::label($name) }}
                            </a>
                        @endforeach
                    </div>
                    @if ($initialBrand === '')<p class="sks-empty">{{ $names ? 'Isi nomor HP atau pilih operator untuk melihat nominal.' : 'Belum ada produk di kategori ini.' }}</p>@endif
                @elseif ($initialBrand === '')
                    @if ($brands)
                        @if (count($brands) > 12)
                            <label class="buy-search"><span class="sr-only">Cari layanan</span>
                                <x-sks-icon name="search" size="17" />
                                <input type="search" x-model="q" placeholder="Cari layanan" autocomplete="off" />
                            </label>
                        @endif
                        <div class="brand-grid" data-live-links>
                            @foreach ($brands as $item)
                                <a class="brand-card" href="{{ route('orders.create', [...$place, 'brand' => $item['brand'], 'region' => $item['region']]) }}"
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
                @endif
                @if ($initialBrand !== '')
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
                                       href="{{ route('orders.create', [...$place, 'brand' => $initialBrand, 'region' => $code]) }}">
                                        <x-region-flag :code="$code" size="16" /><span>{{ GameRegion::label($code, $initialBrand) }}</span>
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
                        @foreach (array_filter([...$place, 'brand' => $initialBrand, 'region' => $region]) as $name => $value)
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
                                @if ($previous->quantity !== null)
                                    Pesanan sebelumnya: {{ number_format($previous->quantity, 0, ',', '.') }} unit seharga Rp{{ number_format($previous->price, 0, ',', '.') }}. Isi kembali keterangan yang diminta.
                                @elseif ($previous->price != $products[0]['price'])
                                    <strong class="block">Harga berubah dari Rp{{ number_format($previous->price, 0, ',', '.') }} menjadi Rp{{ number_format($products[0]['price'], 0, ',', '.') }}.</strong>
                                @endif
                            </p>
                        @endisset
                        <input type="hidden" name="max_price" :value="total">
                        @unless ($phone)<p class="buy-step"><i>1</i>Data tujuan</p>@endunless
                        <div class="buy-target">
                            <label class="block text-sm font-semibold">@if ($phone)<span class="buy-step"><i>1</i>Nomor HP</span>@else<span x-text="inputMeta.destination_label || 'ID tujuan atau nomor HP'">{{ $products[0]['destination_label'] ?? 'ID tujuan atau nomor HP' }}</span>@endif
                                <x-text-input name="destination" x-ref="destination" :data-live-keep="$phone ? 'hp' : $initialBrand" :data-operator="$phone && !isset($previous)" class="mt-1 w-full" inputmode="text" x-bind:inputmode="inputMeta.destination_inputmode || 'text'" x-bind:pattern="inputMeta.destination_pattern || '[A-Za-z0-9][A-Za-z0-9._-]{2,31}'" x-bind:placeholder="inputMeta.destination_placeholder || 'Contoh: 081234567890 atau player_123'" required :value="isset($previous) ? $previous->destination : ($verifiedTarget['destination'] ?? old('destination'))" placeholder="Contoh: 081234567890 atau player_123" />
                            </label>
                            <label x-show="zone" class="text-sm font-semibold"><span x-text="inputMeta.zone_label || 'Zone ID'">Zone ID</span>
                                <x-text-input name="zone" x-ref="zone" :data-live-keep="$initialBrand" class="mt-1 w-full" inputmode="text" x-bind:inputmode="inputMeta.zone_inputmode || 'text'" x-bind:pattern="inputMeta.zone_pattern || '[A-Za-z0-9][A-Za-z0-9_-]{0,19}'" x-bind:placeholder="inputMeta.zone_placeholder || 'Contoh: 1234 atau os_asia'" :value="isset($previous) ? $previous->zone : ($verifiedTarget['zone'] ?? old('zone'))" x-bind:required="chosen?.needs_zone" x-bind:disabled="chosen ? !chosen.needs_zone : !zone" />
                            </label>
                        </div>
                        @if ($isMlbb)
                            <p class="mlbb-guide"><strong>Format tujuan: User ID + Zone ID</strong> Profil 12345678 (1001) diisi User ID <b>12345678</b> dan Zone ID <b>1001</b>.</p>
                        @endif
                        <fieldset class="min-w-0">
                            <legend class="buy-step"><i>2</i>{{ $perThousand ? 'Pilih layanan' : 'Pilih nominal' }}</legend>
                            @if ($pages && $services)
                                <div class="variant-tools"><x-service-kind :$services :$service form="cari-nominal" />
                                    <span class="text-sm text-slate-600" data-live-summary>{{ number_format($pages->total(), 0, ',', '.') }} layanan · Tarif per 1.000</span>
                                </div>
                            @endif
                            @if ($kinds)
                                <div class="variant-tools"><x-variant-kind :$kinds :$kind form="cari-nominal" /></div>
                            @endif
                            @if ($pages && ($pages->total() > 24 || $search !== '' || $kinds || $services))
                                <label class="buy-search nominal-search"><span class="sr-only">{{ $perThousand ? 'Cari layanan' : 'Cari nominal' }}</span>
                                    <x-sks-icon name="search" size="18" />
                                    <input type="search" name="q" form="cari-nominal" value="{{ $search }}" maxlength="64" placeholder="{{ $initialCategory === 'game' ? 'Cari nominal, misalnya 86' : ($perThousand ? 'Cari layanan atau SKU' : 'Cari nama atau nominal') }}" autocomplete="off">
                                </label>
                            @endif
                            @if ($perThousand && $products)
                                <label class="buy-field">Pilih layanan pada halaman ini
                                    <select name="sku" x-model="sku" required>
                                        <option value="">Pilih layanan</option>
                                        @foreach ($products as $product)
                                            <option value="{{ $product['sku'] }}" @disabled($product['status'] !== 'active')>{{ $product['sku'] }} · {{ $product['package'] }} · Rp{{ number_format($product['price'], 0, ',', '.') }} / 1.000{{ $product['status'] !== 'active' ? ' · Tidak tersedia' : '' }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                @foreach ($products as $product)
                                    <div x-cloak x-show="sku === @js($product['sku'])" class="flex items-center justify-between gap-2 text-sm">
                                        <span class="min-w-0 break-words">{{ $product['package'] }}</span>
                                        <x-product-detail-button :product="$product" :variant="$product['variant']" />
                                    </div>
                                @endforeach
                            @else
                            <div @class(['nominal-grid', 'is-short' => $initialCategory === 'game' || collect($products)->max(fn ($product) => mb_strlen($product['package'])) <= 30])>
                                @forelse ($products as $product)
                                    <div class="nominal-option">
                                        <label>
                                            <input type="radio" name="sku" x-model="sku" value="{{ $product['sku'] }}" @disabled($product['status'] !== 'active') required>
                                            <span class="nominal-name" title="{{ $product['title'] }}">
                                                {{ $product['package'] }}
                                                @if ($product['status'] === 'active')<span class="sr-only">Tersedia</span>@else<span class="stock-state">Tidak tersedia</span>@endif
                                                @if ($product['variant']['summary'])<strong class="variant-summary">{{ $product['variant']['summary'] }}</strong>@endif
                                            </span>
                                            <span @class(['nominal-amount', 'is-wide' => $product['price'] >= 100000])>Rp{{ number_format($product['price'], 0, ',', '.') }}</span>
                                        </label>
                                        <div class="nominal-meta">
                                            <x-product-detail-button :product="$product" :variant="$product['variant']" />
                                        </div>
                                    </div>
                                @empty
                                    <p class="sks-empty">{{ $perThousand ? 'Tidak ada layanan yang cocok. Ubah jenis atau pencarian.' : ($search !== '' ? 'Nominal tidak ditemukan. Coba angka atau nama lain.' : 'Belum ada nominal untuk layanan ini.') }}</p>
                                @endforelse
                            </div>
                            @endif
                        </fieldset>
                        @if ($pages)<div data-live-links>{{ $pages->links() }}</div>@endif
                        @if ($perThousand)<x-order-quantity />@endif
                        <label class="flex items-start gap-3 text-sm text-slate-700"><input required type="checkbox" class="mt-0.5 rounded text-indigo-700">Saya sudah memeriksa tujuan dan {{ $perThousand ? 'jumlah' : 'nominal' }} pesanan.</label>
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
                                @if ($perThousand)
                                    <div class="flex justify-between gap-3" x-show="chosen?.price_unit"><dt>Tarif per 1.000</dt><dd class="font-semibold" x-text="chosen ? 'Rp' + format(chosen.price) : ''"></dd></div>
                                    <div class="flex justify-between gap-3" x-show="chosen?.price_unit"><dt>Jumlah pesanan</dt><dd class="font-semibold" x-text="format(quantity)"></dd></div>
                                @endif
                                <div class="flex justify-between gap-3"><dt>Saldo sebelum bayar</dt><dd class="min-w-0 break-words text-right font-semibold">Rp{{ number_format($balance, 0, ',', '.') }}</dd></div>
                                <div class="flex justify-between gap-3"><dt>{{ $perThousand ? 'Total bayar' : 'Harga' }}</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="total ? 'Rp' + format(total) : '-'"></dd></div>
                                <div class="flex justify-between gap-3"><dt>Saldo setelah bayar</dt><dd class="min-w-0 break-words text-right font-semibold" x-text="total ? 'Rp' + format({{ $balance }} - total) : '-'"></dd></div>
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
                        <button type="submit" x-ref="review" class="sks-primary w-full" disabled x-bind:disabled="!canPay || confirming">
                            <span aria-live="polite" x-text="action">{{ $perThousand ? 'Pilih layanan' : 'Pilih nominal' }}</span>
                        </button>
                        </div>
                    </form>
                @endif
            </section>
            <aside class="member-card buy-summary">
                <h2>Ringkasan</h2>
                @if ($initialBrand === '')
                    <ol class="buy-steps">
                        <li>{{ $perThousand ? 'Pilih platform dan jenis layanan.' : ($phone ? 'Isi nomor HP. Operatornya langsung dikenali.' : 'Pilih layanan. Nominalnya langsung tampil.') }}</li>
                        <li>{{ $perThousand ? 'Isi tujuan publik dan jumlah pesanan.' : ($phone ? 'Pilih nominal yang diperlukan.' : 'Isi ID atau nomor tujuan dengan benar.') }}</li>
                        <li>Periksa pesanan, lalu bayar dari saldo.</li>
                    </ol>
                @else
                    <div class="summary-service">
                        <x-brand-logo :brand="$initialBrand" :type="$initialCategory" size="44" />
                        <div class="min-w-0"><strong>{{ $serviceName }}</strong><span x-text="chosen?.package ?? @js($perThousand ? 'Pilih layanan' : 'Pilih nominal')"></span></div>
                    </div>
                    <dl>
                        @if ($regionName)<div><dt>Wilayah</dt><dd>{{ $regionName }}</dd></div>@endif
                        <div x-show="chosen?.variant.summary" x-cloak><dt>Rincian</dt><dd x-text="chosen?.variant.summary"></dd></div>
                        @if ($perThousand)
                            <div x-show="chosen?.price_unit" x-cloak><dt>Tarif per 1.000</dt><dd x-text="chosen ? 'Rp' + format(chosen.price) : ''"></dd></div>
                            <div x-show="chosen?.price_unit" x-cloak><dt>Jumlah</dt><dd x-text="quantity ? format(quantity) : '—'"></dd></div>
                        @endif
                        <div><dt>{{ $perThousand ? 'Total bayar' : 'Harga' }}</dt><dd class="tabular-nums" x-text="total ? 'Rp' + format(total) : '-'">-</dd></div>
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
