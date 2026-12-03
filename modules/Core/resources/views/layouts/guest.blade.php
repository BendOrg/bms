<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Bend BMS')</title>
    @vite(['resources/css/app.css', 'resources/ts/app.ts'])
</head>
<body class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased">
    <main class="mx-auto max-w-sm px-4 py-16">
        <h1 class="mb-6 text-2xl font-semibold tracking-tight">Bend BMS</h1>
        @yield('content')
    </main>
</body>
</html>
