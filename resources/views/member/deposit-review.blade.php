<x-app-layout title="Periksa deposit">
    <x-member-page heading="Periksa deposit" description="Tagihan dibuat setelah Anda menyetujui rincian di bawah ini.">
        <form method="POST" action="{{ route('deposits.store') }}" class="member-card fund-review mx-auto"
              x-data="{ sent: false }" @submit="sent ? $event.preventDefault() : sent = true" @pageshow.window="sent = false">
            @csrf
            <input type="hidden" name="method" value="{{ $summary['method'] }}">
            <input type="hidden" name="amount" value="{{ $summary['nominal'] }}">
            <input type="hidden" name="quote" value="{{ $summary['quote'] }}">
            <div class="fund-title">
                <h2>{{ $summary['label'] }}</h2>
                <a class="reseller-link" href="{{ route('deposits.create') }}">Ubah deposit</a>
            </div>
            <x-deposit-summary :summary="$summary" />
            <p class="fund-caption">Rincian berlaku sampai {{ $summary['until'] }}. Bayar sesuai tagihan di halaman pembayaran. @if ($summary['unique']) Kode unik tidak masuk ke saldo. @endif</p>
            <x-deposit-terms confirm />
            <button class="sks-primary w-full" type="submit" :disabled="sent"><x-sks-icon name="wallet" size="18" />Buat tagihan</button>
        </form>
    </x-member-page>
</x-app-layout>
