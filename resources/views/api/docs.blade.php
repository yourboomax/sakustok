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
<body class="api-docs bg-slate-50 font-sans text-[#0a1938] antialiased">
    <x-site-header />
    <main class="mx-auto max-w-4xl space-y-7 px-5 pb-16 pt-9 leading-7">
        <header class="rounded-3xl bg-[#0a1938] p-7 text-white">
            <p class="text-sm font-bold uppercase tracking-widest text-teal-200">Developer / Versi 1</p>
            <h1 class="mb-4 mt-2 text-3xl font-bold">Dokumentasi API H2H</h1>
            <code class="break-all text-sm">{{ url('/api/v1') }}</code>
            <div class="mt-5 flex flex-wrap items-center gap-x-6 gap-y-3">
                <a href="{{ route('credentials.index') }}" class="sks-secondary"><x-sks-icon name="key" size="17" /> Kelola kunci API</a>
                <a class="font-bold text-teal-200 underline" href="{{ route('docs.openapi') }}">Unduh OpenAPI 3.0 (YAML)</a>
            </div>
        </header>
        <nav class="sks-groups" aria-label="Bagian dokumentasi API">
            <a href="#autentikasi">Autentikasi</a>
            <a href="#profile">Profile</a>
            <a href="#prepaid">Prepaid</a>
            <a href="#social">Sosial Media</a>
            <a href="#game">Game &amp; Streaming</a>
            <a href="#digital">Produk Digital</a>
            <a href="#callback">Callback</a>
        </nav>
        <section id="autentikasi" class="space-y-3">
            <h2 class="text-xl font-bold">1. Mulai dari sandbox</h2>
            <p>Verifikasi email, buka foto profil → Edit Profile → <a class="font-bold text-indigo-800 underline" href="{{ route('credentials.index') }}">Pengaturan API</a>. Pilih Development, masukkan kata sandi, lalu tekan Buat API key. Kunci sandbox dan secret hanya muncul sekali. Simpan API key dan secret hanya di server Anda. Kunci produksi terpisah dan wajib menggunakan IP yang sudah didaftarkan.</p>
            <p>Gunakan JSON tanpa parameter URL. Kirim <code>X-API-Key</code>, <code>X-Timestamp</code> (detik Unix, toleransi 300 detik), dan <code>X-Signature</code>. Hitung HMAC-SHA256 heksadesimal dari timestamp, titik, dan byte persis isi permintaan. Untuk GET, isi permintaan kosong.</p>
        </section>
        <section id="profile" class="space-y-3">
            <h2 class="text-xl font-bold">Profile dan saldo</h2>
            <p>API ID membantu Anda mengenali kunci di panel. Gunakan API key lengkap untuk mengakses <code>GET /balance</code>. Saldo produksi berasal dari deposit member. Mengubah Whitelist IP atau Callback URL lewat Simpan perubahan mempertahankan API key dan secret.</p>
            <p>Member baru memakai harga Basic. Satu transaksi API produksi yang berhasil membuka harga Spesial untuk pesanan API berikutnya. Ambil ulang <code>GET /products</code> setelah level berubah. Pesanan manual di panel memakai harga Basic dan mencabut Spesial saat saldo terpotong. Hanya admin yang bisa memulihkannya.</p>
        </section>
        <section id="prepaid" class="space-y-3">
            <h2 class="text-xl font-bold">2. Kirim permintaan</h2>
            <div class="divide-y rounded-2xl border bg-white px-5">
                @foreach (['GET /balance' => 'Cek saldo rupiah', 'GET /products' => 'Daftar SKU, harga, dan ketersediaan', 'GET /products/{sku}' => 'Harga dan format tujuan satu produk', 'GET /categories' => 'Kategori dan merek yang dapat dipesan', 'POST /check-id' => 'Cek nama pemain', 'POST /transactions' => 'Buat pesanan', 'GET /transactions/{ref_id}' => 'Periksa status pesanan', 'POST /transactions/search' => 'Riwayat pesanan', 'POST /transactions/delivery' => 'Buka data produk digital', 'POST /mutations/search' => 'Riwayat mutasi saldo'] as $path => $description)
                    <div class="flex flex-wrap justify-between gap-2 py-3 text-sm"><code class="font-bold text-indigo-800">{{ $path }}</code><span>{{ $description }}</span></div>
                @endforeach
            </div>
            <p>Batas per menit adalah 120 permintaan per kunci dan 300 per IP. Contoh di bawah memakai variabel lingkungan server <code>SAKUSTOK_API_KEY</code> dan <code>SAKUSTOK_SECRET</code> khusus sandbox. Ganti referensi hanya untuk pesanan baru.</p>
            <details class="rounded-xl border bg-white p-4" open>
            <summary class="cursor-pointer font-bold">PHP dengan cURL</summary>
            <pre class="mt-3 overflow-x-auto rounded-xl bg-slate-900 p-4 text-sm leading-6 text-teal-100"><code>$apiKey = getenv('SAKUSTOK_API_KEY');
