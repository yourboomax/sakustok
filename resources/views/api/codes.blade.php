<h3 class="font-bold">Kode respons dan galat</h3>
<p>Periksa <code>code</code> sebagai string. Kode 30 menyertakan <code>data</code> transaksi. Galat lain menyertakan pesan, misalnya <code class="break-all">{"success":false,"code":"25","message":"Transaksi tidak ditemukan."}</code></p>
<div class="overflow-x-auto rounded-xl border bg-white">
    <table class="w-full text-left text-sm">
        <thead class="bg-indigo-50"><tr><th class="p-3">Kode</th><th class="p-3">HTTP</th><th class="p-3">Arti dan tindakan</th></tr></thead>
        <tbody class="divide-y">
            @foreach ([
                ['00', '200', 'Diterima atau berhasil. Periksa status transaksi.'],
                ['10', '401', 'Tanda tangan salah. Cocokkan byte body.'],
                ['11', '401', 'Timestamp tidak valid. Sinkronkan jam server.'],
                ['12', '403', 'IP produksi belum terdaftar.'],
                ['13', '401 / 403', 'Kunci tidak valid atau dicabut, akun beku atau email belum terverifikasi.'],
                ['20', '422', 'Saldo tidak cukup.'],
                ['21', '404', 'Produk tidak ditemukan dalam mode ini.'],
                ['22', '422 / 503', 'Produk tidak tersedia, harga melebihi batas atau layanan belum tersedia.'],
                ['23', '422', 'Periksa format JSON, tujuan, zona dan kolom wajib. Hindari parameter URL.'],
                ['24', '409', 'Referensi sudah dipakai dengan data atau mode berbeda.'],
                ['25', '404', 'Transaksi tidak ditemukan untuk akun dan mode ini.'],
                ['29', '429', 'Terlalu banyak permintaan. Tunggu sebelum mencoba lagi.'],
                ['30', '200', 'Transaksi sudah final dan gagal. Saldo yang didebit dikembalikan.'],
                ['99', '500 / 503', 'Gangguan sistem. Cek status dengan ref_id yang sama.'],
            ] as [$code, $http, $meaning])
                <tr><th scope="row" class="p-3 font-mono">{{ $code }}</th><td class="p-3">{{ $http }}</td><td class="p-3">{{ $meaning }}</td></tr>
            @endforeach
        </tbody>
    </table>
</div>
