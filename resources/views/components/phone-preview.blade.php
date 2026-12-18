<div aria-hidden="true" class="phone-preview select-none">
    <div class="h-full overflow-hidden rounded-[2rem] bg-[#f5f6fc] text-[#0a1938]">
        <div class="flex h-8 items-center justify-between px-5 text-[10px] font-bold">
            <span>09.41</span><span class="h-4 w-16 rounded-full bg-slate-950"></span>
            <svg viewBox="0 0 34 12" class="w-8" fill="currentColor"><path d="M1 10V7h2v3zm4 0V5h2v5zm4 0V3h2v7zm4 0V1h2v9z"/><rect x="20" y="3" width="13" height="7" rx="2"/></svg>
        </div>
        <div class="flex items-center justify-between px-4 py-2">
            <x-application-logo class="h-auto w-[51%]" />
            <span class="rounded-full bg-indigo-100 px-2 py-1 text-[10px] font-bold text-indigo-800">Reseller</span>
        </div>
        <div class="relative isolate mx-3 mt-2 overflow-hidden rounded-2xl bg-gradient-to-br from-[#443cbd] to-[#174c87] p-4 text-white shadow-md">
            <img src="{{ asset('images/sakustok/sakustok-icon.svg') }}" alt="" width="108" height="108" class="absolute -bottom-12 -right-4 -z-10 -rotate-12 opacity-40">
            <p class="text-[11px] font-semibold text-teal-100">Panel reseller</p>
            <p class="mt-1 text-xl font-bold leading-tight tracking-tight">Satu saldo untuk semua layanan</p>
        </div>
        <p class="px-4 pb-2 pt-4 text-left text-[13px] font-bold">Layanan reseller</p>
        <div class="mx-3 grid grid-cols-2 gap-2 rounded-2xl bg-white px-3 py-4 text-[11px]">
            <div class="flex items-center gap-2"><x-category-icon type="api" :size="30" /><span class="font-semibold">API H2H</span></div>
            <div class="flex items-center gap-2"><x-category-icon type="voucher" :size="30" /><span class="font-semibold">Satu saldo</span></div>
            <div class="flex items-center gap-2"><x-category-icon type="data" :size="30" /><span class="font-semibold">Harga transparan</span></div>
            <div class="flex items-center gap-2"><x-category-icon type="listrik" :size="30" /><span class="font-semibold">Pantau transaksi</span></div>
        </div>
        <p class="px-4 pb-2 pt-4 text-[13px] font-bold">Integrasi toko</p>
        <div class="mx-3 flex items-center gap-3 rounded-2xl bg-white p-3 text-[11px]">
            <x-category-icon type="api" :size="28" />
            <div><b>API H2H</b><p class="text-slate-600">Sinkronkan produk dan harga</p></div>
        </div>
        <div class="mt-4 flex justify-around border-t bg-white py-4 text-[11px] font-semibold text-slate-600"><span class="text-indigo-700">Beranda</span><span>Riwayat</span><span>Saldo</span><span>Akun</span></div>
    </div>
</div>
