@php($showcase = $attributes->get('showcase', false))
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0f1833">
    <title>{{ $attributes->get('title', 'Akun saya') }} · SakuStok H2H</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-account font-sans antialiased">
    <main @class(['account-page', 'has-showcase' => $showcase])>
        <section class="account-surface">
            <a class="account-logo" href="{{ route('home') }}"><x-application-logo /></a>
            <div class="account-form">{{ $slot }}</div>
            <a class="account-back" href="{{ route('home') }}">Kembali ke beranda</a>
        </section>
        @if ($showcase)
            <aside class="account-aside">
                <h2>Satu saldo deposit untuk pulsa, PPOB, dan top up game</h2>
                <ul>
                    @foreach ([
                        ['order', 'Beli untuk diri sendiri dan keluarga tanpa perlu memiliki toko.'],
                        ['history', 'Simpan produk favorit dan lihat kembali nomor seri di riwayat.'],
                        ['prices', 'Untuk reseller, hitung laba dan cetak struk atas nama toko.'],
                    ] as [$icon, $text])
                        <li><x-sks-icon :name="$icon" size="20" />{{ $text }}</li>
                    @endforeach
                </ul>
                <div class="account-brands" aria-hidden="true">
                    @foreach (['Mobile Legends', 'Free Fire', 'Telkomsel', 'Indosat', 'PLN', 'PUBG Mobile'] as $brand)
                        <x-brand-logo :$brand size="52" />
                    @endforeach
                </div>
            </aside>
        @endif
    </main>
</body>
</html>
