@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/contacts">Contacts</a> › {{ $contact->name }}</p>
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    <p>This person's data was removed on request #{{ $contact->removal_request_id }}.</p>
@endsection
