<x-notice-mail title="Undangan menjadi admin">
    <p>Anda diundang untuk mengelola SakuStok. Akun ini memiliki akses penuh ke panel admin, termasuk transaksi dan keuangan.</p>
    <p>Salin kode aktivasi sekali pakai ini. Kode berlaku hingga {{ $deadline }} WIB.</p>
    <p style="padding:16px;background:#eef2ff;border-radius:12px;word-break:break-all;font-family:monospace;color:#3730a3">{{ $code }}</p>
    <p><a href="{{ $address }}" style="display:inline-block;border-radius:12px;background:#4338ca;color:white;padding:12px 20px;text-decoration:none">Aktifkan akun dan buat kata sandi</a></p>
    <ol style="padding-left:22px">
        <li>Buka tombol aktivasi di atas. Masukkan alamat email penerima undangan dan tempel kode tadi.</li>
        <li>Buat kata sandi sendiri, minimal 14 karakter dengan huruf dan angka. Ketik ulang untuk konfirmasi, lalu pilih <strong>Buat akun dan lanjut masuk</strong>.</li>
        <li>Simpan alamat halaman masuk admin yang terbuka. Masuk dengan email ini dan kata sandi yang baru Anda buat, lalu ikuti petunjuk pemasangan autentikator.</li>
    </ol>
    <p>Jangan bagikan kode ini. Abaikan email ini jika Anda tidak mengenali undangannya.</p>
</x-notice-mail>
