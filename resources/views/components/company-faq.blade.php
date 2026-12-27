@props(['items', 'minimum', 'compact' => false])
<section id="faq" class="faq">
    <div class="faq-intro">
        <h2>{{ $compact ? 'Pertanyaan reseller' : 'Transaksi, deposit, dan API' }}</h2>
        <p>Minimal deposit Rp{{ number_format($minimum, 0, ',', '.') }}. Lihat <a href="{{ route('status') }}">status layanan</a> sebelum mengirim pesanan atau mengisi saldo.</p>
        @if ($compact)
            <a class="site-text-link" href="{{ route('company.page', 'faq') }}">Semua pertanyaan <x-sks-icon name="arrow" size="16" /></a>
        @else
            <a class="sks-secondary" href="{{ route('company.page', 'kontak') }}"><x-sks-icon name="chat" size="18" /> Hubungi kami</a>
        @endif
    </div>
    <div class="faq-list">
        @foreach ($items as $question => $answer)
            <details>
                <summary>{{ $question }}<x-sks-icon name="down" size="18" /></summary>
                <p>{{ $answer }}</p>
            </details>
        @endforeach
    </div>
</section>
