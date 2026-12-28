@use('App\Support\Seo')
@php
    $topic = request()->route('topic');
    $seo = Seo::docs($topic);
@endphp
<x-public-layout :title="Seo::pageTitle($seo['title'])" :description="$seo['description']" :canonical="Seo::url($topic ? 'docs/'.$topic : 'docs')"
    :heading="$seo['title']" lead="REST JSON versi 1. Satu format transaksi untuk pulsa, paket data, PPOB, voucher, dan top up game.">
    <x-slot:actions>
        <a href="{{ route('credentials.index') }}" class="sks-primary"><x-sks-icon name="key" size="17" /> Kelola API key</a>
        <a class="sks-secondary" href="{{ route('docs.openapi') }}">Unduh OpenAPI 3.0</a>
    </x-slot:actions>
    <main class="site-width page-body api-docs">
        <nav aria-label="Bagian dokumentasi API">
            <a href="{{ route('docs') }}" @unless ($topic) aria-current="page" @endunless>Semua topik</a>
            @foreach (Seo::DOC_TOPICS as $key => $label)
                <a href="{{ route('docs.topic', $key) }}" @if ($topic === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="docs-body">
            @if (!$topic || $topic === 'autentikasi')
            <section id="autentikasi">
                <h2>Autentikasi</h2>
                <p class="docs-base"><span>Base URL</span><code>{{ url('/api/v1') }}</code></p>
                <p>Verifikasi email, lalu buka <a href="{{ route('credentials.index') }}">Pengaturan API</a> dan buat kunci untuk lingkungan yang dipakai. API key dan secret hanya tampil sekali. Simpan keduanya di server Anda, bukan di aplikasi pelanggan.</p>
                <dl class="docs-modes">
                    <div>
                        <dt>Development</dt>
                        <dd>Untuk membangun integrasi. Memakai SKU <code>DEV-*</code>, saldo tetap, dan tidak memotong deposit. Nilai <code>mode</code> pada respons adalah <code>sandbox</code>.</dd>
                    </div>
                    <div>
                        <dt>Production</dt>
                        <dd>Untuk pesanan pelanggan. IP server wajib didaftarkan dan setiap pesanan memotong saldo deposit. Nilai <code>mode</code> adalah <code>production</code>.</dd>
                    </div>
                </dl>
                <p>Kirim tiga header pada setiap permintaan:</p>
                <dl class="docs-list">
                    <div><dt><code>X-API-Key</code></dt><dd>API key lengkap.</dd></div>
                    <div><dt><code>X-Timestamp</code></dt><dd>Waktu Unix dalam detik. Selisih maksimal 300 detik.</dd></div>
                    <div><dt><code>X-Signature</code></dt><dd>HMAC-SHA256 heksadesimal dari timestamp, titik, dan body mentah, dengan secret sebagai kuncinya. Untuk GET, body kosong.</dd></div>
                </dl>
                <p>Kirim body JSON tanpa parameter URL. Batas permintaan 120 per menit untuk setiap kunci dan 300 per menit untuk setiap IP.</p>
                <details open>
                    <summary>PHP dengan cURL</summary>
                    <pre><code>$apiKey = getenv('SAKUSTOK_API_KEY');
$secret = getenv('SAKUSTOK_SECRET');
$time = (string) time();
$body = json_encode([
    'ref_id' => 'ORDER-001',
    'sku' => 'DEV-SUCCESS',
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
            </section>
            @endif
            @if (!$topic || $topic === 'prepaid')
            <section id="prepaid">
                <h2>Endpoint</h2>
                <dl class="docs-list">
                    @foreach (['GET /balance' => 'Saldo deposit dalam rupiah', 'GET /products' => 'Daftar SKU, harga, dan status', 'GET /products/{sku}' => 'Harga dan format tujuan satu produk', 'GET /categories' => 'Kategori dan merek yang dapat dipesan', 'POST /check-id' => 'Nama pemain dari ID tujuan', 'POST /transactions' => 'Buat pesanan', 'GET /transactions/{ref_id}' => 'Status pesanan', 'POST /transactions/search' => 'Riwayat pesanan', 'POST /transactions/delivery' => 'Data produk digital', 'POST /mutations/search' => 'Riwayat mutasi saldo'] as $path => $description)
                        <div><dt><code>{{ $path }}</code></dt><dd>{{ $description }}</dd></div>
                    @endforeach
                </dl>
                <p>Gunakan <code>ref_id</code> berisi 1–100 huruf Latin, angka, garis bawah, atau tanda hubung. Kirim tujuan dan zona sebagai string agar nol di depan tetap ada. Isi <code>zone</code> hanya jika <code>needs_zone=true</code>. Kolom opsional <code>max_price</code> menolak pesanan bila harga beli melebihi batas Anda.</p>
                <p>Pesanan dengan <code>ref_id</code>, mode, SKU, tujuan, dan zona yang sama mengembalikan transaksi awal tanpa memotong saldo lagi. Referensi unik per akun, termasuk lintas mode.</p>
            </section>
            @endif
            @if (!$topic || $topic === 'profile')
            <section id="profile">
                <h2>Saldo dan harga</h2>
                <p><code>GET /balance</code> mengembalikan saldo deposit yang juga dipakai untuk pesanan lewat web. <code>GET /products</code> mengembalikan harga sesuai level akun saat itu.</p>
                <p>Akun baru memakai harga Basic. Satu transaksi API Production yang berhasil membuka harga Spesial untuk pesanan API berikutnya. Ambil ulang <code>GET /products</code> setelah level berubah. Pesanan lewat web memakai harga Basic dan mencabut level Spesial saat saldo terpotong. Hanya admin yang dapat memulihkannya.</p>
                <p>Produk dapat memuat <code>description</code> (maksimal 1.000 karakter), <code>notes</code> (maksimal 500 karakter), dan <code>process_estimate</code> (menit, 1 sampai 65.535). Nilainya <code>null</code> jika belum diisi. Tampilkan deskripsi dan catatan sebagai teks polos.</p>
            </section>
            @endif
            @if (!$topic || $topic === 'game')
            <section id="game">
                <h2>Top up game</h2>
                <p>Format tujuan Mobile Legends: <strong>User ID + Zone ID</strong>. Untuk profil <code>12345678 (1001)</code>, kirim <code>destination</code> berisi <code>12345678</code> dan <code>zone</code> berisi <code>1001</code>. Gunakan dua kolom terpisah, tanpa tanda kurung. Untuk game lain, ikuti format dan label tujuan pada detail SKU.</p>
                <p>Untuk Mobile Legends dan Magic Chess, cocokkan <code>region</code> produk dengan wilayah akun pemain. Nilai <code>id</code> berarti Indonesia, <code>my</code> Malaysia, dan <code>global</code> Global. Nilai <code>null</code> berarti wilayah tidak berlaku atau belum diketahui, bukan Indonesia.</p>
                <p>Rincian bonus ada di <code>nominal</code> pada setiap produk game. Contohnya, paket 86 Diamonds berisi:</p>
                <pre><code>{"total": 86, "base": 78, "bonus": 8, "unit": "Diamonds", "source": "name"}</code></pre>
                <p><code>total</code> selalu sama dengan <code>base</code> ditambah <code>bonus</code>. Nilai <code>bonus</code> 0 berarti paket itu dipastikan tanpa bonus. Nilai <code>source</code> adalah <code>name</code> bila rinciannya tertulis pada SKU itu, atau <code>equivalent</code> bila berasal dari paket setara di game dan wilayah yang sama.</p>
                <p>Bila <code>nominal</code> bernilai <code>null</code>, bonusnya belum diketahui atau memiliki syarat, misalnya top up pertama. Tampilkan <code>name</code> apa adanya dan jangan menuliskannya sebagai tanpa bonus.</p>
                <p><code>POST /check-id</code> mengembalikan nama pemain untuk game yang mendukungnya. Kode 22 berarti pengecekan game tersebut belum tersedia.</p>
            </section>
            @endif
            @if (!$topic || $topic === 'social')
            <section id="social">
                <h2>Sosial media</h2>
                <p>Pilih produk aktif dengan <code>category</code> bernilai <code>social</code>. Satu SKU mewakili satu paket dengan jumlah tetap. Ikuti format ID tujuan di <code>notes</code>. Jangan meminta kata sandi atau OTP pelanggan.</p>
            </section>
            @endif
            @if (!$topic || $topic === 'digital')
            <section id="digital">
                <h2>Produk digital</h2>
                <p>Produk dengan <code>category</code> bernilai <code>digital</code> berupa akun, undangan, atau kode. Isi <code>destination</code> dengan email atau nama pembeli. Pengirimannya disiapkan manual, jadi status <code>pending</code> dapat berlangsung lebih lama daripada pulsa atau game.</p>
                <p>Setelah <code>success</code>, kirim <code>ref_id</code> ke <code>POST /transactions/delivery</code> untuk membaca <code>accounts</code>. Data itu tidak disimpan di SakuStok dan tidak muncul di <code>sn</code>, callback, atau CSV. Teruskan langsung ke pembeli dan jangan mencatatnya di log.</p>
            </section>
            @endif
            @if (!$topic || $topic === 'contoh')
            @include('api.examples')
            @endif
            @if (!$topic || $topic === 'riwayat')
            <section id="riwayat">
                <h2>Rekonsiliasi</h2>
                <p>Cocokkan pesanan dan mutasi harian lewat <code>POST /transactions/search</code> dan <code>POST /mutations/search</code> dengan filter tanggal WIB. Filter berada di body supaya ikut ditandatangani. Bila <code>next_cursor</code> berisi nilai, kirim kembali sebagai <code>cursor</code> dengan filter yang sama untuk halaman berikutnya.</p>
            </section>
            @endif
            @if (!$topic || $topic === 'callback')
            <section id="callback">
                <h2>Status dan callback</h2>
                <dl class="docs-list">
                    <div><dt><code>pending</code></dt><dd>Pesanan diterima dan sedang diproses. Tunggu status akhir atau cek dengan <code>ref_id</code> yang sama.</dd></div>
                    <div><dt><code>success</code></dt><dd>Pesanan berhasil. <code>sn</code> berisi nomor seri bila layanannya menyediakan.</dd></div>
                    <div><dt><code>failed</code></dt><dd>Pesanan gagal. Saldo yang terpotong dikembalikan otomatis.</dd></div>
                </dl>
                <p>Dengan kunci Development, SKU menentukan hasilnya: <code>DEV-SUCCESS</code>, <code>DEV-FAILED</code>, <code>DEV-PENDING</code>, dan <code>DEV-TIMEOUT</code> yang tetap pending. Lingkungan ini tidak mengirim callback keluar.</p>
                <p>Di Production, isi Callback URL dengan alamat HTTPS publik. SakuStok mengirim POST saat status akhir keluar. Periksa <code>X-SakuStok-Event</code> bernilai <code>transaction.updated</code>, lalu bandingkan <code>X-SakuStok-Signature</code> dengan HMAC-SHA256 heksadesimal atas body mentah memakai secret Anda. Gunakan pembanding waktu konstan.</p>
                <p>Balas HTTP 2xx setelah event tersimpan. Tanpa balasan 2xx, callback dikirim ulang setelah 1, 5, 15, 60, 360, 360, 360 menit, maksimal delapan pengiriman.</p>
                <p>Header <code>X-SakuStok-Event-Id</code> tetap sama pada setiap pengiriman untuk satu event. Versi v2 menyertakan <code>X-SakuStok-Signature-V2</code> berupa HMAC-SHA256 heksadesimal atas <code>v2.EVENT_ID.transaction.updated.SEQUENCE.BODY_MENTAH</code>. Ambil versi dari <code>X-SakuStok-Version</code>, tipe dari <code>X-SakuStok-Event</code>, dan nomor urut dari <code>X-SakuStok-Sequence</code>. Setelah server Anda memakai v2, tolak callback yang hanya membawa tanda tangan lama.</p>
                <p>Satu transaksi dapat mengirim lebih dari satu event, misalnya saat nomor seri menyusul sesudah status akhir. Deduplikasi dengan ID event per akun dan mode. Catat efek keuangan satu kali per <code>data.trx_id</code>, dan jangan mengganti nomor seri yang sudah terisi dengan nilai kosong. Balas 2xx untuk event yang sudah pernah diproses.</p>
                <a class="sks-secondary" href="{{ route('integration.callback') }}">Lihat contoh callback</a>
            </section>
            @endif
            @if (!$topic || $topic === 'kode')
            @include('api.codes')
            @endif
            @if (!$topic || $topic === 'sinkron-katalog')
            <section id="sinkron-katalog">
                <h2>Sinkron katalog</h2>
                <p>Untuk server PHP 8.2 dengan ekstensi cURL, <a href="{{ route('client.download') }}">unduh skrip sinkronisasi</a> dan letakkan di luar direktori publik toko. Skrip ini hanya membaca <code>GET /products</code>. Untuk impor manual, gunakan <a href="{{ route('client.csv') }}">CSV produk</a>.</p>
                <p>Atur variabel lingkungan berikut di server. Skrip tidak membaca berkas <code>.env</code>, jadi simpan kunci dan secret melalui pengelola rahasia server Anda.</p>
                <pre><code>SAKUSTOK_BASE_URL={{ url('/api/v1') }}
SAKUSTOK_MODE=production
SAKUSTOK_API_KEY=&lt;API key&gt;
SAKUSTOK_SECRET=&lt;secret&gt;
SAKUSTOK_DIRECTORY=/srv/toko/privat
SAKUSTOK_MARGIN=1000</code></pre>
                <p>Pastikan direktori tujuan sudah ada dan dapat ditulis, lalu jadwalkan setiap 10 menit:</p>
                <pre><code>*/10 * * * * /usr/bin/php /srv/toko/privat/sakustok-sync.php</code></pre>
                <p>Hasilnya tersimpan di <code>sakustok-production.json</code>. Untuk kunci Development, isi <code>SAKUSTOK_MODE=sandbox</code> dan baca <code>sakustok-sandbox.json</code>. Gunakan <code>sku</code> sebagai identitas tetap dan tampilkan hanya <code>status=active</code>. <code>retail_price</code> adalah <code>price</code> ditambah margin Anda. Kirim <code>price</code> sebagai <code>max_price</code> saat membuat pesanan.</p>
                <p>Untuk bahasa lain, simpan header <code>ETag</code> dan kirim kembali melalui <code>If-None-Match</code>. HTTP 304 berarti katalog tidak berubah. HTTP 200 dengan <code>meta.full=true</code> memuat seluruh katalog, termasuk SKU nonaktif. Nonaktifkan SKU yang hilang hanya setelah respons lengkap tervalidasi. Jika permintaan gagal, pertahankan data terakhir.</p>
            </section>
            @endif
        </div>
    </main>
</x-public-layout>
