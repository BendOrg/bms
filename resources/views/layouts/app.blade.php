<!DOCTYPE html>
<html lang="en-AU">
<head>
    @include('partials.head')
</head>
<body class="flex min-h-screen flex-col bg-bend-ground font-sans text-base leading-normal text-bend-ink antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2 focus:font-semibold focus:text-bend-teal-dark focus:shadow-lg">Skip to the page</a>
    {{-- Shared by every htmx request (resources/ts/app.ts, #213): a bar while one is on its way, and a message when one fails. --}}
    <div id="htmx-busy" hidden class="fixed inset-x-0 top-0 z-50 h-1 animate-pulse bg-bend-teal print:hidden" aria-hidden="true"></div>
    <div id="htmx-problem" role="alert" class="fixed inset-x-4 bottom-4 z-50 mx-auto max-w-xl print:hidden"></div>
    <header class="relative bg-bend-orange pb-[17px] text-white print:hidden">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 pt-3 sm:px-6">
            <a href="{{ route('home', [], false) }}" class="flex items-center gap-2.5 text-lg font-bold text-white no-underline">
                <img src="/images/bend-logo-small.jpg" alt="" width="40" height="40" class="size-10 rounded-md bg-white p-0.5">
                Bend BMS
            </a>
            @auth
                {{-- Below md the menu folds away behind this toggle (#216). Without JavaScript it is a link to
                     the menu, which then shows by :target; resources/ts/menu.ts makes it a real toggle button. --}}
                <a href="#site-nav" data-nav-toggle aria-controls="site-nav" class="ml-auto inline-flex items-center gap-1.5 rounded-lg border border-white/70 px-3 py-1.5 text-sm font-semibold text-white no-underline hover:bg-bend-orange-dark hover:text-white pointer-coarse:min-h-11 md:hidden">
                    <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5A.75.75 0 0 1 2.75 9h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 9.75Zm0 5a.75.75 0 0 1 .75-.75h14.5a.75.75 0 0 1 0 1.5H2.75a.75.75 0 0 1-.75-.75Z" clip-rule="evenodd"/></svg>
                    Menu
                </a>
                <div id="site-nav" class="max-md:hidden max-md:w-full max-md:flex-col max-md:gap-3 max-md:pb-2 max-md:target:flex max-md:data-open:flex md:contents">
                <nav class="flex flex-1 flex-wrap gap-1 max-md:flex-col" aria-label="Pages">
                    {{-- Core and the modules add the entries from their service providers (Modules\Core\Pages\Menu). --}}
                    @foreach (app(\Modules\Core\Pages\Menu::class)->entries(auth()->user(), request()->route()?->getName()) as $entry)
                        @if ($entry['kind'] === 'fold')
                            <x-nav-menu :label="$entry['label']" :items="$entry['items']" :current="$entry['current']" :badge="$entry['badge']" :badge-label="$entry['badgeLabel']" />
                        @else
                            <x-nav-link :href="$entry['href']" :current="$entry['current']">{{ $entry['label'] }}</x-nav-link>
                        @endif
                    @endforeach
                </nav>
                <div class="flex items-center gap-3 text-sm">
                    <span>{{ auth()->user()->name }}@if (auth()->user()->login !== \Modules\Core\Access\LoginKind::User) <span>({{ auth()->user()->login->label() }})</span>@endif</span>
                    <form method="POST" action="{{ route('core.logout', [], false) }}">
                        @csrf
                        <button type="submit" class="cursor-pointer rounded-lg border border-white/70 px-2.5 py-1 text-white hover:bg-bend-orange-dark">Log out</button>
                    </form>
                </div>
                </div>
            @endauth
        </div>
        <div class="absolute inset-x-0 bottom-0 h-1.5 bg-[linear-gradient(90deg,var(--color-bend-amber)_0_25%,var(--color-bend-teal)_25%_55%,var(--color-bend-leaf)_55%_75%,var(--color-bend-butter)_75%_100%)]" aria-hidden="true"></div>
    </header>

    <main id="main" tabindex="-1" class="focus:outline-none mx-auto w-full max-w-[1180px] flex-1 px-4 py-6 sm:px-6">
        @php $onAdminPage = auth()->check() && app(\Modules\Core\Pages\Menu::class)->isOnPageOf('admin', request()); @endphp
        {{-- Every Admin page warns the system admins while they are only one, so that nobody is locked out. --}}
        @if ($onAdminPage && auth()->user()->isSystemAdmin()
            && \Modules\Core\Logins\LastSystemAdmin::count() === 1)
            <x-flash warn role="alert">BMS has only one system admin. Make a second one so that nobody is locked out.</x-flash>
        @endif
        {{-- And everyone on an Admin page while the nightly backup is overdue (#236). --}}
        @if ($onAdminPage && \Modules\Core\Console\BackupOverdue::check())
            <x-flash warn role="alert">No backup has succeeded in the last {{ \Modules\Core\Console\BackupOverdue::hours() }} hours. Check the operations mail and <code>storage/logs/laravel.log</code> on the server (docs/operations.md, Backups).</x-flash>
        @endif
        {{-- Optional page slots (#216): a breadcrumb above the heading; `heading` with `actions` draws the
             page heading with the page's buttons beside it. Pages that draw their own heading leave them out. --}}
        @hasSection('breadcrumb')
            <nav aria-label="Breadcrumb" class="text-sm text-bend-soft print:hidden">@yield('breadcrumb')</nav>
        @endif
        @hasSection('heading')
            <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
                <x-page-heading>@yield('heading')</x-page-heading>
                @hasSection('actions')
                    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">@yield('actions')</div>
                @endif
            </div>
        @endif
        @yield('content')
    </main>

    <footer class="mt-8 print:hidden border-t-[6px] border-bend-amber bg-bend-teal text-white">
        <div class="mx-auto max-w-[1180px] px-4 py-4 text-sm sm:px-6">
            <p>Every change is kept in the audit trail</p>
            @if (app()->environment('staging'))
                <p class="mt-1 font-semibold text-bend-butter">Test site with made-up data</p>
            @endif
        </div>
    </footer>
    @stack('scripts')
</body>
</html>
