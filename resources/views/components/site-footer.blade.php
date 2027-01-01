@props(['company' => null, 'plain' => false])
@php
    $columns = [
        'Produk' => [
            'Top up game' => route('products.type', 'game'), 'Pulsa' => route('products.type', 'pulsa'), 'Paket data' => route('products.type', 'data'),
            'Token PLN dan PPOB' => route('products.type', 'ppob'), 'Voucher' => route('products.type', 'voucher'),
        ],
        'Developer' => [
            'Dokumentasi API' => route('docs'), 'Autentikasi API' => route('docs.topic', 'autentikasi'),
            'Spesifikasi OpenAPI' => route('docs.openapi'), 'Status layanan' => route('status'),
        ],
        'SakuStok' => [
            'Tentang kami' => route('company.page', 'tentang'), 'Keunggulan' => route('company.page', 'keunggulan'),
            'Daftar harga' => route('prices.public'), 'Cara bertransaksi' => route('company.page', 'cara-kerja'),
            'Ulasan pengguna' => route('company.page', 'testimoni'), 'Pertanyaan umum' => route('company.page', 'faq'),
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
                </form>
            </section>
        @endunless
        <div class="foot-columns">
            <div class="foot-brand">
                <a href="{{ route('home') }}"><img src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" width="200" height="36" alt="SakuStok H2H"></a>
                <p>Pulsa, paket data, token PLN, voucher, dan top up game untuk Anda, pelanggan toko Anda, atau aplikasi yang terhubung lewat API H2H.</p>
                <x-support-whatsapp :company="$company ?? []" footer />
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
