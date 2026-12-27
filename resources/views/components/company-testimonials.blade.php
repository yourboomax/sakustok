@props(['testimonials'])
<section id="testimoni" class="reviews">
    <h2>Ulasan dari reseller</h2>
    @if ($testimonials->isNotEmpty())
        <div class="review-grid">
            @foreach ($testimonials as $testimonial)
                <figure>
                    <blockquote>{{ $testimonial->quote }}</blockquote>
                    <figcaption>{{ $testimonial->display_name }}</figcaption>
                </figure>
            @endforeach
        </div>
    @else
        <p>Jadilah reseller pertama yang membagikan pengalaman bertransaksi di SakuStok. Ulasan tampil setelah ditinjau.</p>
    @endif
    @if (session('testimonial_sent'))<p class="contact-sent" role="status">{{ session('testimonial_sent') }}</p>@endif
    @guest
        <a class="sks-secondary" href="{{ route('login') }}">Masuk untuk menulis ulasan</a>
    @else
        @if (auth()->user()->role === 'member' && ! auth()->user()->isFrozen())
            <details class="review-form" @if ($errors->hasAny(['display_name', 'quote', 'consent'])) open @endif>
                <summary>Tulis atau perbarui ulasan</summary>
                <form method="POST" action="{{ route('company.testimonial') }}">
                    @csrf
                    <x-bot-guard form="testimonial" />
                    <label>Nama untuk ditampilkan<x-text-input name="display_name" maxlength="80" :value="old('display_name')" required /></label>
                    <x-input-error :messages="$errors->get('display_name')" />
                    <label>Ulasan<textarea name="quote" rows="3" minlength="10" maxlength="500" required>{{ old('quote') }}</textarea></label>
                    <x-input-error :messages="$errors->get('quote')" />
                    <label class="review-consent"><input type="checkbox" name="consent" value="1" required><span>Saya menyetujui publikasi nama dan ulasan ini setelah ditinjau.</span></label>
                    <x-input-error :messages="$errors->get('consent')" />
                    <button class="sks-primary">Kirim ulasan</button>
                </form>
            </details>
        @endif
    @endguest
</section>
