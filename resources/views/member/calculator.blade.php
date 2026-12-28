@php($rp = static fn ($value) => 'Rp'.number_format($value, 0, ',', '.'))
<x-app-layout title="Kalkulator harga jual">
    <x-member-page heading="Kalkulator harga jual" description="Hitung harga untuk pelanggan dan proyeksi laba dari harga beli Anda di SakuStok.">
        <x-slot:actions>
            <a href="{{ route('prices.index') }}" class="sks-secondary"><x-sks-icon name="prices" size="17" />Daftar Harga</a>
        </x-slot:actions>
        @if ($product)
            <div class="reseller-split">
                <section class="member-card reseller-stack">
                    <x-tool-heading icon="calculator" title="Harga dan biaya" />
                    <div class="reseller-bar">
                        <div>
                            <strong class="block">{{ $product['brand'] }} · {{ $product['name'] }}</strong>
                            <span class="reseller-note">{{ $product['sku'] }} · {{ $product['status'] === 'active' ? 'Tersedia' : 'Belum dapat dipesan' }}</span>
                        </div>
                        <a class="reseller-link" href="#pilih-produk">Ganti produk</a>
                    </div>
                    <form method="GET" action="{{ route('tools.calculator') }}#hasil" class="reseller-stack grow">
                        <input type="hidden" name="sku" value="{{ $product['sku'] }}">
                        @if ($search)<input type="hidden" name="q" value="{{ $search }}">@endif
                        @if ($units !== null)
                            <label class="reseller-field">Unit per pesanan ({{ number_format($product['min_qty'], 0, ',', '.') }}–{{ number_format($product['max_qty'], 0, ',', '.') }})
                                <input type="number" name="units" inputmode="numeric" min="{{ $product['min_qty'] }}" max="{{ $product['max_qty'] }}" value="{{ $units }}" required>
                            </label>
                        @endif
                        <label class="reseller-field">Jalur pesanan
                            <select name="channel">
                                <option value="api" @selected($channel === 'api')>API · {{ auth()->user()->isSpecial() ? 'Spesial' : 'Basic' }}</option>
                                <option value="panel" @selected($channel === 'panel')>Panel manual · Basic</option>
                            </select>
                        </label>
                        <div class="reseller-pair">
                            <label class="reseller-field">Target laba (%)
                                <input type="text" name="markup" maxlength="6" inputmode="decimal" value="{{ $terms['markup'] }}" required>
                            </label>
                            <label class="reseller-field">Biaya per pesanan (Rp)
                                <input type="text" name="fee" inputmode="numeric" maxlength="10" pattern="[0-9]+" value="{{ $terms['fee'] }}" required>
                            </label>
                            <label class="reseller-field">Jumlah pesanan
                                <input type="number" name="quantity" inputmode="numeric" min="1" max="10000" value="{{ $terms['quantity'] }}" required>
                            </label>
                            <label class="reseller-field">Bulatkan ke atas
                                <select name="round">
                                    @foreach ([1,100,500,1000] as $step)
                                        <option value="{{ $step }}" @selected($terms['round'] === $step)>{{ $step === 1 ? 'Per rupiah' : 'Kelipatan '.$rp($step) }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <p class="reseller-note">Target laba dihitung dari harga beli. Biaya ditambahkan sebelum pembulatan.</p>
                        <button class="sks-primary mt-auto">Hitung harga jual</button>
                    </form>
                </section>
                <section id="hasil" class="member-card reseller-stack">
                    <x-tool-heading icon="chart" title="Hasil perhitungan" />
                    @if ($quote)
                        <div class="reseller-balance">
                            <span>Harga jual per pesanan</span>
                            <strong>{{ $rp($quote['sale']) }}</strong>
                            <span>Laba per pesanan {{ $rp($quote['profit']) }}</span>
                        </div>
                        <dl class="reseller-summary">
                            <div><dt>Harga beli {{ $special ? 'Spesial' : 'Basic' }}</dt><dd>{{ $rp($product['price']) }}{{ $units === null ? '' : ' / 1.000' }}</dd></div>
                            @if ($units !== null)<div><dt>Biaya {{ number_format($units, 0, ',', '.') }} unit</dt><dd>{{ $rp(intdiv($quote['spending'], $terms['quantity'])) }}</dd></div>@endif
                            <div><dt>Saldo untuk {{ number_format($terms['quantity'], 0, ',', '.') }} pesanan</dt><dd>{{ $rp($quote['spending']) }}</dd></div>
                            <div><dt>Omzet</dt><dd>{{ $rp($quote['revenue']) }}</dd></div>
                            <div><dt>Total laba</dt><dd>{{ $rp($quote['total_profit']) }}</dd></div>
                        </dl>
                        @if ($quote['shortage'] > 0)
                            <p class="reseller-note">Tambahan saldo yang dibutuhkan <strong>{{ $rp($quote['shortage']) }}</strong>.</p>
                        @endif
                        @if ($channel === 'panel' && auth()->user()->isSpecial())
                            <p class="text-sm text-amber-900">Pesanan manual mencabut Spesial saat saldo terpotong. Perhitungan ini tidak mengubah level.</p>
                        @endif
                        <p class="reseller-note">Perhitungan memakai harga saat ini. Periksa kembali harga sebelum menjual.</p>
                    @else
                        <p class="reseller-note">Harga belum tersedia. Pilih produk lain untuk menghitung laba.</p>
                    @endif
                </section>
            </div>
        @endif
        <section class="member-card reseller-stack" id="pilih-produk">
            <div class="reseller-bar">
                <x-tool-heading icon="search" title="Pilih produk" />
                <form method="GET" class="reseller-inline" action="{{ route('tools.calculator') }}">
                    @foreach ($terms as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <label class="reseller-field"><span class="sr-only">Nama atau SKU</span><input type="search" name="q" maxlength="64" value="{{ $search }}" placeholder="Nama atau SKU"></label>
                    <button class="sks-secondary">Cari</button>
                </form>
            </div>
            <p class="reseller-note">Harga beli {{ $special ? 'Spesial' : 'Basic' }} untuk pesanan {{ $channel === 'api' ? 'API' : 'manual' }}.</p>
            <ul class="reseller-list">
                @forelse ($products as $row)
                    <li>
                        <div class="reseller-identity">
                            <x-category-icon :type="\App\Services\MemberServices::icon($row['category'] ?? '')" :size="38" class="shrink-0" />
                            <div><strong>{{ $row['brand'] }} · {{ $row['name'] }}</strong><small>{{ $row['sku'] }} @if ($row['status'] !== 'active') · Belum dapat dipesan @endif</small></div>
                        </div>
                        <div class="reseller-receipt">
                            <strong class="tabular-nums">{{ $rp($row['price']) }}{{ isset($row['price_unit']) ? ' / 1.000' : '' }}</strong>
                            <a class="sks-secondary" href="{{ route('tools.calculator', $terms + ['sku' => $row['sku'], 'q' => $search]) }}">Pilih<span class="sr-only"> {{ $row['name'] }}</span></a>
                        </div>
                    </li>
                @empty
                    <li class="reseller-note">Tidak ada produk yang cocok. Coba SKU atau nama lain.</li>
                @endforelse
            </ul>
            {{ $products->links() }}
        </section>
    </x-member-page>
</x-app-layout>
