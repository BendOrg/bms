<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Bend BMS')</title>
    @vite(['resources/css/app.css', 'resources/ts/app.ts'])
</head>
<body class="flex min-h-screen flex-col bg-bend-ground font-sans text-base leading-normal text-bend-ink antialiased">
    <header class="relative bg-bend-orange pb-[17px] text-white print:hidden">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 pt-3 sm:px-6">
            <a href="/" class="flex items-center gap-2.5 text-lg font-bold text-white no-underline">
                <img src="/images/bend-logo-small.jpg" alt="" width="40" height="40" class="size-10 rounded-md bg-white p-0.5">
                Bend BMS
            </a>
            @auth
                <nav class="flex flex-1 flex-wrap gap-1" aria-label="Pages">
                    @can('view-register')<x-nav-link href="/register">Register</x-nav-link>@endcan
                    @can('view-contacts')<x-nav-link href="/contacts">Contacts</x-nav-link>@endcan
                    @cannot('view-register')
                        @php $myLots = auth()->user()->isFormerResident() ? [] : app(\Modules\Register\Register\WhoLivesWhere::class)->visibleLotIds(auth()->user()); @endphp
                        @if ($myLots !== [])<x-nav-link :href="count($myLots) === 1 ? '/register/lots/'.$myLots[0] : '/register'">Where I live</x-nav-link>@endif
                    @endcannot
                    <x-nav-link href="/me">My details</x-nav-link>
                    <x-nav-link href="/work-hours" pattern="work-hours*">Work hours</x-nav-link>
                    @can('view-wh-periods')<x-nav-link href="/work-hours/periods">Hours periods</x-nav-link>@endcan
                    @can('view-wh-reports')<x-nav-link href="/work-hours/reports" pattern="work-hours/periods/*/summary">GM reports</x-nav-link>@endcan
                    @can('view-exemptions')<x-nav-link href="/work-hours/exemptions">Exemptions</x-nav-link>@endcan
                    @can('manage-paper-sheets')<x-nav-link href="/work-hours/paper">Paper sheets</x-nav-link>@endcan
                    @can('view-settings')<x-nav-link href="/settings">Policy settings</x-nav-link>@endcan
                    @can('view-audit')<x-nav-link href="/audit">Audit trail</x-nav-link>@endcan
                    {{-- Shown only while an address is blocked, so officers notice it (#78). --}}
                    @can('manage-logins')
                        @php $blockedNow = \Modules\Core\Models\IpBlock::query()->inForce()->count(); @endphp
                        @if ($blockedNow > 0)<x-nav-link href="/ip-blocks">Blocked addresses ({{ $blockedNow }})</x-nav-link>@endif
                    @endcan
                </nav>
                <div class="flex items-center gap-3 text-sm">
                    <span>{{ auth()->user()->name }} <span class="opacity-80">({{ auth()->user()->access_level->label() }})</span></span>
                    <form method="POST" action="/logout">
                        @csrf
                        <button type="submit" class="cursor-pointer rounded-lg border border-white/70 px-2.5 py-1 text-white hover:bg-white/15">Log out</button>
                    </form>
                </div>
            @endauth
        </div>
        <div class="absolute inset-x-0 bottom-0 h-1.5 bg-[linear-gradient(90deg,var(--color-bend-amber)_0_25%,var(--color-bend-teal)_25%_55%,var(--color-bend-leaf)_55%_75%,var(--color-bend-butter)_75%_100%)]" aria-hidden="true"></div>
    </header>

    <main class="mx-auto w-full max-w-[1180px] flex-1 px-4 py-6 sm:px-6">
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
</body>
</html>
