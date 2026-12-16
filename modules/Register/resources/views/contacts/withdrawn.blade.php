@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.contacts.index', [], false) }}">Contacts</a> › {{ $contact->name }}</p>
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    <x-flash-messages />
    <p class="mb-4">This contact was withdrawn on @date($contact->withdrawn_at->timezone(config('app.timezone'))). Only their data can still be removed here.</p>
    @if ($removalPanel !== null)
        @include('core::removals._panel', ['person' => $contact, 'panel' => $removalPanel])
    @endif
@endsection
