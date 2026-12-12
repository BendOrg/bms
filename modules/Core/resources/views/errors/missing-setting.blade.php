@extends('layouts.app')
@php($heading ??= 'A policy setting is missing')
@section('title', $heading)
@section('content')
    <x-page-heading>{{ $heading }}</x-page-heading>
    <p class="mt-4">{{ $message }}</p>
    <p class="mt-2 text-sm text-bend-soft">Nothing has been guessed. The Treasurer can enter it under <a href="/policies" class="underline">Policies</a>, and then this page will work.</p>
@endsection
