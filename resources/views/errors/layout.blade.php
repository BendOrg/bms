{{-- The error pages (#227). A plain page that asks nothing of the database or the log-in,
     so it still draws when those are what failed. Each page sets title, heading and message. --}}
<!DOCTYPE html>
<html lang="en-AU">
<head>
    @include('partials.head', ['csrf' => false])
</head>
<body class="flex min-h-screen flex-col bg-page font-sans text-base leading-normal text-body antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:font-semibold focus:text-link-hover focus:shadow-lg">Skip to the page</a>
    <header class="relative bg-header bg-header-fill pb-4.25 text-header-ink">
        <div class="flex items-center px-4 pt-3 sm:px-6">
            <a href="/" class="flex items-center gap-2.5 text-lg font-bold text-header-ink no-underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-header-ink">
                <img src="/images/bend-logo-small.jpg" alt="" width="40" height="40" class="size-10 rounded-md bg-white p-0.5">
                Bend BMS
            </a>
        </div>
        <div class="absolute inset-x-0 bottom-0 h-1.5 bg-bend-stripe" aria-hidden="true"></div>
    </header>
    <main id="main" tabindex="-1" class="mx-auto w-full max-w-page flex-1 px-4 py-10 focus:outline-none sm:px-6">
        <x-card tone="amber" class="max-w-xl">
            <x-help class="font-semibold">@yield('code')</x-help>
            <h1 class="mt-1 mb-3 text-2xl font-bold text-heading">@yield('heading')</h1>
            <div class="space-y-2">@yield('message')</div>
            <p class="mt-5"><x-button :href="'/'">Go to the start page</x-button></p>
        </x-card>
    </main>
</body>
</html>
