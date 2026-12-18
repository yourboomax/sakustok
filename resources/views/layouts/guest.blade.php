<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Akun reseller · SakuStok H2H</title>
    <x-site-icons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-50 text-[#0a1938] antialiased">
    <main class="flex min-h-screen flex-col items-center justify-center px-4 py-10">
        <div class="fixed inset-x-0 top-0 -z-10 h-[45vh] bg-gradient-to-br from-violet-800 to-blue-600"></div>
        <section class="w-full max-w-md rounded-3xl bg-white p-6 shadow-xl shadow-indigo-950/10 sm:p-9">
            <a class="mb-7 block" href="{{ route('home') }}"><x-application-logo class="h-auto w-52" /></a>
            {{ $slot }}
        </section>
        <a class="mt-6 py-2 text-sm font-semibold text-indigo-700 hover:underline" href="{{ route('home') }}">← Kembali ke beranda</a>
    </main>
</body>
</html>
