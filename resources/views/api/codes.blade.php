<section id="kode">
    <h2>Kode respons</h2>
    <p>Bandingkan <code>code</code> sebagai string. Kode 30 menyertakan <code>data</code> transaksi. Kode galat lain menyertakan pesan, misalnya <code>{"success":false,"code":"25","message":"Transaksi tidak ditemukan."}</code></p>
    <div class="docs-table">
        <table>
            <thead><tr><th>Kode</th><th>HTTP</th><th>Arti dan tindakan</th></tr></thead>
            <tbody>
                @foreach ([
                    ['00', '200', 'Diterima atau berhasil. Periksa status transaksi.'],
                    ['10', '401', 'Tanda tangan salah. Cocokkan byte body.'],
                    ['11', '401', 'Timestamp tidak valid. Sinkronkan jam server.'],
                    ['12', '403', 'IP server belum terdaftar di kunci Production.'],
                    ['13', '401 / 403', 'Kunci tidak valid atau dicabut, akun beku, atau email belum terverifikasi.'],
                    ['20', '422', 'Saldo tidak cukup.'],
                    ['21', '404', 'SKU tidak ditemukan di lingkungan kunci ini.'],
                    ['22', '422 / 503', 'Produk tidak tersedia, harga melebihi batas, atau layanan belum tersedia.'],
                    ['23', '422', 'Periksa format JSON, tujuan, zona, dan kolom wajib. Hindari parameter URL.'],
                    ['24', '409', 'Referensi sudah dipakai dengan data atau mode berbeda.'],
                    ['25', '404', 'Transaksi tidak ditemukan untuk akun dan mode ini.'],
                    ['29', '429', 'Terlalu banyak permintaan. Tunggu sebelum mencoba lagi.'],
                    ['30', '200', 'Transaksi sudah final dan gagal. Saldo yang didebit dikembalikan.'],
                    ['99', '500 / 503', 'Gangguan sistem. Cek status dengan ref_id yang sama.'],
                ] as [$code, $http, $meaning])
                    <tr><th scope="row">{{ $code }}</th><td>{{ $http }}</td><td>{{ $meaning }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
