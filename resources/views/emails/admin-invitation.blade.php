<x-notice-mail title="Undangan menjadi admin">
    <p>Anda diundang untuk mengelola SakuStok. Akun ini memiliki akses penuh ke panel admin, termasuk transaksi dan keuangan.</p>
    <p>Buka halaman aktivasi, masukkan alamat email ini dan salin kode sekali pakai berikut.</p>
    <p style="padding:16px;background:#eef2ff;border-radius:12px;word-break:break-all;font-family:monospace;color:#3730a3">{{ $code }}</p>
    <p><a href="{{ $address }}" style="display:inline-block;border-radius:12px;background:#4338ca;color:white;padding:12px 20px;text-decoration:none">Buat akun admin</a></p>
    <p>Berlaku hingga {{ $deadline }} WIB. Setelah memilih sandi, simpan alamat masuk yang terbuka dan pasang autentikator pribadi.</p>
    <p>Jangan bagikan kode ini. Abaikan email ini jika Anda tidak mengenali undangannya.</p>
</x-notice-mail>
