<x-app-layout :title="$callback ? 'Callback Tester' : 'Playground sandbox'">
    <div class="mx-auto max-w-6xl space-y-5 px-4 py-6 text-sm sm:px-6">
        <a href="{{ route('credentials.index') }}" class="font-semibold text-indigo-700">← Integrasi API H2H</a>
        <header class="portal-hero rounded-3xl p-6 sm:p-8">
            <p class="font-bold uppercase tracking-widest text-indigo-100">Sandbox · Simulasi lokal</p>
            <h1 class="my-2 text-2xl font-bold sm:text-3xl">{{ $callback ? 'Callback Tester' : 'Playground API H2H' }}</h1>
            <p>Tanpa kunci asli, pesanan, perubahan saldo atau pengiriman keluar. Semua tujuan dan data transaksi bersifat fiktif.</p>
        </header>
        <div class="grid items-start gap-5 lg:grid-cols-3">
            <form method="POST" action="{{ route($callback ? 'integration.callback' : 'integration.playground') }}" class="member-card space-y-4" x-data="{ action: @js($action) }">
                @csrf
                <label class="block font-semibold">Pilih aksi
                    <select name="action" x-model="action" class="mt-2 block w-full rounded-xl border-slate-300 text-sm">
                        @foreach ($actions as $key => $label)
                            <option value="{{ $key }}" @selected($action === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block font-semibold" x-show="action === 'status'">Referensi uji
                    <select name="ref" class="mt-2 block w-full rounded-xl border-slate-300 text-sm">
                        @forelse ($refs as $ref)
                            <option @selected(($result['ref'] ?? '') === $ref)>{{ $ref }}</option>
                        @empty
                            <option value="">Simulasikan transaksi dahulu</option>
                        @endforelse
                    </select>
                </label>
                <p class="leading-6 text-slate-600">Setiap transaksi membuat referensi baru. Lima referensi terakhir tersedia selama sesi ini.</p>
                <button class="w-full rounded-xl bg-indigo-700 p-3 font-bold text-white hover:bg-indigo-800">Jalankan simulasi</button>
                <a class="block text-center font-semibold text-indigo-700" href="{{ route('docs') }}#autentikasi">Panduan tanda tangan API</a>
            </form>
            <section class="min-w-0 space-y-4 lg:col-span-2">
                @if (isset($result['error']))
                    <p role="alert" class="rounded-xl bg-rose-50 p-5 text-rose-800">{{ $result['error'] }}</p>
                @elseif ($result)
                    <div class="member-card space-y-2">
                        <h2 class="font-bold">{{ $actions[$action] }} · HTTP 200 {{ $result['ref'] }}</h2>
                        <p>{{ $result['hint'] }}</p>
                        @if ($result['ref'])
                            <form method="POST" action="{{ route('integration.playground') }}">
                                @csrf
                                <input type="hidden" name="action" value="status">
                                <input type="hidden" name="ref" value="{{ $result['ref'] }}">
                                <button class="font-bold text-indigo-700">Cek status {{ $result['ref'] }} →</button>
                            </form>
                        @endif
                    </div>
                    @foreach (['request' => 'Permintaan', 'response' => 'Respons', 'webhook' => 'Contoh webhook sandbox · Tidak dikirim'] as $key => $label)
                        @if ($result[$key])
                            <article class="overflow-hidden rounded-2xl bg-slate-900 text-white" x-data="copyField">
                                <div class="flex items-center justify-between gap-3 bg-slate-800 px-5 py-3">
                                    <h3 class="font-semibold">{{ $label }}</h3>
                                    <button class="rounded-lg bg-white/10 px-3 py-2 text-xs font-bold" aria-live="polite"
                                        @click="copy" x-text="status === 'copied' ? 'Tersalin' : status === 'failed' ? 'Salin manual' : 'Salin'">Salin</button>
                                </div>
                                <pre class="overflow-auto p-5 text-xs leading-6"><code x-ref="value">{{ $result[$key] }}</code></pre>
                            </article>
                        @endif
                    @endforeach
                @else
                    <div class="member-card space-y-3 leading-6">
                        @if ($callback)
                            <h2 class="text-lg font-bold">Simulasikan callback ke toko</h2>
                            <p>Pilih transaksi sukses atau gagal, lalu jalankan simulasi. Salin contoh webhook ke lingkungan uji toko Anda. Nilai tanda tangan pada contoh hanya penanda.</p>
                            <a class="inline-block font-semibold text-indigo-800 underline" href="{{ route('docs') }}#callback">Panduan memeriksa tanda tangan</a>
                        @else
                        <h2 class="text-lg font-bold">Mulai dari cek saldo</h2>
                        <p>Jalankan simulasi untuk melihat permintaan dan respons. Lalu pilih produk dan coba transaksi sukses, gagal atau pending.</p>
                        <p>Gunakan tombol cek status untuk menelusuri transaksi yang sama. Transaksi final juga menampilkan contoh webhook.</p>
                        @endif
                    </div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
