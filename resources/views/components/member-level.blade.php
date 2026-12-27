@php($user = auth()->user())
@if ($user->role === 'member')
    <section class="level-note flex flex-wrap items-center gap-3 text-pretty rounded-2xl border border-indigo-100 bg-white p-4 text-sm" aria-label="Level member">
        <span class="inline-flex items-center gap-2 rounded-lg bg-indigo-50 px-3 py-2 text-xs font-bold text-indigo-900">
            <svg class="h-4 w-4" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M3 6l4 2 5-5 5 5 4-2-2 11H5L3 6Zm2 15h14"/></svg>
            Level {{ $user->isSpecial() ? 'Spesial' : 'Basic' }}
        </span>
        <div class="min-w-[min(100%,12rem)] flex-1 leading-5 text-slate-700">
            @if ($user->h2h_level === 'revoked')
                Spesial dicabut setelah pesanan manual. Hanya admin yang bisa memulihkan level Anda.
            @elseif ($user->isSpecial())
                Harga Spesial berlaku lewat API. Pesanan manual mengembalikan level ke Basic dan hanya admin yang dapat memulihkannya.
            @else
                Selesaikan 1 transaksi API Production untuk naik ke Spesial. Transaksi Development tidak dihitung.
            @endif
        </div>
        @if ($user->h2h_level === 'revoked')
            <a class="inline-flex min-h-11 items-center font-semibold text-indigo-800 hover:underline" href="{{ route('company.page', 'kontak') }}">Hubungi admin</a>
        @elseif (! $user->isFrozen())
            <a class="inline-flex min-h-11 items-center font-semibold text-indigo-800 hover:underline" href="{{ route('credentials.index') }}">Pengaturan API <span aria-hidden="true">&nbsp;→</span></a>
        @endif
    </section>
@endif
