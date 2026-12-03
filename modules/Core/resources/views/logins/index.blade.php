@extends('layouts.app')
@section('title', 'Log-ins')
@section('content')
    <x-page-heading>Log-ins</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if (session('warning'))
        <x-flash warn>{{ session('warning') }}</x-flash>
    @endif
    <div class="mb-8">@include('core::logins.invite')</div>
    <x-table>
        <thead>
            <tr><th>Name</th><th>Email</th><th>Level</th><th>Status</th></tr>
        </thead>
        <tbody>
            @foreach ($users as $user)
                @include('core::logins._row', ['user' => $user, 'error' => null])
            @endforeach
        </tbody>
    </x-table>
@endsection
