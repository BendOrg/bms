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
            <a href="/" class="flex items-center gap-2.5 text-lg font-bold text-white no-underline">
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
                    @php
                        $registry = app(\Modules\Core\Modules\ModuleRegistry::class);
                        $user = auth()->user();
                        $permitted = fn (array $items) => array_values(array_filter(
                            $items,
                            fn (array $item) => ($item['ability'] ?? null) === null || $user->can($item['ability']),
                        ));
                        // While an address is blocked, the count also shows as a badge on the closed Admin fold-out, so officers notice it (#78).
                        $blockedNow = $user->can('manage-ip-blocks') ? \Modules\Core\Models\IpBlock::query()->inForce()->count() : 0;
                        // Owner changes nobody has checked yet count the same way (#99).
                        $ownerChangesNow = $user->can('edit-register') ? \Modules\Register\Models\OwnerChange::query()->unchecked()->count() : 0;
                        $adminBadge = $blockedNow + $ownerChangesNow;
                        $badgeParts = array_filter([
                            $blockedNow > 0 ? $blockedNow.' blocked '.\Illuminate\Support\Str::plural('address', $blockedNow) : null,
                            $ownerChangesNow > 0 ? $ownerChangesNow.' owner or resident '.\Illuminate\Support\Str::plural('change', $ownerChangesNow) : null,
                        ]);
                        $adminItems = $permitted([
                            ['label' => 'Policies', 'href' => '/policies', 'ability' => 'see-policies', 'pattern' => 'policies*'],
                            ['label' => 'Audit trail', 'href' => '/audit', 'ability' => 'view-audit', 'pattern' => null],
                            ['label' => 'Modules', 'href' => '/modules', 'ability' => 'view-modules', 'pattern' => null],
                            ['label' => 'Blocked addresses'.($blockedNow > 0 ? " ({$blockedNow})" : ''), 'href' => '/ip-blocks', 'ability' => 'manage-ip-blocks', 'pattern' => null],
                            ['label' => 'Changes by owners and residents'.($ownerChangesNow > 0 ? " ({$ownerChangesNow})" : ''), 'href' => '/owner-changes', 'ability' => 'edit-register', 'pattern' => null],
                            ['label' => 'Removals', 'href' => '/removals', 'ability' => 'view-removals', 'pattern' => null],
                            ['label' => 'Access groups', 'href' => '/access-groups', 'ability' => 'view-access-groups', 'pattern' => null],
                        ]);
                    @endphp
                    <x-nav-menu label="Register" :items="$permitted([
                        // Overview lights on every register page but the roll and the report, which have their own items.
                        ['label' => 'Overview', 'href' => '/register', 'ability' => 'view-register',
                            'pattern' => ['register', 'register/lots/*', 'register/households/*', 'register/occupancies/*', 'register/final-accounts']],
                        ['label' => 'NA Roll', 'href' => '/register/roll', 'ability' => 'view-roll', 'pattern' => null],
                        ['label' => 'Comings and goings', 'href' => '/register/comings-and-goings', 'ability' => 'view-register', 'pattern' => null],
                    ])" />
                    @can('view-contacts')<x-nav-link href="/contacts">Contacts</x-nav-link>@endcan
                    @cannot('view-register')
                        @php $myLots = auth()->user()->isLeavingUser() ? [] : app(\Modules\Register\Register\WhoLivesWhere::class)->visibleLotIds(auth()->user()); @endphp
                        @if ($myLots !== [])<x-nav-link :href="count($myLots) === 1 ? '/register/lots/'.$myLots[0] : '/register'">Where I live</x-nav-link>@endif
                    @endcannot
                    <x-nav-link href="/me">My details</x-nav-link>
                    @foreach ($registry->all() as $module)
                        @if ($module->menu !== [] && $registry->isOn($module->key))
                            <x-nav-menu :label="$module->name" :items="$permitted($module->menu)" />
                        @endif
                    @endforeach
                    <x-nav-menu label="Admin" :items="$adminItems" :badge="$adminBadge" :badge-label="implode(', ', $badgeParts)" />
                </nav>
                <div class="flex items-center gap-3 text-sm">
                    <span>{{ auth()->user()->name }}@if (auth()->user()->login !== \Modules\Core\Access\LoginKind::User) <span>({{ auth()->user()->login->label() }})</span>@endif</span>
                    <form method="POST" action="/logout">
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
        @php $onAdminPage = auth()->check() && request()->is('policies', 'policies/*', 'audit', 'audit/*', 'modules', 'modules/*', 'ip-blocks', 'ip-blocks/*', 'access-groups', 'access-groups/*', 'removals', 'owner-changes'); @endphp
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
