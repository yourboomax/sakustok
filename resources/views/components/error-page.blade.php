@props(['code' => '500', 'title' => 'Terjadi kesalahan', 'message' => 'Permintaan Anda belum dapat diproses.'])
<x-public-layout :title="\App\Support\Seo::pageTitle($title)" :description="$message" :heading="$title" :lead="$message" plain>
    <main class="site-width page-body">
        <div class="error-actions">
            <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('home') }}" class="sks-primary">Kembali</a>
            <a href="{{ route('home') }}" class="sks-secondary">Beranda</a>
            <a href="{{ route('company.page', 'kontak') }}" class="sks-secondary">Hubungi kami</a>
        </div>
        @if ($code === '429')
            <p>Tunggu sebentar sebelum mencoba lagi.</p>
        @elseif ($code === '419')
            <p>Sesi halaman kedaluwarsa. Muat ulang halaman lalu kirim ulang formulir.</p>
        @elseif ($code === '503')
            <p>Layanan sedang dalam pemeliharaan. Coba lagi nanti.</p>
        @endif
        <p class="error-code">Kode {{ $code }}</p>
    </main>
</x-public-layout>