$secret = getenv('SAKUSTOK_SECRET');
$time = (string) time();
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
echo curl_exec($curl);</code></pre>
            </details>
            @include('api.languages')
            <p>Setiap produk di <code>GET /products</code> dapat memuat <code>description</code> (deskripsi, maksimal 1.000 karakter), <code>notes</code> (catatan, maksimal 500 karakter) dan <code>process_estimate</code> (estimasi dalam menit, bilangan bulat 1 sampai 65.535). Ketiganya bernilai <code>null</code> jika belum diisi. Tampilkan deskripsi dan catatan sebagai teks polos. Klien lama dapat mengabaikan ketiga kolom ini.</p>
            <h3 id="social" class="text-lg font-bold">Sosial Media</h3>
            <p>Pilih produk aktif dengan <code>category</code> bernilai <code>social</code> dari <code>GET /products</code>. Satu SKU mewakili satu paket dengan nominal tetap. Ikuti format ID tujuan di catatan produk. Jangan mengirim kata sandi, kode OTP, atau tautan akun.</p>
            <p>Kirim <code>sku</code>, <code>destination</code> dan <code>ref_id</code> ke <code>POST /transactions</code>. Jumlah paket mengikuti SKU. Jika belum ada SKU aktif, tunggu pembaruan katalog.</p>
            <h3 id="game" class="text-lg font-bold">Game &amp; Streaming</h3>
            <p>Ambil SKU dan harga terbaru dengan <code>GET /products</code>. Gunakan <code>destination</code> untuk ID pemain. Untuk Mobile Legends yang membutuhkan zona, pisahkan ID pemain dan ID server ke dalam dua kolom. Cek nama melalui <code>POST /check-id</code>. Sandbox memberi nama simulasi, produksi tersedia untuk game yang didukung.</p>
            <h3 id="digital" class="text-lg font-bold">Produk Digital</h3>
            <p>Produk dengan <code>category</code> bernilai <code>digital</code> berupa akun, undangan atau kode. Isi <code>destination</code> dengan email atau nama pembeli. Pengiriman dilakukan manual, jadi status <code>pending</code> dapat berlangsung lebih lama daripada pulsa atau game.</p>
            <p>Setelah <code>success</code>, kirim <code>ref_id</code> ke <code>POST /transactions/delivery</code> untuk membaca <code>accounts</code>. Data itu tidak disimpan di SakuStok dan tidak pernah muncul di <code>sn</code>, webhook atau CSV. Teruskan langsung ke pembeli dan jangan mencatatnya di log.</p>
            <h3 id="riwayat" class="text-lg font-bold">Riwayat untuk rekonsiliasi</h3>
            <p>Gunakan <code>POST /transactions/search</code> dan <code>POST /mutations/search</code> dengan filter tanggal WIB. Filter berada di body supaya ikut ditandatangani. Bila <code>next_cursor</code> berisi nilai, kirim kembali sebagai <code>cursor</code> dengan filter yang sama untuk halaman berikutnya.</p>
            <p>Gunakan 1–100 huruf Latin, angka, garis bawah atau tanda hubung untuk <code>ref_id</code>. Kirim tujuan dan zona sebagai string sesuai format produk agar nol di depan tetap ada. Isi <code>zone</code> hanya jika <code>needs_zone=true</code>. Parameter opsional <code>max_price</code> membatasi harga beli dalam rupiah.</p>
            @include('api.examples')
        </section>
        <section id="callback" class="space-y-3">
            <h2 class="text-xl font-bold">3. Cocokkan status dan webhook</h2>
            <p><code>pending</code> berarti pesanan diterima, bukan sukses. Tunggu <code>success</code> atau <code>failed</code>. Pesanan produksi yang gagal mendapat refund otomatis. Bila koneksi terputus, periksa status dengan referensi yang sama. Referensi unik per akun, termasuk lintas mode.</p>
            <p>Di sandbox gunakan <code>TEST-SUCCESS</code>, <code>TEST-FAILED</code>, <code>TEST-PENDING</code>, atau <code>TEST-TIMEOUT</code>. Saldo sandbox bersifat tetap dan tidak mengurangi saldo member.</p>
            <p>Pengulangan dengan <code>ref_id</code>, mode, SKU, tujuan dan zona yang sama mengembalikan pesanan awal tanpa debit baru. Cek status dengan kunci mode yang sama. Sandbox tidak mengirim webhook keluar.</p>
            <p>Di produksi, atur URL HTTPS publik untuk menerima POST saat status final. Periksa <code>X-SakuStok-Event</code> bernilai <code>transaction.updated</code>. Bandingkan <code>X-SakuStok-Signature</code> dengan HMAC-SHA256 heksadesimal atas body mentah memakai secret produksi secara waktu konstan. Tanpa balasan 2xx, jeda percobaan ulang adalah 1, 5, 15, 60, 360, 360, 360 menit (maksimal delapan percobaan).</p>
            <p>Header <code>X-SakuStok-Event-Id</code> tetap sama pada setiap percobaan untuk satu event. Versi v2 menyertakan tanda tangan tambahan <code>X-SakuStok-Signature-V2</code> berupa HMAC-SHA256 heksadesimal atas <code>v2.EVENT_ID.transaction.updated.SEQUENCE.BODY_MENTAH</code>. Ambil versi dari <code>X-SakuStok-Version</code>, tipe dari <code>X-SakuStok-Event</code> dan nomor urut dari <code>X-SakuStok-Sequence</code>. Verifikasi sebelum memproses. Setelah migrasi wajibkan v2. Tanda tangan lama hanya mencakup body. Satu transaksi dapat mengirim lebih dari satu event, misalnya saat SN menyusul sesudah status final. Deduplikasi dengan ID event per akun dan mode, bukan hanya <code>data.trx_id</code>. Efek keuangan tetap satu kali per <code>data.trx_id</code>, dan SN yang sudah terisi jangan diganti nilai kosong karena urutan kedatangan tidak dijamin. Balas HTTP 2xx untuk duplikat yang sudah diproses.</p>
            <a class="sks-secondary" href="{{ route('integration.callback') }}">Buka Callback Tester</a>
            @include('api.codes')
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
            <p>Untuk game lintas negara, kelompokkan produk berdasarkan <code>brand</code> dan <code>region</code>. Misalnya, Mobile Legends <code>id</code> untuk Indonesia, <code>my</code> untuk Malaysia, dan <code>global</code> untuk Global. Nilai <code>null</code> berarti wilayah tidak berlaku atau belum diketahui, bukan Indonesia. Pilih SKU sesuai wilayah akun. <code>zone</code> tetap nomor server pemain.</p>
            <p>Gunakan <code>sku</code> sebagai identitas tetap dan tampilkan hanya <code>status=active</code>. Harga toko <code>retail_price</code> adalah <code>price</code> ditambah margin rupiah. Jangan tampilkan file mentah ke pembeli. Kirim <code>price</code> sebagai <code>max_price</code> saat membuat pesanan.</p>
            <p>Untuk integrasi bahasa lain, simpan header <code>ETag</code> dan kirim kembali melalui <code>If-None-Match</code>. HTTP 304 berarti katalog tidak berubah. HTTP 200 dengan <code>meta.full=true</code> memuat seluruh katalog untuk mode kunci tersebut, termasuk status nonaktif. Nonaktifkan SKU yang hilang hanya setelah respons lengkap tervalidasi. Jika permintaan gagal, pertahankan data terakhir.</p>
        </section>
    </main>
</body>
</html>
