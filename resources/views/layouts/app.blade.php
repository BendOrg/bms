<!DOCTYPE html>
<html lang="en-AU">
<head>
    @include('partials.head')
</head>
<body class="flex min-h-screen flex-col bg-page font-sans text-base leading-normal text-body antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:font-semibold focus:text-link-hover focus:shadow-lg">Skip to the page</a>
    {{-- Shared by every htmx request (resources/ts/app.ts, #213): a bar while one is on its way, and a message when one fails. --}}
    <div id="htmx-busy" hidden class="fixed inset-x-0 top-0 z-50 h-1 animate-pulse bg-busy print:hidden" aria-hidden="true"></div>
    <div id="htmx-problem" role="alert" class="fixed inset-x-4 bottom-4 z-50 mx-auto max-w-xl print:hidden"></div>
    <header class="relative bg-header bg-header-fill pb-4.25 text-header-ink print:hidden">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 pt-3 sm:px-6">
            <a href="{{ route('home', [], false) }}" class="flex items-center gap-2.5 text-lg font-bold text-header-ink no-underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-header-ink">
                <img src="/images/bend-logo-small.jpg" alt="" width="40" height="40" class="size-10 rounded-md bg-white p-0.5">
                Bend BMS
            </a>
            @auth
                {{-- Below md the menu folds away behind this toggle (#216). Without JavaScript it is a link to
                     the menu, which then shows by :target; resources/ts/menu.ts makes it a real toggle button. --}}
                <a href="#site-nav" data-nav-toggle aria-controls="site-nav" class="ml-auto inline-flex items-center gap-1.5 rounded-lg border border-header-ink/70 px-3 py-1.5 text-sm font-semibold text-header-ink no-underline hover:bg-white/30 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-header-ink pointer-coarse:min-h-11 md:hidden">
                    <x-icon name="menu" class="size-5" />
                    Menu
                </a>
                <div id="site-nav" class="max-md:hidden max-md:w-full max-md:flex-col max-md:gap-3 max-md:pb-2 max-md:target:flex max-md:data-open:flex md:contents">
                <nav class="flex flex-1 flex-wrap gap-1 max-md:flex-col" aria-label="Pages">
                    {{-- Core and the modules add the entries from their service providers (Modules\Core\Pages\Menu); LayoutComposer hands them over. --}}
                    @foreach ($menuEntries as $entry)
                        @if ($entry['kind'] === 'fold')
                            <x-nav-menu :label="$entry['label']" :items="$entry['items']" :current="$entry['current']" :badge="$entry['badge']" :badge-label="$entry['badgeLabel']" />
                        @else
                            <x-nav-link :href="$entry['href']" :current="$entry['current']">{{ $entry['label'] }}</x-nav-link>
                        @endif
                    @endforeach
                </nav>
                <div class="flex items-center gap-3 text-sm">
                    <span>{{ $userName }}@if ($loginKindLabel !== null) <span>({{ $loginKindLabel }})</span>@endif</span>
                    @includeWhen($viewAsGroups !== [], 'partials.view-as')
                    <form method="POST" action="{{ route('core.logout', [], false) }}">
                        @csrf
                        <button type="submit" class="cursor-pointer rounded-lg border border-header-ink/70 px-2.5 py-1 text-header-ink hover:bg-white/30 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-header-ink pointer-coarse:min-h-11">Log out</button>
                    </form>
                </div>
                </div>
            @endauth
        </div>
        <div class="absolute inset-x-0 bottom-0 h-1.5 bg-bend-stripe" aria-hidden="true"></div>
    </header>

    <main id="main" tabindex="-1" class="focus:outline-none mx-auto w-full max-w-page flex-1 px-4 py-6 sm:px-6">
        {{-- While a system admin views BMS as an access group, every page says so and has the way back (#469). --}}
        @if ($viewingAs !== null)
            <x-flash warn role="status" class="flex flex-wrap items-center gap-x-4 gap-y-2 print:hidden">
                <p class="flex-1 basis-72">You're viewing BMS as <strong>{{ $viewingAs }}</strong>. Your own hours, lot and groups stay yours, and anything you save is real.</p>
                @include('partials.view-as-stop')
            </x-flash>
        @endif
        {{-- Every Admin page warns the system admins while they are only one, so that nobody is locked out (LayoutComposer). --}}
        @if ($onlyOneSystemAdmin)
            <x-flash warn role="alert">BMS has only one system admin. Make a second one so that nobody is locked out.</x-flash>
        @endif
        {{-- And everyone on an Admin page while the nightly backup is overdue (#236). --}}
        @if ($backupOverdueHours !== null)
            <x-flash warn role="alert">No backup has succeeded in the last {{ $backupOverdueHours }} hours. Check the operations mail and <code>storage/logs/laravel.log</code> on the server (docs/operations.md, Backups).</x-flash>
        @endif
        {{-- Nightly jobs that wait for the first version of their policy: not a failure, so not mailed (#337). --}}
        @foreach ($nightlyWaiting as $job => $waiting)
            <x-flash>Nightly job <code>{{ $job }}</code> did not run ({{ $waiting['at'] }}). {{ $waiting['message'] }}</x-flash>
        @endforeach
        {{-- Optional page slots (#216): a breadcrumb above the heading; `heading` with `actions` draws the
             page heading with the page's buttons beside it. Pages that draw their own heading leave them out. --}}
        @hasSection('breadcrumb')
            <x-breadcrumb class="print:hidden">@yield('breadcrumb')</x-breadcrumb>
        @endif
        @hasSection('heading')
            <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
                <x-page-heading>@yield('heading')</x-page-heading>
                @hasSection('actions')
                    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">@yield('actions')</div>
                @endif
            </div>
        @endif
        {{-- A redirect's status, warning and form errors, once for every page (#217). A page that shows some form errors
             itself names their keys: @section('flash-except', 'doubles'). --}}
        <x-flash-messages :except="array_filter(explode(',', trim($__env->yieldContent('flash-except'))))" />
        @yield('content')
    </main>

    <footer class="mt-8 print:hidden border-t-6 border-footer-edge bg-footer text-white">
        <div class="mx-auto max-w-page px-4 py-4 text-sm sm:px-6">
            <p>Every change is kept in the audit trail</p>
            @if (app()->environment('staging'))
                <p class="mt-1 font-semibold text-footer-notice">Test site with made-up data</p>
            @endif
        </div>
    </footer>
    @stack('scripts')
</body>
</html>
