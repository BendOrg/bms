@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/contacts" class="text-bend-teal underline">Contacts</a> › {{ $contact->name }}</p>
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif
    <p class="mb-4">This contact was withdrawn on {{ $contact->withdrawn_at->timezone(config('app.timezone'))->format('j M Y') }}. Only their data can still be removed here.</p>
    @if ($removalPanel !== null)
        @include('core::removals._panel', ['person' => $contact, 'panel' => $removalPanel])
    @endif
@endsection
