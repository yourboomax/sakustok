@php($panel = request()->routeIs('member.status'))
<x-guide-layout :$panel title="Status Layanan – SakuStok H2H" description="Status pembelian dan deposit SakuStok H2H, diperbarui otomatis dari pemeriksaan sistem."
    heading="Status layanan" :lead="'Diperbarui '.$asOf.' WIB'">
    <x-slot:actions><a class="sks-secondary" href="{{ route($panel ? 'member.status' : 'status') }}">Perbarui status</a></x-slot:actions>
    <div @class(['site-width page-body' => !$panel, 'space-y-4' => $panel])>
        <dl class="status-list">
            @foreach ($services as $name => $state)
                <div>
                    <dt>{{ $name }}<span>{{ $name === 'Deposit' ? 'Pembuatan tagihan dan penambahan saldo' : 'Pesanan lewat web dan API' }}</span></dt>
                    <dd @class([
                        'is-ready' => $state === 'Siap',
                        'is-blocked' => $state === 'Terhambat',
                        'is-unknown' => $state === 'Belum terverifikasi',
                    ])>{{ $state }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="status-note">Status dapat tertunda hingga 30 detik. Jika Anda sudah mengirim pesanan atau membayar tagihan, periksa riwayat akun sebelum mencoba lagi. Untuk bantuan, <a href="{{ route($panel ? 'member.guide' : 'company.page', 'kontak') }}">hubungi kami</a> dengan menyertakan nomor referensi.</p>
    </div>
</x-guide-layout>
