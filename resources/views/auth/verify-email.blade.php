<x-guest-layout>
    <h1 class="text-xl font-bold">Verifikasi alamat email</h1>
    <p class="mt-3 text-sm leading-6 text-slate-600">Buka tautan verifikasi di email Anda sebelum menambah saldo atau membuat transaksi. Periksa juga folder spam.</p>
    <x-verification-delivery-error />
    @if (session('status') === 'verification-link-sent')
        <p role="status" class="mt-4 rounded-xl bg-teal-50 p-3 text-sm font-semibold text-teal-900">Tautan verifikasi baru sudah dikirim.</p>
    @endif
    <form method="POST" action="{{ route('verification.send') }}" class="mt-5">@csrf<button class="min-h-11 w-full rounded-xl bg-indigo-700 px-4 font-semibold text-white hover:bg-indigo-800">Kirim ulang tautan verifikasi</button></form>
    <form method="POST" action="{{ route('logout') }}" class="mt-3 text-center">@csrf<button class="min-h-11 px-4 text-sm font-semibold text-slate-600 hover:underline">Keluar</button></form>
</x-guest-layout>
