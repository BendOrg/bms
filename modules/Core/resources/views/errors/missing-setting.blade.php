@extends('layouts.app')
@php($heading ??= 'A policy setting is missing')
@section('title', $heading)
@section('content')
    <x-page-heading>{{ $heading }}</x-page-heading>
    <p class="mt-4">{{ $message }}</p>
    @if ($policyHint ?? false)
        {{-- A version only takes effect today or later, so it cannot always mend a page about an earlier date: no promise here. --}}
        <x-empty class="mt-2">Nothing has been guessed. Officers enter policy versions under <a href="{{ route('core.policies.index', [], false) }}">Policies</a>.</x-empty>
    @endif
@endsection
