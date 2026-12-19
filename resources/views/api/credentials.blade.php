<x-app-layout panel title="Integrasi API">
    <div class="mx-auto max-w-6xl space-y-5 px-4 pb-12 pt-5 sm:px-6">
        <header class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-5 shadow-lg shadow-indigo-950/10 sm:p-8">
            <div>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Integrasi API H2H</h1>
                <p class="mt-2 text-indigo-50">Gunakan API key terpisah untuk pengujian dan produksi.</p>
            </div>
            <x-portal-action :href="route('docs')" icon="panduan" tone="putih">Dokumentasi API</x-portal-action>
        </header>

        @if (!empty($issued))
            <section role="alert" class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-amber-950">
                <h2 class="text-lg font-bold">Simpan secret sekarang</h2>
                <p class="mt-1 text-sm leading-6">Secret {{ $issued['mode'] === 'sandbox' ? 'sandbox' : 'produksi' }} hanya ditampilkan satu kali. Simpan di server Anda. Jangan masukkan ke aplikasi publik atau kirim lewat email.</p>
                <dl class="mt-4 grid gap-4 text-sm md:grid-cols-2">
                    @foreach (['key' => 'API key', 'secret' => 'Secret'] as $field => $label)
                        <div class="min-w-0">
                            <dt class="font-semibold">{{ $label }}</dt>
                            <dd data-sensitive class="mt-1 select-all break-all rounded-xl bg-white p-3 font-mono text-slate-900">{{ $issued[$field] }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        @endif

        @if (session('status'))
            <p role="status" class="rounded-xl bg-teal-50 p-4 font-semibold text-teal-900">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-rose-900">
                @if (in_array(old('mode'), ['sandbox', 'production'], true))
                    <strong>{{ old('mode') === 'sandbox' ? 'Sandbox' : 'Produksi' }}</strong>
                @endif
                @foreach ($errors->all() as $error)
                    <p class="text-sm">{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <section id="sinkron-katalog" class="member-card space-y-4">
            <div class="flex items-center gap-3">
                <x-category-icon type="api" :size="40" />
                <h2 class="text-xl font-bold">Sinkron katalog ke website toko</h2>
            </div>
            <p class="max-w-3xl text-sm leading-6 text-slate-600">Gunakan skrip PHP di server toko untuk memperbarui SKU, status, dan harga secara berkala. Untuk impor manual, unduh CSV katalog panel. Tidak perlu membuat pesanan atau mengisi saldo untuk menguji sandbox.</p>
            <div class="flex flex-wrap items-center gap-3 text-sm font-semibold">
                <a class="rounded-xl bg-indigo-700 px-4 py-3 text-white hover:bg-indigo-800" href="{{ route('client.download') }}">Unduh skrip PHP</a>
                <a class="rounded-xl border border-indigo-200 px-4 py-3 text-indigo-800 hover:bg-indigo-50" href="{{ route('client.csv') }}">Unduh CSV produk</a>
                <a class="px-2 py-3 text-indigo-700 hover:underline" href="{{ route('docs') }}#sinkron-katalog">Cara memasang</a>
            </div>
        </section>

        <div class="grid gap-5 md:grid-cols-2 md:gap-y-0">
            @foreach (['sandbox' => 'Sandbox', 'production' => 'Produksi'] as $mode => $label)
                @php
                    $credential = $credentials->get($mode);
                    $production = $mode === 'production';
                    $retry = old('mode') === $mode;
                @endphp
                <article class="member-card flex flex-col md:row-span-4 md:grid md:grid-rows-subgrid">
                    <header class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-xl font-bold">{{ $label }}</h2>
                        <span @class(['rounded-lg px-3 py-1 text-xs font-bold', 'bg-indigo-100 text-indigo-900' => $production, 'bg-teal-100 text-teal-900' => !$production])>
                            {{ $production ? 'IP server wajib' : 'Tanpa potongan saldo' }}
                        </span>
                    </header>
                    <p class="mt-2 text-sm leading-6 text-slate-600">
                        {{ $production ? 'Transaksi memakai saldo panel dan hanya diproses saat layanan transaksi aktif.' : 'Uji pesanan dan webhook tanpa mengurangi saldo. Gunakan SKU uji dari dokumentasi API.' }}
                    </p>
                    <div class="my-4 rounded-xl bg-slate-50 px-4 py-3 text-sm">
                        @if ($credential)
                            <p class="break-all font-mono">{{ $credential->api_key_prefix }}••••••••</p>
                            <p class="mt-1 text-slate-600">Membuat ulang kunci akan menonaktifkan API key dan secret lama.</p>
                        @else
                            <p class="font-semibold">Belum ada kredensial.</p>
                            <p class="mt-1 text-slate-600">Salin API key dan secret saat pertama kali ditampilkan.</p>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('credentials.store') }}" aria-label="API {{ $label }}" class="flex flex-1 flex-col gap-4">
                        @csrf
                        <input type="hidden" name="mode" value="{{ $mode }}">
                        <label class="block text-sm font-semibold">Kata sandi saat ini
                            <x-text-input type="password" name="password" autocomplete="current-password" required class="mt-2 block w-full" />
                        </label>
                        <label class="block text-sm font-semibold">URL webhook HTTPS <span class="font-normal text-slate-600">(opsional)</span>
                            <x-text-input name="webhook_url" type="url" maxlength="255"
                                :value="$retry && is_string(old('webhook_url')) ? old('webhook_url') : $credential?->webhook_url"
                                placeholder="https://example.com/callback" class="mt-2 block w-full" />
                        </label>
                        @if ($production)
                            <label class="block text-sm font-semibold">IP server produksi
                                <textarea name="ip_whitelist" rows="3" required class="mt-2 block w-full font-mono" aria-describedby="ip-help">{{ implode("\n", array_filter((array) ($retry ? old('ip_whitelist') : $credential?->ip_whitelist), 'is_string')) }}</textarea>
                                <span id="ip-help" class="mt-2 block text-sm font-normal text-slate-600">Pisahkan dengan koma atau baris baru. Gunakan IP server, bukan IP perangkat pengguna.</span>
                            </label>
                        @else
                            <div class="rounded-xl bg-teal-50 p-4 text-sm text-teal-950">
                                <p class="font-semibold">Sandbox terpisah dari transaksi panel</p>
                                <dl class="mt-2 space-y-1">
                                    @foreach (['TEST-SUCCESS' => 'Berhasil', 'TEST-PENDING' => 'Tertunda', 'TEST-FAILED' => 'Gagal'] as $sku => $result)
                                        <div class="flex flex-wrap justify-between gap-1">
                                            <dt class="font-mono">{{ $sku }}</dt>
                                            <dd>{{ $result }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </div>
                        @endif
                        <x-portal-action icon="kunci" class="mt-auto w-full" :aria-label="($credential ? 'Buat ulang API key ' : 'Buat API key ').$label">
                            {{ $credential ? 'Buat ulang API key' : 'Buat API key' }}
                        </x-portal-action>
                    </form>
                </article>
            @endforeach
        </div>

        <div class="grid gap-5 md:grid-cols-2">
            <section class="member-card">
                <h2 class="text-lg font-bold">Log API terkini</h2>
                <ul class="mt-3 divide-y text-sm">
                    @forelse ($requests as $log)
                        <li class="break-all py-3">
                            <p class="font-mono">{{ $log->method }} /{{ $log->path }}</p>
                            <p class="mt-1 text-slate-600">HTTP {{ $log->status_code }} · {{ $log->created_at }}</p>
                        </li>
                    @empty
                        <li class="text-slate-600">Belum ada permintaan.</li>
                    @endforelse
                </ul>
            </section>
            <section class="member-card">
                <h2 class="text-lg font-bold">Pengiriman webhook</h2>
                <ul class="mt-3 divide-y text-sm">
                    @forelse ($deliveries as $delivery)
                        <li class="py-3">
                            <p class="break-all font-mono">{{ $delivery->ref_id }}</p>
                            <p class="mt-1 text-slate-600">
                                Percobaan {{ $delivery->attempt }} ·
                                @if ($delivery->http_status)
                                    HTTP {{ $delivery->http_status }}
                                @elseif ($delivery->delivered_at)
                                    Penerimaan dikonfirmasi pada {{ $delivery->delivered_at }} UTC
                                @else
                                    Menunggu
                                @endif
                            </p>
                        </li>
                    @empty
                        <li class="text-slate-600">Belum ada webhook.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
</x-app-layout>
