@props(['company', 'panel' => false])
<section id="kontak" class="contact">
    <div class="contact-info">
        <h2>Bantuan transaksi dan integrasi</h2>
        <p>Untuk kendala transaksi, sertakan referensi pesanan atau tagihan deposit. Untuk integrasi API, sertakan endpoint, kode respons, dan waktu permintaan.</p>
        <x-support-whatsapp :$company class="mt-4" />
        <dl>
            <div>
                <dt>Formulir kontak</dt>
                <dd>Pesan langsung diterima tim SakuStok. Gunakan alamat email yang aktif.</dd>
            </div>
            @foreach (['support_email' => ['Email bantuan', 'mailto:'], 'hotline' => ['Telepon bantuan', 'tel:']] as $key => [$label, $scheme])
                @continue(blank($company[$key] ?? null))
                <div>
                    <dt>{{ $label }}</dt>
                    <dd><a href="{{ $scheme.preg_replace('/[^\w.@+-]/', '', $company[$key]) }}">{{ $company[$key] }}</a></dd>
                </div>
            @endforeach
            @if (filled($company['address'] ?? null))
                <div>
                    <dt>Alamat</dt>
                    <dd>{{ $company['address'] }}</dd>
                </div>
            @endif
        </dl>
    </div>
    <form method="POST" action="{{ route($panel ? 'member.contact' : 'company.contact') }}">
        @csrf
        <x-bot-guard form="contact" />
        @if (session('contact_sent'))<p class="contact-sent" role="status">{{ session('contact_sent') }}</p>@endif
        <div class="contact-pair">
            <div>
                <label>Nama lengkap<x-text-input name="name" autocomplete="name" maxlength="100" :value="old('name')" required /></label>
                <x-input-error :messages="$errors->get('name')" />
            </div>
            <div>
                <label>Alamat email<x-text-input name="email" type="email" autocomplete="email" maxlength="254" :value="old('email')" required /></label>
                <x-input-error :messages="$errors->get('email')" />
            </div>
        </div>
        <label>Isi pesan<textarea name="message" minlength="10" maxlength="3000" rows="5" required>{{ old('message') }}</textarea></label>
        <x-input-error :messages="$errors->get('message')" />
        <div class="contact-send">
            <button class="sks-primary">Kirim pesan</button>
            <p>Jangan sertakan kata sandi, OTP, atau kunci API.</p>
        </div>
    </form>
</section>
