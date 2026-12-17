@extends('layouts.app')
@section('title', $contact->name)
@section('content')
    <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)]]">{{ $contact->name }}</x-breadcrumb>
    <x-page-heading>{{ $contact->name }}</x-page-heading>
    <x-flash-messages />
    <p class="mb-4">This contact was withdrawn on @date(\Modules\Core\Support\BendDate::local($contact->withdrawn_at)). Only their data can still be removed here.</p>
    @if ($removalPanel !== null)
        @include('core::removals._panel', ['person' => $contact, 'panel' => $removalPanel])
    @endif
@endsection
