@props(['company'])
<section id="kontak" class="grid overflow-hidden rounded-3xl border border-indigo-100 bg-white shadow-sm md:grid-cols-[.85fr_1.15fr]">
    <div class="portal-api p-6 text-white sm:p-9">
        <p class="text-sm font-semibold uppercase tracking-widest text-teal-200">Kontak Admin</p>
        <h2 class="mt-3 text-3xl font-bold tracking-tight">Hubungi tim SakuStok</h2>
        <p class="mt-4 leading-7 text-indigo-50">Kirim pertanyaan, pengaduan, atau saran. Untuk bantuan transaksi, sertakan ID referensi pesanan.</p>
        <dl class="mt-7 space-y-5 break-words">
            @foreach (['address' => 'Alamat', 'hotline' => 'Hotline', 'support_email' => 'Email'] as $key => $label)
                <div>
                    <dt class="text-sm font-bold text-teal-200">{{ $label }}</dt>
                    <dd class="mt-1">{{ $company[$key] ?? ['address' => 'Layanan daring', 'hotline' => 'Bantuan melalui formulir kontak', 'support_email' => 'Balasan melalui email Anda'][$key] }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
    <form method="POST" action="{{ route('company.contact') }}" class="space-y-4 p-6 sm:p-9">
        @csrf
        <x-bot-guard form="contact" />
        @if (session('contact_sent'))<p class="rounded-xl bg-teal-50 p-4 text-teal-900" role="status">{{ session('contact_sent') }}</p>@endif
        <label class="block text-sm font-semibold">Nama lengkap<x-text-input class="mt-2 min-h-11 w-full" name="name" autocomplete="name" maxlength="100" :value="old('name')" required /></label>
        <x-input-error :messages="$errors->get('name')" />
        <label class="block text-sm font-semibold">Alamat email<x-text-input class="mt-2 min-h-11 w-full" name="email" type="email" autocomplete="email" maxlength="254" :value="old('email')" required /></label>
        <x-input-error :messages="$errors->get('email')" />
        <label class="block text-sm font-semibold">Isi pesan<textarea class="mt-2 block w-full rounded-lg border-slate-300 text-base font-normal focus:border-indigo-600 focus:ring-indigo-600" name="message" minlength="10" maxlength="3000" rows="4" required>{{ old('message') }}</textarea></label>
        <x-input-error :messages="$errors->get('message')" />
        <p class="text-sm text-slate-600">Jangan sertakan kata sandi, OTP, atau kunci API.</p>
        <button class="min-h-12 rounded-xl bg-indigo-700 px-6 font-bold text-white hover:bg-indigo-800">Kirim pesan</button>
    </form>
</section>
