<footer class="bg-[#101c40] text-slate-200">
    <div class="mx-auto grid max-w-6xl gap-x-8 gap-y-9 px-5 py-12 sm:grid-cols-2 sm:px-8 lg:grid-cols-[1.25fr_1fr_1fr_1.35fr]">
        <div>
            <a href="{{ route('home') }}"><img src="{{ asset('images/sakustok/sakustok-h2h-dark.svg') }}" width="200" height="36" alt="SakuStok H2H"></a>
            <p class="mt-5 max-w-xs text-sm leading-6 text-slate-300">Panel reseller pulsa dan top up game dengan API H2H untuk toko digital Anda.</p>
        </div>
        @foreach (['Tautan penting' => ['Ketentuan Layanan' => route('company.page', 'ketentuan'), 'Kebijakan Privasi' => route('company.page', 'privasi'), 'Status layanan' => route('status'), 'Dokumentasi API' => route('docs'), 'Panel Member' => route('dashboard')], 'Company' => ['Tentang Kami' => route('company.page', 'tentang'), 'Daftar Layanan' => route('company.page', 'produk'), 'Pertanyaan Umum' => route('company.page', 'faq'), 'Testimoni' => route('company.page', 'testimoni'), 'Kontak Admin' => route('company.page', 'kontak')]] as $heading => $links)
            <nav aria-label="{{ $heading }}">
                <h2 class="mb-3 text-lg font-bold text-white">{{ $heading }}</h2>
                @foreach ($links as $label => $href)
                    <a class="block w-fit py-2 text-sm text-slate-300 hover:text-teal-200 hover:underline" href="{{ $href }}">{{ $label }}</a>
                @endforeach
            </nav>
        @endforeach
        <section id="newsletter" class="min-w-0">
            <h2 class="text-lg font-bold text-white">Newsletter</h2>
            <p class="mb-4 mt-3 text-sm leading-6 text-slate-300">Daftarkan email untuk informasi produk dan pembaruan API SakuStok.</p>
            <form method="POST" action="{{ route('company.subscribe') }}" class="space-y-3">
                @csrf
        <x-bot-guard form="newsletter" />
                <label class="block"><span class="sr-only">Email newsletter</span><input name="newsletter_email" type="email" required autocomplete="email" maxlength="254" placeholder="Alamat email" class="min-h-11 w-full rounded-xl border-slate-500 bg-white/10 text-white placeholder:text-slate-300 focus:ring-teal-300"></label>
                @error('newsletter_email')<p role="alert" class="text-sm text-amber-200">{{ $message }}</p>@enderror
                @if (session('subscribed'))<p role="status" class="text-sm text-teal-200">{{ session('subscribed') }}</p>@endif
                <button class="min-h-11 rounded-xl bg-teal-200 px-5 text-sm font-bold text-slate-950 hover:bg-teal-100">Berlangganan</button>
            </form>
        </section>
    </div>
    <div class="border-t border-white/15 px-5 py-6 text-center text-sm text-slate-300">© {{ now()->year }} SakuStok H2H. Hak cipta dilindungi.</div>
</footer>
