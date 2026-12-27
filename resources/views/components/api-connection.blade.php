@props(['mode', 'label', 'credential', 'retry', 'active', 'revoked', 'isFrozen'])
@php
    $production = $mode === 'production';
    $address = $retry && is_string(old('webhook_url')) ? old('webhook_url') : $credential?->webhook_url;
    $ips = implode("\n", array_filter((array) ($retry ? old('ip_whitelist') : $credential?->ip_whitelist), 'is_string'));
@endphp
<div class="api-fields space-y-4 text-sm">
    <div class="api-identity">
        <div><strong class="mb-2 block">API ID</strong>
            <span class="api-readonly">{{ $credential ? $credential->id : 'Belum ada' }}</span>
        </div>
        <div><strong class="mb-2 block">API Key</strong>
            <span class="api-readonly break-all">{{ $credential ? $credential->api_key_prefix.'••••••••' : 'Belum ada' }}</span>
        </div>
    </div>
    @if (! $credential)
        <p class="text-sm leading-6 text-slate-600">Belum ada kredensial {{ $label }}. API key dan secret hanya muncul sekali saat dibuat.</p>
    @else
        <p class="text-xs leading-5 text-slate-600">API ID untuk mengenali kunci di sini. Kirim API key lengkap sebagai <code>X-API-Key</code>. Jika hilang, buat ulang kunci dan perbarui konfigurasi toko.</p>
    @endif
    @unless ($isFrozen)
        <a class="api-form-link" href="#api-form-{{ $mode }}">
            <x-sks-icon name="key" size="17" />
            {{ $active ? 'Edit koneksi' : ($revoked ? 'Siapkan kunci baru' : 'Siapkan API key') }}
            <x-sks-icon name="down" size="16" />
        </a>
    @endunless
    <x-api-sign-example />
    @unless ($isFrozen)
        <form id="api-form-{{ $mode }}" tabindex="-1" method="POST" action="{{ $active ? route('credentials.update', $mode) : route('credentials.store') }}"
              aria-label="API {{ $label }}" class="space-y-4" x-data="submitState" @submit="begin">
            @csrf
            <input type="hidden" name="mode" value="{{ $mode }}">
            <input type="hidden" name="version" value="{{ $credential?->formVersion() ?? 'new' }}">
            <label class="block font-bold">Whitelist IP
                @if ($production)
                    <textarea name="ip_whitelist" rows="2" required class="mt-2 block w-full rounded-xl border-slate-300 font-mono text-sm font-normal" placeholder="203.0.113.10" aria-describedby="ip-help">{{ $ips }}</textarea>
                    <span id="ip-help" class="mt-2 block text-xs font-normal leading-5 text-slate-600">IP server Production wajib diisi. Pisahkan dengan koma atau baris baru. Maksimal 20 IP.</span>
                @else
                    <span class="api-readonly mt-2 font-normal">Tidak diperlukan untuk Development</span>
                @endif
            </label>
            <label class="block font-bold">Callback URL <span class="font-normal text-slate-600">(opsional)</span>
                <x-text-input name="webhook_url" type="url" maxlength="255" :value="$address" placeholder="https://contoh.id/callback" class="mt-2 block min-h-11 w-full font-normal" />
                <span class="mt-2 block text-xs font-normal leading-5 text-slate-600">{{ $production ? 'Alamat HTTPS publik untuk menerima status akhir. Tanpa port atau parameter tambahan.' : 'Development tidak mengirim callback. Isi callback dapat dilihat di menu Contoh callback.' }}</span>
            </label>
            <label class="block font-bold">API Status
                <select class="mt-2 block min-h-11 w-full rounded-xl border-slate-300 text-sm font-normal"
                        @change="switchTo($event.target.value, true)" aria-describedby="mode-help-{{ $mode }}">
                    <option value="sandbox" @selected(! $production)>Development</option>
                    <option value="production" @selected($production)>Production</option>
                </select>
                <span id="mode-help-{{ $mode }}" class="mt-2 block text-xs font-normal leading-5 text-slate-600">
                    Setiap mode punya kunci sendiri. Berpindah mode hanya membuka pengaturannya.
                </span>
            </label>
            <label class="block font-bold">Kata sandi saat ini
                <x-text-input type="password" name="password" autocomplete="current-password" required class="mt-2 block min-h-11 w-full font-normal" />
            </label>
            <div class="flex flex-wrap items-center gap-3">
                @if ($active)
                    <button class="sks-primary" type="submit" :disabled="submitting">
                        <span x-text="submitting ? 'Menyimpan…' : 'Simpan perubahan'">Simpan perubahan</span>
                    </button>
                    <button class="sks-secondary" type="reset">Batalkan</button>
                @else
                    <button type="submit" class="sks-primary" :disabled="submitting" aria-label="{{ ($credential ? 'Buat ulang API key ' : 'Buat API key ').$label }}">
                        <span x-show="!submitting">{{ $credential ? 'Buat ulang API key' : 'Buat API key' }}</span>
                        <span x-show="submitting" x-cloak>Memproses...</span>
                    </button>
                @endif
            </div>
            @if ($active)
                <p class="text-xs text-slate-600">Menyimpan pengaturan tidak mengganti API key atau secret.</p>
                <details class="rounded-xl border border-amber-200 bg-amber-50 p-3">
                    <summary class="cursor-pointer font-semibold text-amber-950">Buat ulang API key {{ $label }}</summary>
                    <p class="my-3 text-sm leading-6 text-amber-950">Kunci dan secret lama langsung berhenti berfungsi. Masukkan kata sandi di atas lalu salin keduanya ke server toko setelah terbit.</p>
                    <button type="submit" formaction="{{ route('credentials.store') }}" :disabled="submitting" class="min-h-11 rounded-xl bg-amber-950 px-4 text-sm font-bold text-white">Ya, ganti kunci {{ $label }}</button>
                </details>
            @endif
        </form>
    @else
        <p>Whitelist IP · {{ $credential?->ip_whitelist ? implode(', ', $credential->ip_whitelist) : 'Tidak diatur' }}</p>
        <p class="break-all">Callback URL · {{ $credential?->webhook_url ?: 'Tidak diatur' }}</p>
        <p>API Status · Akses dibekukan</p>
    @endunless
</div>
