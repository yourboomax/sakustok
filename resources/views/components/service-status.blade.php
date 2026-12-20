@props(['service'])
<p class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-900">{{ app(\App\Services\ServiceReadiness::class)->message($service) }} {{ $service === 'Deposit' ? 'Jangan mengirim pembayaran di luar panel.' : 'Anda tetap dapat melihat produk dan harga.' }}</p>
