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
        <section class="account-surface w-full max-w-md rounded-3xl bg-white p-6 sm:p-9">
            <a class="mb-7 block w-fit" href="{{ route('home') }}"><x-application-logo class="h-auto w-48" /></a>
            {{ $slot }}
        </section>
        <a class="mt-6 py-2 text-sm font-semibold text-indigo-700 hover:underline" href="{{ route('home') }}">Kembali ke beranda</a>
    </main>
</body>
</html>
