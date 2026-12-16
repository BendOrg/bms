@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)]]">{{ $contact->name }}</x-breadcrumb>
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    <p>This person's data was removed on request #{{ $contact->removal_request_id }}.</p>
@endsection
