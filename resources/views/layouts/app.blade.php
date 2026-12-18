@php($panel = $attributes->has('panel'))
<!DOCTYPE html>
<html lang="{{ $panel ? 'id' : str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $panel ? $attributes->get('title', 'Panel member').' · SakuStok H2H' : config('app.name', 'Laravel') }}</title>
        <x-site-icons />

        @unless ($panel)
            <link rel="preconnect" href="https://fonts.bunny.net">
            <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />
        @endunless

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <div @class(['min-h-screen', 'portal-panel' => $panel, 'bg-gray-100' => !$panel])>
            @include('layouts.navigation')

            <!-- Page Heading -->
            @isset($header)
                <header class="bg-white shadow">
                    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            <!-- Page Content -->
            <div @class(['mx-auto grid max-w-screen-2xl lg:grid-cols-[220px_minmax(0,1fr)]' => $panel])>
                @if ($panel)<x-member-sidebar />@endif
                <main class="min-w-0">
                    {{ $slot }}
                </main>
            </div>
        </div>
    </body>
</html>
