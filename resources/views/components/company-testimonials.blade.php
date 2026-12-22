@props(['testimonials'])
<section id="testimoni" class="mx-auto max-w-4xl scroll-mt-6 text-center">
    <p class="text-sm font-bold uppercase tracking-widest text-indigo-700">Testimoni</p>
    <h2 class="mt-2 text-2xl font-bold tracking-tight sm:text-3xl">Pengalaman reseller SakuStok</h2>
    <div class="mt-6 grid gap-4 text-left sm:grid-cols-2">
        @forelse ($testimonials as $testimonial)
            <figure class="break-words rounded-2xl border border-indigo-100 bg-white p-6 shadow-sm">
                <blockquote class="leading-7 text-slate-700">“{{ $testimonial->quote }}”</blockquote>
                <figcaption class="mt-4 font-bold text-indigo-800">{{ $testimonial->display_name }}</figcaption>
            </figure>
        @empty
            <p class="text-center leading-7 text-slate-600 sm:col-span-2">Belum ada ulasan yang dipublikasikan. Sudah mencoba SakuStok? Bagikan pengalaman Anda.</p>
        @endforelse
    </div>
    @if (session('testimonial_sent'))<p class="mt-4 text-teal-800" role="status">{{ session('testimonial_sent') }}</p>@endif
    @guest
        <a class="mt-5 inline-block rounded-xl border border-indigo-600 px-5 py-3 font-semibold text-indigo-700 hover:bg-indigo-50" href="{{ route('login') }}">Masuk untuk menulis ulasan</a>
    @else
        @if (auth()->user()->role === 'member' && ! auth()->user()->isFrozen())
            <details class="mx-auto mt-5 max-w-lg rounded-2xl border bg-white p-5" @if ($errors->hasAny(['display_name', 'quote', 'consent'])) open @endif>
                <summary class="cursor-pointer list-none font-bold text-indigo-700">Tulis atau perbarui ulasan</summary>
                <form method="POST" action="{{ route('company.testimonial') }}" class="mt-5 space-y-4 text-left">
                    @csrf
        <x-bot-guard form="testimonial" />
                    <label class="block text-sm font-semibold">Nama untuk ditampilkan<x-text-input name="display_name" class="mt-2 w-full" maxlength="80" required /></label>
                    <label class="block text-sm font-semibold">Ulasan<textarea name="quote" rows="3" class="mt-2 w-full rounded-lg border-slate-300" minlength="10" maxlength="500" required></textarea></label>
                    <label class="flex gap-2 text-sm"><input type="checkbox" name="consent" value="1" required>Saya menyetujui publikasi nama dan ulasan ini setelah ditinjau.</label>
                    <x-input-error :messages="$errors->get('quote')" />
                    <button class="rounded-xl bg-indigo-700 px-5 py-3 font-semibold text-white">Kirim ulasan</button>
                </form>
            </details>
        @endif
    @endguest
</section>
