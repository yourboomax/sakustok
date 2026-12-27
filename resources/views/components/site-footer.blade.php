@props(['company' => null, 'plain' => false])
@php
    $products = route('company.page', 'produk');
    $columns = [
        'Produk' => [
            'Top up game' => $products.'#game', 'Pulsa' => $products.'#pulsa', 'Paket data' => $products.'#data',
            'Token PLN dan PPOB' => $products.'#ppob', 'Voucher' => $products.'#voucher',
        ],
        'Developer' => [
            'Dokumentasi API' => route('docs'), 'Autentikasi API' => route('docs').'#autentikasi',
            'Spesifikasi OpenAPI' => route('docs.openapi'), 'Status layanan' => route('status'),
        ],
        'SakuStok' => [
            'Tentang kami' => route('company.page', 'tentang'), 'Harga reseller' => route('home').'#harga',
            'Ulasan reseller' => route('company.page', 'testimoni'), 'Pertanyaan umum' => route('company.page', 'faq'),
            'Hubungi kami' => route('company.page', 'kontak'),
        ],
        'Legal' => [
            'Ketentuan layanan' => route('company.page', 'ketentuan'), 'Kebijakan privasi' => route('company.page', 'privasi'),
        ],
    ];
@endphp
<footer class="site-foot">
    <div class="site-width">
        @unless ($plain)
            <section id="newsletter" class="foot-news" aria-labelledby="news-heading">
                <div>
                    <h2 id="news-heading">Kabar produk dan pembaruan API</h2>
                    <p>Produk baru, perubahan format transaksi, dan jadwal pemeliharaan langsung ke email Anda.</p>
                </div>
                <form method="POST" action="{{ route('company.subscribe') }}">
                    @csrf
                    <x-bot-guard form="newsletter" />
                    <label><span class="sr-only">Alamat email</span><input name="newsletter_email" type="email" required autocomplete="email" maxlength="254" placeholder="Alamat email"></label>
                    <button type="submit">Berlangganan</button>
                    @error('newsletter_email')<p role="alert">{{ $message }}</p>@enderror
                    @if (session('subscribed'))<p role="status">{{ session('subscribed') }}</p>@endif
                </form>
            </section>
        @endunless
        <div class="foot-columns">
            <div class="foot-brand">
                <a href="{{ route('home') }}"><img src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" width="200" height="36" alt="SakuStok H2H"></a>
                <p>Server H2H pulsa, paket data, PPOB, voucher, dan top up game untuk konter, server pulsa, dan toko online.</p>
                @foreach (['support_email' => 'mailto:', 'hotline' => 'tel:'] as $key => $scheme)
                    @continue(blank($company[$key] ?? null))
                    <a class="foot-contact" href="{{ $scheme.preg_replace('/[^\w.@+-]/', '', $company[$key]) }}">{{ $company[$key] }}</a>
                @endforeach
                @if (filled($company['address'] ?? null))
                    <address>{{ $company['address'] }}</address>
                @endif
            </div>
            @foreach ($columns as $heading => $links)
                <nav aria-label="{{ $heading }}">
                    <h2>{{ $heading }}</h2>
                    @foreach ($links as $label => $href)
                        <a href="{{ $href }}">{{ $label }}</a>
                    @endforeach
                </nav>
            @endforeach
        </div>
        <div class="foot-legal">
            <p>© {{ now()->year }} SakuStok. Hak cipta dilindungi.</p>
            <p>Logo operator, game, dan biller adalah milik pemegang mereknya masing-masing.</p>
        </div>
    </div>
</footer>
