<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kredensial API · SakuStok</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-[#0a1938] antialiased">
    <nav class="mx-auto flex max-w-4xl items-center justify-between gap-3 px-5 py-6"><a href="{{ route('dashboard') }}"><x-application-logo class="h-auto w-44" /></a><a href="{{ route('docs') }}" class="text-sm font-bold text-indigo-800 hover:underline">Dokumentasi API →</a></nav>
    <main class="mx-auto max-w-4xl space-y-6 px-5 pb-16">
        <header><p class="text-sm font-bold uppercase tracking-widest text-indigo-700">Pengaturan / Integrasi</p><h1 class="mt-2 text-3xl font-bold">API H2H</h1><p class="mt-2 text-slate-600">Kredensial sandbox dan produksi tidak dapat saling menggantikan.</p></header>
        @if (!empty($issued))<section role="alert" class="rounded-2xl border border-amber-300 bg-amber-50 p-5"><h2 class="font-bold text-amber-950">Simpan secret sekarang</h2><p class="my-2 text-sm text-amber-950">Secret hanya ditampilkan satu kali. Letakkan di server, jangan masukkan ke aplikasi publik atau kirim lewat surel.</p><dl class="space-y-3 break-all font-mono text-sm"><div><dt class="font-sans font-semibold">API key</dt><dd class="rounded-lg bg-white p-3" data-sensitive>{{ $issued['key'] }}</dd></div><div><dt class="font-sans font-semibold">Secret</dt><dd class="rounded-lg bg-white p-3" data-sensitive>{{ $issued['secret'] }}</dd></div></dl></section>@endif
        @if (session('status'))<p role="status" class="rounded-xl bg-teal-50 p-4 font-semibold">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-4 text-red-900">{{ $errors->first() }}</div>@endif
        <section class="grid gap-4 md:grid-cols-2">
            @foreach (['sandbox' => 'Sandbox', 'production' => 'Produksi'] as $mode => $label)
                <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 class="text-lg font-bold">{{ $label }}</h2><p class="mb-4 mt-1 text-sm text-slate-600">{{ $mode === 'sandbox' ? 'Untuk pengembangan tanpa saldo asli.' : 'Menggunakan saldo panel. IP server wajib terdaftar. Jika panel demo, semua transaksi tetap simulasi.' }}</p>
                    @if ($credentials->has($mode))<p class="rounded-lg bg-slate-50 p-3 font-mono text-sm">{{ $credentials[$mode]->api_key_prefix }}••••••••</p><p class="mt-2 text-xs text-slate-500">Secret disimpan terenkripsi. Buat ulang untuk mengganti key.</p>@else<p class="rounded-lg bg-slate-50 p-3 text-sm text-slate-600">Belum ada kredensial.</p>@endif
                    <form method="POST" action="{{ route('credentials.store') }}" class="mt-5 space-y-4">@csrf<input type="hidden" name="mode" value="{{ $mode }}"><label class="block text-sm font-semibold">Kata sandi saat ini<x-text-input type="password" name="password" autocomplete="current-password" required class="mt-1.5 min-h-11 w-full" /></label>@if ($mode === 'production')<label class="block text-sm font-semibold">IP server produksi <span class="font-normal text-slate-600">(satu per baris atau koma)</span><textarea name="ip_whitelist" rows="3" required class="mt-1.5 w-full rounded-xl border-slate-300 font-mono text-sm" aria-describedby="ip-help">{{ implode("\n", (array) old('ip_whitelist', $credentials->get($mode)?->ip_whitelist ?? [])) }}</textarea><span id="ip-help" class="mt-1 block text-xs font-normal text-slate-600">Jangan masukkan IP perangkat pengguna.</span></label>@endif<label class="block text-sm font-semibold">URL webhook HTTPS, opsional<x-text-input name="webhook_url" type="url" :value="$credentials->get($mode)?->webhook_url" placeholder="https://example.com/callback" class="mt-1.5 min-h-11 w-full font-normal" /></label><button class="min-h-11 w-full rounded-xl bg-indigo-700 px-4 font-semibold text-white hover:bg-indigo-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ $credentials->has($mode) ? 'Buat ulang API key' : 'Buat API key' }}</button></form>
                </article>
            @endforeach
        </section>
        <section class="rounded-2xl border border-slate-200 bg-white p-5"><h2 class="font-bold">Log API terkini</h2><div class="mt-3 divide-y">@forelse ($requests as $log)<p class="py-3 text-sm">{{ $log->method }} /{{ $log->path }} <span class="text-slate-600">· HTTP {{ $log->status_code }} · {{ $log->created_at }}</span></p>@empty<p class="py-3 text-sm text-slate-600">Belum ada permintaan.</p>@endforelse</div><h2 class="mt-5 font-bold">Pengiriman webhook</h2>@forelse ($deliveries as $delivery)<p class="border-t py-3 text-sm">{{ $delivery->ref_id }} · percobaan {{ $delivery->attempt }} · HTTP {{ $delivery->http_status ?? 'menunggu' }}</p>@empty<p class="py-3 text-sm text-slate-600">Belum ada webhook.</p>@endforelse</section>
    </main>
</body>
</html>
