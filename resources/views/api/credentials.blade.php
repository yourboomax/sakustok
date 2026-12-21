<x-app-layout title="Integrasi API">
    @php
        $formatWib = static fn ($value): string => \Illuminate\Support\Carbon::parse($value)->timezone('Asia/Jakarta')->format('d M Y, H:i').' WIB';
        $isFrozen = auth()->user()->isFrozen();
    @endphp
    <div class="mx-auto max-w-6xl space-y-5 px-4 pb-12 pt-5 sm:px-6">
        <header class="portal-hero flex flex-wrap items-center justify-between gap-5 rounded-3xl p-5 shadow-lg shadow-indigo-950/10 sm:p-8">
            <div>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Integrasi API H2H</h1>
                <p class="mt-2 text-indigo-50">Gunakan API key terpisah untuk pengujian dan produksi.</p>
            </div>
            <x-portal-action :href="route('docs')" icon="panduan" tone="putih">Dokumentasi API</x-portal-action>
        </header>
        <nav class="grid gap-3 sm:grid-cols-2">
            @can('active-account')
                <a class="member-card font-bold text-indigo-700 hover:underline" href="{{ route('integration.playground') }}">Playground sandbox · Coba API tanpa kunci →</a>
            @endcan
            <a class="member-card font-bold text-indigo-700 hover:underline" href="{{ route('integration.monitor') }}">Monitor webhook · Telusuri percobaan →</a>
        </nav>

        @if (! $isFrozen && !empty($issued))
            <section role="alert" class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-amber-950">
                <h2 class="text-lg font-bold">Simpan secret sekarang</h2>
                <p class="mt-1 text-sm leading-6">Secret {{ $issued['mode'] === 'sandbox' ? 'sandbox' : 'produksi' }} hanya ditampilkan satu kali. Simpan di server Anda. Jangan masukkan ke aplikasi publik, penyimpanan browser, atau email.</p>
                <dl class="mt-4 grid gap-4 text-sm md:grid-cols-2">
                    @foreach (['key' => 'API key', 'secret' => 'Secret'] as $field => $label)
                        <div class="min-w-0" x-data="copyField">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <dt class="font-semibold">{{ $label }}</dt>
                                <button type="button" @click="copy"
                                    class="rounded-lg border border-amber-400 bg-white px-3 py-1 text-xs font-semibold text-amber-950 hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-600"
                                    aria-label="Salin {{ $label }}">
                                    <span x-show="status === 'idle'">Salin</span>
                                    <span x-show="status === 'copied'" x-cloak>Tersalin</span>
                                    <span x-show="status === 'failed'" x-cloak>Salin manual</span>
                                </button>
                            </div>
                            <dd x-ref="value" data-sensitive class="mt-1 select-all break-all rounded-xl bg-white p-3 font-mono text-slate-900">{{ $issued[$field] }}</dd>
                            <p class="mt-1 min-h-4 text-xs text-amber-900" aria-live="polite">
                                <span x-show="status === 'copied'" x-cloak>{{ $label }} berhasil disalin.</span>
                                <span x-show="status === 'failed'" x-cloak>Gagal menyalin otomatis. Pilih teks lalu salin manual.</span>
                            </p>
                        </div>
                    @endforeach
                </dl>
            </section>
        @endif

        @if ($isFrozen)
            <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900">
                <p class="font-semibold">Akun sedang dibatasi (read-only).</p>
                <p class="mt-1">Penerbitan dan pembuatan ulang API key dinonaktifkan, tetapi Anda tetap dapat mencabut API key yang masih aktif menggunakan konfirmasi kata sandi.</p>
            </div>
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

        @can('active-account')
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
        @endcan

        <div class="grid items-stretch gap-5 md:grid-cols-2">
            @foreach (['sandbox' => 'Sandbox', 'production' => 'Produksi'] as $mode => $label)
                @php
                    $credential = $credentials->get($mode);
                    $production = $mode === 'production';
                    $retry = old('mode') === $mode;
                    $active = $credential?->isActive() ?? false;
                    $revoked = $credential?->isRevoked() ?? false;
                    $revokeBag = $production ? $errors->revokeProduction : $errors->revokeSandbox;
                    $modalName = 'revoke-'.$mode;
                @endphp
                <article @class([
                    'member-card flex flex-col gap-4',
                    'border-2 border-indigo-200' => $production,
                ])>
                    <header class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <h2 class="text-xl font-bold">{{ $label }}</h2>
                            <p class="mt-1 text-xs font-semibold {{ $production ? 'text-indigo-800' : 'text-teal-800' }}">
                                {{ $production ? 'Saldo nyata · IP server wajib' : 'Lingkungan uji · Tanpa potongan saldo' }}
                            </p>
                        </div>
                        @if ($active)
                            <span class="rounded-lg bg-teal-100 px-3 py-1 text-xs font-bold text-teal-900">{{ $isFrozen ? 'Akses dibekukan' : 'Aktif' }}</span>
                        @elseif ($revoked)
                            <span class="rounded-lg bg-rose-100 px-3 py-1 text-xs font-bold text-rose-900">Dicabut</span>
                        @else
                            <span class="rounded-lg bg-slate-200 px-3 py-1 text-xs font-bold text-slate-700">Belum dibuat</span>
                        @endif
                    </header>

                    @if ($production && ! $isFrozen)
                        <p class="rounded-xl border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs leading-5 text-indigo-950">
                            <strong>Perhatian Produksi:</strong> Jangan gunakan kredensial ini untuk pengujian. Gunakan mode Sandbox agar saldo panel tidak terpotong.
                        </p>
                    @endif

                    @unless ($isFrozen)
                        <p class="text-sm leading-6 text-slate-600">
                            {{ $production ? 'Transaksi memakai saldo panel dan hanya diproses saat layanan transaksi aktif.' : 'Uji pesanan tanpa mengurangi saldo. Sandbox tidak mengirim webhook. Lihat contoh di playground.' }}
                        </p>
                    @endunless

                    <div class="rounded-xl bg-slate-50 px-4 py-3 text-sm">
                        @if ($credential)
                            <p class="break-all font-mono font-semibold text-slate-900">{{ $credential->api_key_prefix }}••••••••</p>
                            <dl class="mt-3 space-y-1.5 text-xs text-slate-700">
                                <div class="flex flex-wrap justify-between gap-2">
                                    <dt class="font-semibold text-slate-600">Terakhir digunakan</dt>
                                    <dd>{{ $credential->last_used_at ? $formatWib($credential->last_used_at) : 'Belum pernah digunakan' }}</dd>
                                </div>
                                @if ($revoked)
                                    <div class="flex flex-wrap justify-between gap-2 text-rose-900">
                                        <dt class="font-semibold">Dicabut pada</dt>
                                        <dd>{{ $formatWib($credential->revoked_at) }}</dd>
                                    </div>
                                    @if ($credential->revoked_reason)
                                        <div class="flex flex-wrap justify-between gap-2 text-rose-900">
                                            <dt class="font-semibold">Alasan</dt>
                                            <dd class="break-words">{{ $credential->revoked_reason }}</dd>
                                        </div>
                                    @endif
                                @endif
                                <div class="flex flex-wrap justify-between gap-2">
                                    <dt class="font-semibold text-slate-600">Webhook</dt>
                                    <dd class="break-all text-right">{{ $credential->webhook_url ?: 'Tidak diatur' }}</dd>
                                </div>
                                @if ($production)
                                    <div class="flex flex-wrap justify-between gap-2">
                                        <dt class="font-semibold text-slate-600">IP whitelist</dt>
                                        <dd class="break-all text-right font-mono">{{ $credential->ip_whitelist ? implode(', ', $credential->ip_whitelist) : 'Belum diatur' }}</dd>
                                    </div>
                                @endif
                            </dl>
                            @if ($revoked)
                                <p class="mt-3 text-xs leading-5 text-rose-900">API key lama tidak dapat dipulihkan dan selalu ditolak. Menerbitkan ulang akan menghasilkan kredensial baru yang aktif.</p>
                            @else
                                @unless ($isFrozen)
                                    <p class="mt-3 text-xs leading-5 text-slate-600">Membuat ulang kunci akan menghasilkan kredensial baru dan menonaktifkan API key serta secret lama.</p>
                                @endunless
                            @endif
                        @else
                            <p class="font-semibold text-slate-900">Belum ada kredensial {{ $label }}.</p>
                            @unless ($isFrozen)
                                <p class="mt-1 text-slate-600">Buat API key untuk mulai terhubung. API key dan secret hanya ditampilkan satu kali saat diterbitkan.</p>
                            @endunless
                        @endif
                    </div>

                    @if ($active)
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-rose-200 bg-rose-50/70 px-4 py-3 text-xs text-rose-950">
                            <span>Perlu menghentikan akses API {{ $label }} segera?</span>
                            <button type="button"
                                x-data
                                @click="$dispatch('open-modal', '{{ $modalName }}')"
                                class="rounded-lg border border-rose-300 bg-white px-3 py-2 font-semibold text-rose-900 hover:bg-rose-100 focus:outline-none focus:ring-2 focus:ring-rose-500">
                                Cabut API key {{ $label }}
                            </button>
                        </div>
                    @endif

                    @can('active-account')
                        <form method="POST" action="{{ route('credentials.store') }}" aria-label="API {{ $label }}" class="mt-auto flex flex-1 flex-col gap-4" x-data="submitState" @submit="begin">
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
                                        @foreach ([
                                            'TEST-SUCCESS' => 'Berhasil',
                                            'TEST-PENDING' => 'Tertunda',
                                            'TEST-FAILED' => 'Gagal',
                                            'TEST-TIMEOUT' => 'Koneksi terputus (tetap tertunda, bukan dicabut)',
                                        ] as $sku => $result)
                                            <div class="flex flex-wrap justify-between gap-1">
                                                <dt class="font-mono">{{ $sku }}</dt>
                                                <dd class="text-right">{{ $result }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </div>
                            @endif
                            <x-portal-action icon="kunci" class="mt-auto w-full" x-bind:disabled="submitting" :aria-label="($credential ? 'Buat ulang API key ' : 'Buat API key ').$label">
                                <span x-show="!submitting">{{ $credential ? 'Buat ulang API key' : 'Buat API key' }}</span>
                                <span x-show="submitting" x-cloak>Memproses...</span>
                            </x-portal-action>
                        </form>
                    @endcan

                    @if ($active)
                        <x-modal :name="$modalName" :show="$revokeBag->isNotEmpty()" maxWidth="md" focusable>
                            <form method="POST" action="{{ route('credentials.destroy', ['mode' => $mode]) }}" class="space-y-4 p-6" x-data="submitState" @submit="begin">
                                @csrf
                                @method('DELETE')
                                <div>
                                    <h3 class="text-lg font-bold text-slate-900">Cabut API key {{ $label }}?</h3>
                                    <p class="mt-2 text-sm leading-6 text-slate-600">
                                        Setelah dicabut, seluruh request API {{ $label }} baru akan langsung ditolak (HTTP 401). Transaksi tertunda yang sudah diterima tetap diproses dan webhook tetap dikirim. API key lama tidak dapat dipulihkan.
                                    </p>
                                </div>

                                @if ($revokeBag->any())
                                    <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-900">
                                        @foreach ($revokeBag->all() as $error)
                                            <p>{{ $error }}</p>
                                        @endforeach
                                    </div>
                                @endif

                                <label class="block text-sm font-semibold text-slate-900">Kata sandi saat ini
                                    <x-text-input type="password" name="password" autocomplete="current-password" required class="mt-2 block w-full" />
                                </label>
                                <label class="block text-sm font-semibold text-slate-900">Alasan pencabutan <span class="font-normal text-slate-600">(opsional)</span>
                                    <x-text-input type="text" name="reason" maxlength="200" :value="$revokeBag->isNotEmpty() ? old('reason') : ''" placeholder="Contoh: Rotasi kunci atau server dipindahkan" class="mt-2 block w-full" />
                                </label>

                                <div class="flex flex-wrap justify-end gap-3 pt-2">
                                    <button type="button" @click="$dispatch('close-modal', '{{ $modalName }}')"
                                        class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-slate-400">
                                        Batal
                                    </button>
                                    <button type="submit" :disabled="submitting"
                                        class="rounded-xl bg-rose-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-rose-800 focus:outline-none focus:ring-2 focus:ring-rose-500 disabled:opacity-60">
                                        <span x-show="!submitting">Ya, cabut API key</span>
                                        <span x-show="submitting" x-cloak>Mencabut...</span>
                                    </button>
                                </div>
                            </form>
                        </x-modal>
                    @endif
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
                            <p class="mt-1 text-slate-600">HTTP {{ $log->status_code }} · {{ $formatWib($log->created_at) }}</p>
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
                                    Penerimaan dikonfirmasi pada {{ $formatWib($delivery->delivered_at) }}
                                @elseif ($delivery->next_retry_at)
                                    Menunggu; percobaan berikutnya {{ $formatWib($delivery->next_retry_at) }}
                                @else
                                    Menunggu
                                @endif
                                @if ($delivery->outcome)
                                    · {{ ['superseded' => 'diganti percobaan lain', 'blocked' => 'diblokir (alamat tujuan tidak publik)', 'unknown' => 'hasil tidak diketahui', 'failed' => 'gagal', 'cancelled' => 'dibatalkan', 'confirmed' => 'dikonfirmasi', 'delivered' => 'diterima'][$delivery->outcome] ?? 'periksa riwayat' }}
                                @endif
                            </p>
                            @if (! $isFrozen && ! $delivery->delivered_at && ! ($delivery->http_status >= 200 && $delivery->http_status < 300) && ! $delivery->post_started_at && ! $delivery->claim_token && ! $delivery->outcome && $delivery->next_retry_at > now()->toDateTimeString())
                                <form method="POST" action="{{ route('webhooks.resend', $delivery->id) }}" class="mt-2">
                                    @csrf
                                    <button type="submit" class="rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-indigo-800 ring-1 ring-indigo-200 hover:bg-indigo-50">Kirim ulang</button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li class="text-slate-600">Belum ada webhook.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
</x-app-layout>
