<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#222059">
    <title>{{ $attributes->get('title', 'Akun reseller') }} · SakuStok H2H</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="portal-account font-sans antialiased">
    <main class="relative isolate flex min-h-screen flex-col items-center justify-center px-4 py-8">
        <div aria-hidden="true" class="absolute inset-x-0 top-0 -z-10 h-[54%]">
            <div class="portal-hero h-full">
                <svg class="absolute inset-x-0 bottom-0 h-20 w-full sm:h-32" viewBox="0 0 1440 180" preserveAspectRatio="none">
                    <path d="M0 68 Q190 0 560 65 T1120 60 T1440 38V180H0Z" fill="var(--portal-mint)" opacity=".28"/>
                    <path d="M0 46 Q260 126 630 60 T1440 70V180H0Z" fill="var(--portal-paper)"/>
                </svg>
            </div>
        </div>
        <section class="w-full max-w-md rounded-3xl bg-white p-6 shadow-xl shadow-indigo-950/10 sm:p-9">
            <a class="mb-6 block w-fit" href="{{ route('home') }}"><x-application-logo class="h-auto w-52" /></a>
            {{ $slot }}
        </section>
        <a class="mt-6 py-2 text-sm font-semibold text-indigo-700 hover:underline" href="{{ route('home') }}">Kembali ke beranda</a>
    </main>
</body>
</html>
