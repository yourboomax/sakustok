<x-app-layout title="Pembuatan Website">
    <x-member-page heading="Pembuatan Website" description="Diskusikan toko top up baru atau sambungkan toko Anda ke SakuStok.">
        <x-slot:actions>
            <a class="sks-secondary" href="{{ route('tickets.index', ['topic' => 'website']) }}">Pengajuan saya</a>
        </x-slot:actions>
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="devices" title="Kebutuhan toko" />
                <form method="POST" action="{{ route('website.store') }}" class="reseller-stack" x-data="submitState" @submit="begin">
                    @csrf
                    <input type="hidden" name="request_id" value="{{ $requestId }}">
                    <label class="reseller-field">Jenis bantuan
                        <select name="package">
                            @foreach (\App\Models\MemberTicket::PACKAGES as $key => $title)
                                <option value="{{ $key }}">{{ $title }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="reseller-pair">
                        <label class="reseller-field">Nama toko
                            <input type="text" required name="subject" value="{{ auth()->user()->store_name }}" minlength="3" maxlength="60" placeholder="Nama toko Anda">
                        </label>
                        <label class="reseller-field">Domain (opsional)
                            <input type="text" name="domain" inputmode="url" maxlength="120" placeholder="tokosaya.id" spellcheck="false" autocapitalize="none">
                        </label>
                    </div>
                    <label class="reseller-field">Rencana dan fitur
                        <textarea name="body" rows="5" required minlength="10" maxlength="3000" placeholder="Contoh, toko top up game dengan katalog harga, cek ID pemain, dan riwayat pesanan."></textarea>
                    </label>
                    <p class="reseller-note">Jangan cantumkan kata sandi, kunci API, atau akses hosting.</p>
                    <button type="submit" class="sks-primary" :disabled="submitting">Kirim kebutuhan ke admin</button>
                </form>
            </section>
            <aside class="member-card reseller-stack">
                <x-tool-heading icon="pages" title="Setelah pengajuan" />
                <ol class="website-steps">
                    <li><strong>Terima nomor tiket</strong><p>Rencana toko tersimpan di Tiket bantuan. Anda dapat menambahkan rincian kapan saja selama tiket terbuka.</p></li>
                    <li><strong>Diskusikan dengan admin</strong><p>Sepakati fitur, biaya, dan jadwal terlebih dahulu. Pengajuan ini tidak memotong saldo atau mendaftarkan domain.</p></li>
                    <li><strong>Siapkan integrasi</strong><p>Jika Anda sudah punya developer, gunakan kunci Development untuk menyelesaikan alur pesanan dan callback sebelum menerima pelanggan.</p></li>
                </ol>
                <div class="reseller-choices mt-auto">
                    <a href="{{ route('member.docs') }}" class="sks-secondary">Dokumentasi API</a>
                    <a href="{{ route('integration.playground') }}" class="sks-secondary">Playground API</a>
                </div>
            </aside>
        </div>
        @if ($recent->isNotEmpty())
            <section class="member-card reseller-stack">
                <x-tool-heading icon="history" title="Pengajuan terakhir" />
                <ul class="reseller-list">
                    @foreach ($recent as $ticket)
                        <li><a class="reseller-link" href="{{ route('tickets.show', $ticket->id) }}">{{ $ticket->reference() }} · {{ $ticket->subject }}</a>
                            <span class="reseller-pill">{{ \App\Models\MemberTicket::STATES[$ticket->status] }}</span></li>
                    @endforeach
                </ul>
            </section>
        @endif
    </x-member-page>
</x-app-layout>
