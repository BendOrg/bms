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
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-5xl items-center justify-between px-4 py-4">
            <a href="/" class="text-lg font-semibold tracking-tight">Bend BMS</a>
            @auth
                <div class="flex items-center gap-3 text-sm">
                    <span>{{ auth()->user()->name }} <span class="text-slate-500">({{ auth()->user()->access_level->label() }})</span></span>
                    <form method="POST" action="/logout">
                        @csrf
                        <button type="submit" class="rounded border border-slate-300 px-2 py-1">Log out</button>
                    </form>
                </div>
            @endauth
        </div>
    </header>

    <main class="mx-auto max-w-5xl px-4 py-8">
        @yield('content')
    </main>
</body>
</html>
