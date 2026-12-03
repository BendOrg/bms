@extends('layouts.app')

@section('content')
    <h1 class="text-2xl font-semibold">Welcome to Bend BMS</h1>

    <nav class="mt-6" aria-label="Pages">
        <ul class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
            @can('manage-logins')
                <li><a href="/logins" class="text-slate-900 underline">Log-ins</a></li>
            @endcan
            @can('view-settings')
                <li><a href="/settings" class="text-slate-900 underline">Policy settings</a></li>
            @endcan
            <li><a href="/holidays" class="text-slate-900 underline">Public holidays</a></li>
            @can('view-audit')
                <li><a href="/audit" class="text-slate-900 underline">Audit trail</a></li>
            @endcan
        </ul>
    </nav>

    <div class="mt-6 flex items-center gap-4">
        <button type="button"
                hx-get="/partials/server-time"
                hx-target="#time"
                class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Show server time
        </button>
        <span id="time" class="text-sm text-slate-600"></span>
    </div>
@endsection
