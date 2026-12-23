@props(['items', 'minimum'])
<section id="faq" class="mx-auto max-w-3xl scroll-mt-8">
    <h2 class="mb-3 text-center text-2xl font-bold tracking-tight sm:text-3xl">Pertanyaan umum</h2>
    <p class="mb-5 text-center text-slate-600">Minimum deposit saat layanan tersedia adalah Rp{{ number_format($minimum, 0, ',', '.') }}. Periksa <a class="font-semibold text-indigo-800 underline" href="{{ route('status') }}">status layanan</a> sebelum memesan atau mengisi saldo.</p>
    @foreach ($items as $question => $answer)
        <details class="group border-b border-slate-200">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 py-5 font-semibold">{{ $question }}<span aria-hidden="true" class="text-xl text-indigo-700 group-open:hidden">+</span><span aria-hidden="true" class="hidden text-xl text-indigo-700 group-open:block">−</span></summary>
            <p class="pb-5 leading-7 text-slate-600">{{ $answer }}</p>
        </details>
    @endforeach
</section>
