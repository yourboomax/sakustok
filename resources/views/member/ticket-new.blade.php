<x-app-layout title="Buat tiket">
    <x-member-page heading="Buat tiket" description="Jelaskan kebutuhan Anda untuk dibaca dan ditanggapi langsung oleh admin.">
        <x-slot:actions><a href="{{ route('tickets.index') }}" class="sks-secondary">Tiket saya</a></x-slot:actions>
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="chat" title="Detail bantuan" />
                <form method="POST" action="{{ route('tickets.store') }}" class="reseller-stack" x-data="submitState" @submit="begin">
                    @csrf
                    <input type="hidden" name="request_id" value="{{ $requestId }}">
                    @if ($reference)
                        <input type="hidden" name="topic" value="{{ $topic }}">
                        <input type="hidden" name="reference" value="{{ request('reference') }}">
                        <p class="rounded-xl bg-indigo-50 p-4 text-sm text-indigo-950">{{ \App\Models\MemberTicket::SUBJECTS[$topic] }} · <strong>{{ $reference }}</strong></p>
                    @else
                        <label class="reseller-field">Topik
                            <select name="topic">
                                @foreach (array_diff_key(\App\Models\MemberTicket::SUBJECTS, ['order' => true, 'deposit' => true]) as $key => $title)
                                    <option value="{{ $key }}" @selected($key === $topic)>{{ $title }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label class="reseller-field">Judul
                        <input type="text" name="subject" required minlength="3" maxlength="120" placeholder="Ringkas kendala Anda">
                    </label>
                    <label class="reseller-field">Pesan
                        <textarea name="body" rows="5" required minlength="10" maxlength="3000" placeholder="Apa yang terjadi dan kapan Anda mengalaminya?"></textarea>
                    </label>
                    <p class="reseller-note">Jangan sertakan kata sandi, kunci API, PIN, kode voucher, atau kode verifikasi.</p>
                    <button class="sks-primary" :disabled="submitting">Kirim tiket</button>
                </form>
            </section>
            <aside class="member-card reseller-stack">
                <x-tool-heading icon="history" title="Bantuan terkait pesanan" />
                <p class="reseller-note">Buka detail transaksi atau riwayat deposit, lalu pilih bantuan pada baris yang sesuai. Referensi akan terisi otomatis.</p>
                <a class="sks-secondary" href="{{ route('orders.history') }}">Riwayat transaksi</a>
                <a class="sks-secondary" href="{{ route('deposits.history') }}">Riwayat deposit</a>
                <a class="reseller-link" href="{{ route('website.index') }}">Ajukan pembuatan website</a>
            </aside>
        </div>
    </x-member-page>
</x-app-layout>
