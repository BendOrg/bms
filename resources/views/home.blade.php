@extends('layouts.app')

@section('content')
    <h1 class="text-2xl font-semibold">Welcome to Bend BMS</h1>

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
