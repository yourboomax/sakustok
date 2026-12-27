<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>2FA Live · SakuStok H2H</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/authenticator.js'])
</head>
<body class="portal-panel min-h-screen font-sans antialiased">
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex min-h-16 max-w-5xl items-center justify-between gap-2 px-4 py-2 sm:px-6">
            <a href="{{ route('dashboard') }}"><x-application-logo class="h-auto w-36" /></a>
            <a class="reseller-link" href="{{ route('dashboard') }}">Kembali ke panel</a>
        </div>
    </header>
    <main class="mx-auto max-w-5xl space-y-6 px-4 pb-10 pt-8 sm:px-6">
        <div>
            <h1 class="sks-title">2FA Live</h1>
            <p class="reseller-note mt-2">Buat kode autentikator sementara untuk akun milik Anda sendiri.</p>
        </div>
        <noscript>Aktifkan JavaScript untuk menghitung kode di perangkat Anda.</noscript>
        <div class="reseller-pair">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="key" title="Kunci penyiapan" />
                <label class="reseller-field">Kunci rahasia TOTP
                    <input id="local-secret" type="password" autocomplete="off" spellcheck="false" maxlength="160" placeholder="Kunci Base32 milik Anda" disabled>
                </label>
                <p class="reseller-note">Gunakan hanya kunci penyiapan autentikator. Jangan masukkan kata sandi, PIN, kunci API, atau kode pemulihan.</p>
                <p class="text-sm text-rose-800" role="alert" id="local-error" hidden></p>
                <div class="reseller-choices mt-auto">
                    <button id="local-clear" type="button" class="sks-secondary">Bersihkan</button>
                    <button id="local-generate" type="button" class="sks-primary" disabled>Buat kode</button>
                </div>
            </section>
            <section class="member-card reseller-stack">
                <x-tool-heading icon="clock" title="Kode sekali pakai" />
                <div class="reseller-balance">
                    <span id="local-time">Menunggu kunci</span>
                    <output id="local-code" class="live-otp" aria-label="Kode autentikator" aria-live="polite">••• •••</output>
                    <progress class="live-countdown" id="local-progress" max="30" value="0" aria-label="Sisa waktu dalam detik"></progress>
                </div>
                <p id="local-message" role="status" class="reseller-note">Enam angka diperbarui setiap 30 detik dengan TOTP SHA-1.</p>
                <button class="sks-secondary mt-auto" id="local-copy" type="button" disabled><x-sks-icon name="copy" size="17" />Salin kode</button>
            </section>
        </div>
        <section class="member-card reseller-stack">
            <x-tool-heading icon="shield" title="Diproses di perangkat ini" />
            <p class="reseller-note">Halaman ini tidak mengirim kunci ke server atau menyimpannya di penyimpanan peramban. Kunci dan kode dibersihkan setelah dua menit, saat halaman ditutup, atau ketika Anda menekan Bersihkan. Jika Anda menyalin kode, salinannya tetap ada di papan klip perangkat.</p>
            <a class="reseller-link" href="{{ route('two-factor.show') }}">Atur verifikasi dua langkah akun SakuStok</a>
        </section>
    </main>
</body>
</html>
