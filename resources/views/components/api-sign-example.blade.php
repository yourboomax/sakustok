<div class="min-w-0" x-data="copyExample">
    <div class="mb-1 flex items-center justify-between gap-2">
        <strong>Sign</strong>
        <button type="button" @click="copy" class="inline-flex min-h-10 items-center text-xs font-bold text-indigo-800 hover:underline">
            <span x-show="status === 'idle'">Salin contoh PHP</span>
            <span x-cloak x-show="status === 'copied'" role="status">Tersalin</span>
            <span x-cloak x-show="status === 'failed'" role="status">Pilih kode dan salin manual</span>
        </button>
    </div>
    <code class="block select-all break-words rounded-xl bg-[#131f3d] px-4 py-3 text-xs leading-6 text-teal-100" x-ref="value">$sign = hash_hmac('sha256', $time.'.'.$body, $secret);</code>
    <p class="mt-2 text-xs leading-5 text-slate-600">Buat Sign baru untuk setiap request di server toko. Gunakan isi JSON yang dikirim, atau teks kosong untuk GET. <a href="{{ route('member.docs', 'autentikasi') }}" class="font-semibold text-indigo-800 underline">Lihat contoh lengkap</a></p>
</div>
