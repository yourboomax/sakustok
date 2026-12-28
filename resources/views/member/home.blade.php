@php
    $member = auth()->user();
    $rupiah = static fn ($amount) => 'Rp'.number_format($amount, 0, ',', '.');
    $stats = [
        'success' => ['Berhasil', $today['success']],
        'pending' => ['Diproses', $today['pending']],
        'failed' => ['Gagal', $today['total'] - $today['success'] - $today['pending']],
    ];
@endphp
<x-app-layout title="Beranda">
    <x-member-page heading="Halo, {{ $member->name }}">
        <x-slot:actions>
            <a class="sks-secondary" href="{{ route('prices.index') }}"><x-sks-icon name="prices" size="17" />Daftar Harga</a>
            @can('active-account')
                <a class="sks-primary" href="{{ route('orders.create') }}"><x-sks-icon name="plus" size="17" />Beli produk</a>
            @endcan
        </x-slot:actions>

        @if (session('verified'))<p role="status" class="rounded-xl bg-teal-50 p-4 text-sm text-teal-900">Email Anda sudah terverifikasi.</p>@endif
        @can('reseller')
            @if ($answeredTickets > 0)
                <aside class="reseller-bar rounded-2xl border border-indigo-100 bg-white px-5 py-2 text-sm" role="status">
                    <strong>{{ $answeredTickets }} tiket sudah dijawab admin</strong>
                    <a class="reseller-link" href="{{ route('tickets.index', ['status' => 'answered']) }}">Baca balasan</a>
                </aside>
            @endif
            @if ($lowBalance)
                <aside class="reseller-bar rounded-2xl border border-amber-200 bg-amber-50 px-5 py-3 text-amber-950" role="status">
                    <div>
                        <strong class="text-sm">Saldo mencapai batas pengingat</strong>
                        <p class="mt-1 text-sm">Isi saldo untuk menjaga kelancaran pesanan.</p>
                    </div>
                    <div class="reseller-choices">
                        <a class="sks-secondary" href="{{ route('tools.balance') }}">Atur batas</a>
                        <a class="sks-primary" href="{{ route('deposits.create') }}">Isi saldo</a>
                    </div>
                </aside>
            @endif
        @endcan
        <div class="member-board">
            <div class="board-row board-summary">
                <section class="wallet-face" aria-label="Ringkasan akun" x-data="{ show: true }">
                    <svg class="wallet-rings" aria-hidden="true" viewBox="0 0 420 300" fill="none">
                        @for ($r = 0; $r < 12; $r++)
                            <ellipse cx="310" cy="146" rx="{{ 77 + $r * 11 }}" ry="{{ 110 + $r * 8 }}" transform="rotate({{ 19 + $r * 4 }} 310 146)" stroke="currentColor"/>
                        @endfor
                    </svg>
                    <div>
                        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <div class="flex items-center gap-2 font-semibold">
                                Saldo tersedia
                                <button type="button" class="flex h-9 w-10 items-center justify-center rounded-lg hover:bg-white/15" @click="show = !show"
                                        :aria-label="show ? 'Sembunyikan saldo' : 'Tampilkan saldo'">
                                    <span x-show="show"><x-sks-icon name="eye" size="18" /></span>
                                    <span x-cloak x-show="!show"><x-sks-icon name="eye-off" size="18" /></span>
                                </button>
                            </div>
                            <span class="wallet-chip"><x-sks-icon name="premium" size="16" />{{ $member->isSpecial() ? 'Spesial' : 'Basic' }}</span>
                        </div>
                        <p class="wallet-amount tabular-nums" x-show="show">{{ $rupiah($balance) }}</p>
                        <p class="wallet-amount" x-cloak x-show="!show" aria-label="Saldo disembunyikan">Rp •••••••</p>
                    </div>
                    <div class="wallet-links">
                        @can('active-account')
                            <a href="{{ route('deposits.create') }}"><img src="{{ asset('images/sakustok/services/tombol/ikon-saldo.svg') }}" width="18" height="18" alt="">{{ $depositsEnabled ? 'Isi saldo' : 'Info deposit' }}</a>
                        @endcan
                        <a href="{{ route('mutations.index') }}"><x-sks-icon name="transfer" size="18" />Mutasi saldo</a>
                    </div>
                </section>
                <section class="board-card board-metrics">
                    <div class="board-title">
                        <h2>Transaksi hari ini</h2>
                        <a href="{{ route('reports.index') }}">Laporan <x-sks-icon name="arrow" size="16" /></a>
                    </div>
                    <dl>
                        @foreach ($stats as $key => [$name, $count])
                            <div>
                                <dt><span class="dot-{{ $key }}"></span>{{ $name }}</dt>
                                <dd>{{ number_format($count, 0, ',', '.') }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    <div class="board-total">
                        <span>Total belanja</span>
                        <strong class="tabular-nums">{{ $rupiah($today['spent']) }}</strong>
                    </div>
                </section>
            </div>

            <x-member-level />
            @can('active-account')
                <section class="board-card board-services" aria-labelledby="member-services-heading">
                    <div class="board-title">
                        <h2 id="member-services-heading">Layanan</h2>
                        <a href="{{ route('prices.index', ['favorit' => 1]) }}">Favorit saya <x-sks-icon name="arrow" size="16" /></a>
                    </div>
                    @if ($featured)
                        <div class="featured-brands">
                            @foreach ($featured as $item)
                                <a class="brand-card" href="{{ route('orders.create', ['layanan' => $item['category'], 'brand' => $item['brand']]) }}">
                                    <x-brand-logo :brand="$item['brand']" :type="$item['category']" size="60" />
                                    <span class="brand-name">{{ \App\Support\ServiceBrand::label($item['brand']) }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                    @php($showDirectory = in_array(count($serviceTiles), [7,11], true))
                    <div class="tile-grid" data-size="{{ count($serviceTiles) + (int) $showDirectory }}">
                        @foreach ($serviceTiles as $tile)
                            <a class="service-tile" data-kind="{{ $tile['icon'] }}" @if ($tile['count']) href="{{ route('orders.create', $tile['params']) }}" @else aria-disabled="true" @endif>
                                <span class="kind-icon"><x-category-icon :type="$tile['icon']" :size="36" /></span>
                                <span>{{ $tile['title'] }}</span>
                                <small>{{ $tile['count'] ? number_format($tile['count'], 0, ',', '.').' produk' : 'Belum ada produk' }}</small>
                            </a>
                        @endforeach
                        @if ($showDirectory)
                            <a class="service-tile" href="{{ route('prices.index') }}">
                                <span class="kind-icon"><x-category-icon type="catalog" :size="36" /></span>
                                <span>Semua produk</span>
                                <small>Daftar harga</small>
                            </a>
                        @endif
                    </div>
                </section>
            @endcan

            <div class="board-row board-records">
                <section class="board-card">
                    <div class="board-title"><h2>Transaksi terakhir</h2><a href="{{ route('orders.history') }}">Lihat semua <x-sks-icon name="arrow" size="16" /></a></div>
                    <ul class="board-activity">
                        @forelse ($recent as $order)
                            <li>
                                <a href="{{ route('orders.show', $order) }}">
                                    <x-brand-logo :brand="$order->product?->brand" size="42" />
                                    <div class="min-w-0">
                                        <strong>{{ $order->product ? \App\Support\ServiceBrand::product($order->product->name, $order->product->brand) : $order->sku }}</strong>
                                        <span>{{ \App\Support\ServiceBrand::label($order->product?->brand) }} · {{ $order->created_at->timezone('Asia/Jakarta')->format('d/m H:i') }} WIB · {{ $order->channel === 'api' ? 'API' : 'Panel' }}</span>
                                    </div>
                                    <div class="text-right">
                                        <strong class="tabular-nums">{{ $rupiah($order->price) }}</strong>
                                        <x-member-status :value="$order->status" />
                                    </div>
                                </a>
                            </li>
                        @empty
                            <li class="sks-empty">
                                <x-sks-icon name="history" class="mx-auto mb-4 text-indigo-500" :size="34" />
                                <p class="font-bold text-slate-900">Belum ada transaksi.</p>
                                <p>Pesanan dari panel dan API akan tampil di sini.</p>
                            </li>
                        @endforelse
                    </ul>
                </section>
                <section class="board-card board-news">
                    <div class="board-title">
                        <h2>Informasi terbaru</h2>
                        <a href="{{ route('member.information') }}">Lihat semua <x-sks-icon name="arrow" size="16" /></a>
                    </div>
                    <a class="board-news-item" href="{{ route('member.status') }}">
                        <x-sks-icon name="pulse" />
                        <div>
                            <h3>Status layanan</h3>
                            <p>{{ app(\App\Services\ServiceReadiness::class)->message('Pembelian') }} {{ app(\App\Services\ServiceReadiness::class)->message('Deposit') }}</p>
                        </div>
                    </a>
                    @forelse ($announcements as $announcement)
                        <a class="board-news-item" href="{{ route('member.information') }}">
                            <x-sks-icon name="bell" />
                            <div>
                                <h3>{{ $announcement->title }}</h3>
                                <p>{{ $announcement->body }}</p>
                                <time datetime="{{ $announcement->published_at->toIso8601String() }}">{{ $announcement->published_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</time>
                            </div>
                        </a>
                    @empty
                        <a class="board-news-item" href="{{ route('member.docs', 'autentikasi') }}">
                            <x-sks-icon name="api" />
                            <div><h3>Panduan API H2H</h3><p>Pelajari autentikasi, format transaksi, dan callback.</p></div>
                        </a>
                    @endforelse
                    <a class="board-news-item" href="{{ route('member.guide', 'kontak') }}">
                        <x-sks-icon name="chat" />
                        <div><h3>Hubungi admin</h3><p>Sertakan referensi pesanan atau deposit saat meminta bantuan.</p></div>
                    </a>
                </section>
            </div>

            <section class="board-card">
                <div class="board-title">
                    <h2>Riwayat deposit</h2>
                    <a href="{{ route('deposits.history') }}">Lihat semua <x-sks-icon name="arrow" size="16" /></a>
                </div>
                <x-deposit-rows :deposits="$recentDeposits" />
                <div class="board-total">
                    <span>Refund hari ini <strong>{{ $rupiah($today['refund']) }}</strong></span>
                    <span>Koreksi hari ini <strong>{{ $rupiah($today['adjustment']) }}</strong></span>
                </div>
            </section>
        </div>
    </x-member-page>
</x-app-layout>
