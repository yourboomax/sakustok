<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dokumentasi API H2H · SakuStok</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-50 text-[#0a1938] antialiased">
    <nav class="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-3 px-5 py-6">
        <a href="{{ route('home') }}"><x-application-logo class="h-auto w-44" /></a>
        <a href="{{ route('credentials.index') }}" class="rounded-full bg-indigo-700 px-5 py-3 text-sm font-bold text-white hover:bg-indigo-800">Kelola kunci API</a>
    </nav>
    <main class="mx-auto max-w-4xl space-y-7 px-5 pb-16 leading-7">
        <header class="rounded-3xl bg-[#0a1938] p-7 text-white">
            <p class="text-sm font-bold uppercase tracking-widest text-teal-200">Developer / Versi 1</p>
            <h1 class="mb-4 mt-2 text-3xl font-bold">Dokumentasi API H2H</h1>
            <code class="break-all text-sm">{{ url('/api/v1') }}</code>
        </header>
        <section class="space-y-3">
            <h2 class="text-xl font-bold">1. Mulai dari sandbox</h2>
            <p>Verifikasi email, buka menu Kelola API H2H, lalu buat kunci sandbox. Simpan API key dan secret hanya di server Anda. Kunci produksi terpisah dan wajib menggunakan IP yang sudah didaftarkan.</p>
            <p>Gunakan JSON tanpa parameter URL. Kirim <code>X-API-Key</code>, <code>X-Timestamp</code> (detik Unix, toleransi 300 detik), dan <code>X-Signature</code>. Hitung HMAC-SHA256 heksadesimal dari timestamp, titik, dan byte persis isi permintaan. Untuk GET, isi permintaan kosong.</p>
        </section>
        <section class="space-y-3">
            <h2 class="text-xl font-bold">2. Kirim permintaan</h2>
            <div class="divide-y rounded-2xl border bg-white px-5">
                @foreach (['GET /balance' => 'Cek saldo rupiah', 'GET /products' => 'Daftar SKU, harga, dan ketersediaan', 'POST /check-id' => 'Simulasi nama pemain (SKU dan tujuan)', 'POST /transactions' => 'Buat pesanan', 'GET /transactions/{ref_id}' => 'Periksa status pesanan'] as $path => $description)
                    <div class="flex flex-wrap justify-between gap-2 py-3 text-sm"><code class="font-bold text-indigo-800">{{ $path }}</code><span>{{ $description }}</span></div>
                @endforeach
            </div>
            <p>Contoh PHP untuk sandbox. Isi variabel dari penyimpanan rahasia di server Anda. Ganti referensi hanya untuk pesanan baru.</p>
            <pre class="overflow-x-auto rounded-2xl bg-slate-900 p-5 text-sm leading-6 text-teal-100"><code>$time = (string) time();
$body = json_encode([
    'ref_id' => 'DEMO-001',
    'sku' => 'TEST-SUCCESS',
    'destination' => '0012345',
]);
$sign = hash_hmac('sha256', $time.'.'.$body, $secret);
$curl = curl_init('{{ url('/api/v1/transactions') }}');
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-API-Key: '.$apiKey,
        'X-Timestamp: '.$time,
        'X-Signature: '.$sign,
    ],
]);
$response = curl_exec($curl);</code></pre>
            <p>Untuk produk dengan <code>needs_zone</code>, tambahkan <code>zone</code>. Kirim tujuan dan zona sebagai string digit agar nol di depan tetap ada. Parameter opsional <code>max_price</code> membatasi harga beli dalam rupiah.</p>
        </section>
        <section class="space-y-3">
            <h2 class="text-xl font-bold">3. Cocokkan status dan webhook</h2>
            <p><code>pending</code> berarti pesanan diterima, bukan sukses. Tunggu <code>success</code> atau <code>failed</code>. Pesanan produksi yang gagal mendapat refund otomatis. Bila koneksi terputus, periksa status dengan referensi yang sama. Referensi unik per akun, termasuk lintas mode.</p>
            <p>Di sandbox gunakan <code>TEST-SUCCESS</code>, <code>TEST-FAILED</code>, <code>TEST-PENDING</code>, atau <code>TEST-TIMEOUT</code>. Saldo sandbox bersifat tetap dan tidak mengurangi saldo member.</p>
            <p>Webhook final dikirim melalui POST dengan event <code>transaction.updated</code> di <code>X-SakuStok-Event</code>. Verifikasi <code>X-SakuStok-Signature</code> memakai HMAC-SHA256 atas body mentah dengan secret mode yang sesuai. Abaikan duplikat berdasarkan <code>data.trx_id</code> dan balas HTTP 2xx. Pengiriman dicoba hingga delapan kali.</p>
            <p class="rounded-xl bg-indigo-50 p-4 text-sm">Kode 00: diterima atau berhasil. 10–13: akses ditolak. 20: saldo kurang. 21–23: produk atau tujuan bermasalah. 24: konflik referensi. 25: tidak ditemukan. 29: terlalu banyak permintaan. 30: transaksi gagal. 99: periksa kembali status.</p>
        </section>
    </main>
</body>
</html>
