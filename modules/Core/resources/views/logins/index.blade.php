@extends('layouts.app')
@section('title', 'Log-ins')
@section('content')
    <h2 class="mb-4 text-xl font-semibold">Log-ins</h2>
    @if (session('status'))
        <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('status') }}</p>
    @endif
    @if (session('warning'))
        <p class="mb-4 rounded bg-amber-50 px-3 py-2 text-sm text-amber-900">{{ session('warning') }}</p>
    @endif
    <div class="mb-8">@include('core::logins.invite')</div>
    <table class="w-full rounded border border-slate-200 bg-white text-left text-sm">
        <thead class="bg-slate-100">
            <tr><th class="px-3 py-2">Name</th><th class="px-3 py-2">Email</th><th class="px-3 py-2">Level</th><th class="px-3 py-2">Status</th></tr>
        </thead>
        <tbody>
            @foreach ($users as $user)
                @include('core::logins._row', ['user' => $user, 'error' => null])
            @endforeach
        </tbody>
    </table>
@endsection
