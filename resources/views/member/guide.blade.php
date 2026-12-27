<x-app-layout title="Cara Jadi Reseller">
    <x-member-page heading="Cara Jadi Reseller" description="Siapkan toko, isi saldo, lalu pilih cara menerima pesanan.">
        <x-slot:actions>
            <a class="sks-secondary" href="{{ route('tickets.create') }}">Hubungi admin</a>
            <a class="sks-primary" href="{{ route('prices.index') }}">Daftar harga</a>
        </x-slot:actions>
        <section class="member-card reseller-stack">
            <x-tool-heading icon="user" title="Persiapan akun" />
            <ul class="guide-links">
                @foreach ([
                    ['Nama toko', filled($member->store_name) ? 'Sudah diisi' : 'Isi untuk struk', route('profile.edit').'#identitas', 'user'],
                    ['Verifikasi dua langkah', $member->hasTwoFactor() ? 'Aktif' : 'Amankan akun', route('two-factor.show'), 'shield'],
                    ['Saldo deposit', $funded ? 'Saldo tersedia' : 'Lihat cara deposit', route('deposits.create'), 'wallet'],
                ] as [$label, $hint, $url, $icon])
                    <li>
                        <a href="{{ $url }}">
                            <x-sks-icon :name="$icon" />
                            <span><strong>{{ $label }}</strong><small>{{ $hint }}</small></span>
                            <x-sks-icon name="arrow" size="16" />
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
        <div class="reseller-pair">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="order" title="Pesan lewat panel" />
                <ol class="website-steps">
                    <li><strong>Pilih produk</strong><p>Lihat stok dan harga Basic. Gunakan kalkulator untuk menghitung harga jual ke pelanggan.</p></li>
                    <li><strong>Periksa sebelum membayar</strong><p>Masukkan tujuan dan nominal. Cocokkan lagi dengan pelanggan. Saldo deposit harus cukup untuk seluruh pesanan.</p></li>
                    <li><strong>Pantau sampai selesai</strong><p>Untuk pesanan yang masih diproses, tunggu pembaruan di Riwayat. Setelah berhasil, Anda bisa mencetak struk.</p></li>
                </ol>
                <div class="reseller-choices mt-auto">
                    <a class="sks-secondary" href="{{ route('tools.calculator', ['channel' => 'panel']) }}">Hitung harga</a>
                    <a class="sks-secondary" href="{{ route('tools.printer') }}">Panduan struk</a>
                </div>
            </section>
            <section class="member-card reseller-stack">
                <x-tool-heading icon="api" title="Hubungkan toko via API" />
                <ol class="website-steps">
                    <li><strong>{{ $sandbox ? 'Kunci Development tersedia' : 'Buat kunci Development' }}</strong><p>Buka Pengaturan API, pilih Development, lalu buat kunci. Simpan API key dan secret di server saat keduanya ditampilkan.</p></li>
                    <li><strong>Cocokkan format di Playground API</strong><p>Bandingkan request, response, dan callback dengan keluaran server Anda. Saldo dan level tidak berubah.</p></li>
                    <li><strong>{{ $production ? 'Periksa pengaturan Production' : 'Siapkan akses Production' }}</strong><p>Atur IP server dan alamat callback. Saat layanan aktif, pakai kunci Production dan satu referensi unik per pesanan.</p></li>
                </ol>
                <div class="reseller-choices mt-auto">
                    <a class="sks-primary" href="{{ route('credentials.index', ['mode' => 'sandbox']) }}">Pengaturan API</a>
                    <a class="sks-secondary" href="{{ route('integration.playground') }}">Playground API</a>
                </div>
            </section>
        </div>
        <section class="member-card reseller-stack">
            <x-tool-heading icon="award" :title="$member->isSpecial() ? 'Harga API Anda sudah Spesial' : 'Harga API Anda masih Basic'" />
            @if ($member->h2h_level === 'revoked')
                <p class="reseller-note">Spesial telah dicabut karena pembelian manual. Hanya admin yang dapat memulihkannya. Transaksi API berikutnya tetap menggunakan harga Basic sampai ada pemulihan.</p>
            @else
                <p class="reseller-note">Setelah satu transaksi API Production berhasil, pesanan API berikutnya memakai harga Spesial. Jika Anda berbelanja manual lewat panel saat Spesial, level dicabut saat saldo dipotong. Hanya admin yang dapat memulihkannya.</p>
            @endif
            <div class="reseller-bar">
                <p class="reseller-note">Akses Premium untuk transfer dan voucher diberikan terpisah oleh admin.</p>
                <a class="reseller-link" href="{{ route('network.index') }}">Pelajari downline <x-sks-icon name="arrow" size="16" /></a>
            </div>
        </section>
    </x-member-page>
</x-app-layout>
