@php($seo = \App\Support\Seo::docs())
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-seo-head :title="\App\Support\Seo::pageTitle($seo['title'])" :description="$seo['description']" :canonical="\App\Support\Seo::url('docs')" />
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
                @foreach (['GET /balance' => 'Cek saldo rupiah', 'GET /products' => 'Daftar SKU, harga, dan ketersediaan', 'POST /check-id' => 'Cek nama pemain (tersedia di sandbox)', 'POST /transactions' => 'Buat pesanan', 'GET /transactions/{ref_id}' => 'Periksa status pesanan'] as $path => $description)
                    <div class="flex flex-wrap justify-between gap-2 py-3 text-sm"><code class="font-bold text-indigo-800">{{ $path }}</code><span>{{ $description }}</span></div>
                @endforeach
            </div>
            <p>Contoh PHP untuk sandbox. Isi variabel dari penyimpanan rahasia di server Anda. Ganti referensi hanya untuk pesanan baru.</p>
            <pre class="overflow-x-auto rounded-2xl bg-slate-900 p-5 text-sm leading-6 text-teal-100"><code>$time = (string) time();
$body = json_encode([
    'ref_id' => 'ORDER-001',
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
            <p>Webhook final dikirim melalui POST dengan event <code>transaction.updated</code> di <code>X-SakuStok-Event</code>. Verifikasi <code>X-SakuStok-Signature</code> memakai HMAC-SHA256 atas body mentah dengan secret mode yang sesuai. Pengiriman dicoba hingga delapan kali.</p>
            <p>Header <code>X-SakuStok-Event-Id</code> tetap sama pada setiap percobaan untuk satu event. Header ini di luar tanda tangan. Setelah verifikasi, simpan <code>data.trx_id</code> per akun dan mode dengan batasan unik dalam transaksi yang sama dengan perubahan bisnis. Abaikan duplikat yang sudah diproses dan balas HTTP 2xx, termasuk saat header baru belum tersedia.</p>
            <p class="rounded-xl bg-indigo-50 p-4 text-sm">Kode 00: diterima atau berhasil. 10–13: akses ditolak. 20: saldo kurang. 21–23: produk atau tujuan bermasalah. 24: konflik referensi. 25: tidak ditemukan. 29: terlalu banyak permintaan. 30: transaksi gagal. 99: periksa kembali status.</p>
        </section>
        <section id="sinkron-katalog" class="scroll-mt-6 space-y-4 rounded-2xl border border-indigo-100 bg-white p-6">
            <h2 class="text-xl font-bold">4. Sinkron katalog ke website toko</h2>
            <p>Untuk server PHP 8.2 dengan ekstensi cURL, <a class="font-bold text-indigo-700 underline" href="{{ route('client.download') }}">unduh skrip sinkronisasi</a> dan letakkan di luar direktori publik toko. Skrip ini hanya membaca <code>GET /products</code>. Gunakan kunci member dari menu Integrasi API, bukan kredensial pemasok.</p>
            <p>Atur variabel lingkungan proses CLI di server toko. Simpan kunci dan secret melalui pengelola rahasia. Jangan menulisnya dalam kode frontend atau argumen perintah. File <code>.env</code> tidak dimuat otomatis oleh skrip mandiri.</p>
            <pre class="overflow-auto rounded-xl bg-slate-950 p-4 text-sm leading-6 text-teal-100"><code>SAKUSTOK_BASE_URL={{ url('/api/v1') }}
SAKUSTOK_MODE=sandbox
SAKUSTOK_API_KEY=&lt;kunci member sandbox&gt;
SAKUSTOK_SECRET=&lt;secret member sandbox&gt;
SAKUSTOK_DIRECTORY=/srv/toko/privat
SAKUSTOK_MARGIN=1000</code></pre>
            <p>Gunakan URL HTTPS server SakuStok yang dipercaya. Alamat localhost hanya untuk uji satu mesin. Pastikan direktori tujuan sudah ada dan dapat ditulis. Jalankan skrip lewat CLI, lalu jadwalkan dengan cron setiap 10 menit dengan variabel yang sama.</p>
            <pre class="overflow-auto rounded-xl bg-slate-950 p-4 text-sm text-teal-100"><code>*/10 * * * * /usr/bin/php /srv/toko/privat/sakustok-sync.php</code></pre>
            <p>Baca <code>products</code> dari <code>sakustok-sandbox.json</code>. Untuk katalog panel gunakan mode <code>production</code>, pasangan kunci produksi, dan IP server terdaftar. Hasil disimpan terpisah di <code>sakustok-production.json</code>. CSV manual tersedia di <a href="{{ route('client.csv') }}" class="font-bold text-indigo-700 underline">unduhan produk</a>.</p>
            <p>Gunakan <code>sku</code> sebagai identitas tetap dan tampilkan hanya <code>status=active</code>. Harga toko <code>retail_price</code> adalah <code>price</code> ditambah margin rupiah. Jangan tampilkan file mentah ke pembeli. Kirim <code>price</code> sebagai <code>max_price</code> saat membuat pesanan.</p>
            <p>Untuk integrasi bahasa lain, simpan header <code>ETag</code> dan kirim kembali melalui <code>If-None-Match</code>. HTTP 304 berarti katalog tidak berubah. HTTP 200 dengan <code>meta.full=true</code> memuat seluruh katalog untuk mode kunci tersebut, termasuk status nonaktif. Nonaktifkan SKU yang hilang hanya setelah respons lengkap tervalidasi. Jika permintaan gagal, pertahankan data terakhir.</p>
        </section>
    </main>
</body>
</html>
