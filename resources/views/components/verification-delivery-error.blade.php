@if (session('status') === 'verification-send-failed')
    <p role="alert" class="my-3 rounded-xl bg-amber-50 p-3 text-sm leading-6 text-amber-950">
        Pengiriman email belum dapat dipastikan. Akun Anda sudah tersimpan. Jika tautan belum masuk, kirim ulang atau
        <a class="font-semibold underline" href="{{ route('company.page', 'kontak') }}">hubungi admin</a>. Anda tidak perlu mendaftar lagi.
    </p>
@endif
