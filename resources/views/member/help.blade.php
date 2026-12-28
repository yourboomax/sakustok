@php
    [$heading, $description] = [
        'ketentuan' => ['Persyaratan Layanan', 'Aturan akun, pembelian, saldo, dan deposit.'],
        'faq' => ['Pertanyaan Umum', 'Pembelian, deposit, status transaksi, dan integrasi API.'],
        'kontak' => ['Hubungi Admin', 'Kendala transaksi, tagihan deposit, dan integrasi API.'],
        'cara-kerja' => ['Cara Bertransaksi', 'Langkah dari persiapan akun sampai pesanan pertama.'],
    ][$page];
@endphp
<x-app-layout :title="$heading">
    <x-member-page :$heading :$description>
        <div @class(['member-card', 'guide-article' => in_array($page, ['ketentuan', 'cara-kerja'], true)])>
            @switch($page)
                @case('ketentuan')
                    <x-company-terms panel />
                    @break
                @case('faq')
                    <x-company-faq :items="$faq" :$minimum panel />
                    @break
                @case('kontak')
                    <x-company-contact :$company panel />
                    @break
                @default
                    <x-company-steps :$minimum panel />
            @endswitch
        </div>
    </x-member-page>
</x-app-layout>
