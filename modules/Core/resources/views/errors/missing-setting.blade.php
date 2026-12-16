@extends('layouts.app')
@php($heading ??= 'A policy setting is missing')
@section('title', $heading)
@section('content')
    <x-page-heading>{{ $heading }}</x-page-heading>
    <p class="mt-4">{{ $message }}</p>
    @if ($policyHint ?? false)
        {{-- A version only takes effect today or later, so it cannot always mend a page about an earlier date: no promise here. --}}
        <p class="mt-2 text-sm text-bend-soft">Nothing has been guessed. Officers enter policy versions under <a href="{{ route('core.policies.index', [], false) }}">Policies</a>.</p>
    @endif
@endsection
