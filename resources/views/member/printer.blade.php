<x-app-layout title="Cara Pakai Printer">
    <x-member-page heading="Cara Pakai Printer" description="Siapkan printer dan cetak contoh struk sebelum melayani pelanggan.">
        <x-slot:actions>
            <a href="{{ route('orders.history') }}" class="sks-secondary">Riwayat transaksi</a>
        </x-slot:actions>
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="devices" title="Siapkan printer termal" />
                <ol class="website-steps">
                    <li><strong>Pasang kertas dan nyalakan printer</strong><p>Gunakan kertas sesuai ukuran printer. Untuk gulungan 58 mm, SakuStok memakai lebar cetak hingga 48 mm.</p></li>
                    <li><strong>Hubungkan ke HP atau komputer</strong><p>Gunakan USB atau pasangkan lewat pengaturan Bluetooth. Jika nama printer belum muncul, cek aplikasi atau driver resmi perangkat.</p></li>
                    <li><strong>Periksa pratinjau</strong><p>Pilih Cetak contoh, lalu pilih printer dan ukuran kertas. Gunakan skala 100% dan matikan header serta footer. Pastikan kedua tanda tepi terlihat.</p></li>
                    <li><strong>Cetak dari riwayat</strong><p>Buka transaksi berhasil, pilih Cetak struk, lalu periksa tujuan dan nomor seri sebelum menyerahkan struk ke pelanggan.</p></li>
                </ol>
            </section>
            <section class="member-card reseller-stack">
                <x-tool-heading icon="pages" title="Contoh struk" />
                <div class="guide-slip">
                    <strong>CONTOH STRUK</strong>
                    <span>Lebar cetak 48 mm</span>
                    <b>| 0123456789 ABCDEF |</b>
                    <span>Periksa tanda kiri dan kanan</span>
                </div>
                <p class="reseller-note">Contoh ini tidak memakai data pelanggan. Anda juga dapat memilih Simpan sebagai PDF di dialog cetak perangkat.</p>
                <button type="button" class="sks-primary mt-auto" @click="window.print()">Cetak contoh</button>
            </section>
        </div>
        <section class="member-card reseller-stack">
            <x-tool-heading icon="shield" title="Sebelum membagikan struk" />
            <p class="reseller-note">Harga beli, saldo dan level reseller tidak tampil pada struk pelanggan. Periksa pratinjau karena struk asli dapat memuat nomor tujuan dan kode voucher produk. Bagikan hanya kepada pemesan.</p>
        </section>
        <article class="customer-receipt" aria-label="Contoh struk">
            <h2>CONTOH STRUK</h2>
            <p>Lebar cetak 48 mm</p>
            <p class="my-2 flex justify-between border-y border-dashed py-2"><span>|</span><span>0123456789 ABCDEF</span><span>|</span></p>
            <p>Periksa tanda kiri dan kanan</p>
        </article>
    </x-member-page>
</x-app-layout>
