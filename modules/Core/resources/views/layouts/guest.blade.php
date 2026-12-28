<!DOCTYPE html>
<html lang="en-AU">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-page font-sans text-body antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:font-semibold focus:text-link-hover focus:shadow-lg">Skip to the page</a>
    <main id="main" tabindex="-1" class="focus:outline-none mx-auto max-w-sm px-4 py-16">
        <div class="mb-6 text-center">
            <img src="/images/bend-logo-small.jpg" alt="Bend" width="96" height="96" class="mx-auto mb-4 size-24">
            <x-page-heading>Bend BMS</x-page-heading>
        </div>
        {{-- The forms here show their errors beside the fields. --}}
        <x-flash-messages inline />
        <x-card tone="teal">
            @yield('content')
        </x-card>
    </main>
    @stack('scripts')
</body>
</html>
