<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Bend BMS')</title>
    @vite(['resources/css/app.css', 'resources/ts/app.ts'])
</head>
<body class="min-h-screen bg-bend-ground font-sans text-bend-ink antialiased">
    <main class="mx-auto max-w-sm px-4 py-16">
        <div class="mb-6 text-center">
            <img src="/images/bend-logo-small.jpg" alt="Bend" width="96" height="96" class="mx-auto mb-4 size-24">
            <x-page-heading>Bend BMS</x-page-heading>
        </div>
        <x-card tone="teal">
            @yield('content')
        </x-card>
    </main>
</body>
</html>
